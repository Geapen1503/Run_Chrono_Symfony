<?php

namespace App\Service;

use App\Edition\Support\LegacyStringHelper;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Importe un fichier CSV d'inscriptions (ex. export onsinscrit.com) pour alimenter les options repas,
 * les e-mails et (uniquement si les colonnes existent déjà dans run_*) les statuts PPS / mineur / annotations.
 * Ne modifie jamais la structure (DDL) des tables run_*.
 */
final class ImportDossierOptionsService
{
    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly ParticipantsService $participantsService,
        private readonly DossardDistributionService $distributionService,
    ) {
    }

    /**
     * Lit les entêtes d'un fichier CSV afin d'aider au diagnostic ou au mapping.
     *
     * @return list<string>
     */
    public function extraireEntetes(string $cheminFichier): array
    {
        $lignes = $this->lireLignesNormalisees($cheminFichier);
        if ($lignes === []) {
            return [];
        }

        $separateur = $this->detecterSeparateur($lignes[0]);
        $colonnes = str_getcsv($lignes[0], $separateur, '"', '\\');

        return array_values(array_map(static fn (?string $c): string => trim((string) $c), $colonnes));
    }

    /**
     * Importe le fichier CSV pour l'événement actif.
     *
     * @param array<string, mixed> $evenement
     * @return array<string, mixed>
     */
    public function importerCsv(
        array $evenement,
        string $cheminFichier,
        bool $majPpsSiColonnesPresentes = true,
        ?string $colonneRepasForcee = null,
    ): array {
        $idHtml = trim((string) ($evenement['id_html'] ?? ''));
        $tableRun = trim((string) ($evenement['table_run'] ?? ''));

        if ($idHtml === '' || !$this->participantsService->tableExists($tableRun)) {
            throw new \RuntimeException("La table d'inscriptions de l'événement actif est introuvable.");
        }

        $lignesBrutes = $this->lireLignesNormalisees($cheminFichier);
        if (count($lignesBrutes) < 2) {
            throw new \RuntimeException('Le fichier CSV est vide ou ne contient aucune ligne de données.');
        }

        $separateur = $this->detecterSeparateur($lignesBrutes[0]);
        $entetes = array_map(
            static fn (?string $c): string => trim((string) $c),
            str_getcsv($lignesBrutes[0], $separateur, '"', '\\')
        );
        $index = $this->detecterIndexColonnes($entetes, $colonneRepasForcee);

        if ($index['dossard'] === null && ($index['nom'] === null || $index['prenom'] === null)) {
            throw new \RuntimeException('Impossible de détecter les colonnes Dossard ou Nom / Prénom dans ce CSV.');
        }

        // Indexation mémoire des participants de run_* pour un rapprochement fiable et sans requêtes répétées
        $rowsRun = $this->db->fetchAllAssociative("SELECT * FROM `{$tableRun}`");
        $colonnesRun = array_flip($this->participantsService->getColonnesTable($tableRun));

        $parDossard = [];
        $parIdentite = [];
        foreach ($rowsRun as $row) {
            $dossard = trim((string) ($row['dossard'] ?? ''));
            if ($dossard !== '') {
                $parDossard[$dossard] = $row;
            }
            $cleNom = $this->cleIdentite(
                (string) ($row['nom'] ?? ''),
                (string) ($row['prenom'] ?? ''),
                (string) ($row['nom_prenom'] ?? '')
            );
            if ($cleNom !== '') {
                $parIdentite[$cleNom][] = $row;
            }
        }

        $this->distributionService->synchroniserEvenement($evenement);

        $stats = [
            'lignes_lues' => 0,
            'apparies' => 0,
            'non_trouves' => [],
            'ambigus' => [],
            'avec_repas' => 0,
            'total_repas' => 0,
            'run_pps_maj' => 0,
            'colonnes_detectees' => $index,
        ];

        $totalLignes = count($lignesBrutes);
        for ($i = 1; $i < $totalLignes; ++$i) {
            $cols = str_getcsv($lignesBrutes[$i], $separateur, '"', '\\');
            if ($cols === [null] || count($cols) < 3) {
                continue;
            }
            ++$stats['lignes_lues'];

            $dossardCsv = $this->nettoyerValeur($cols[$index['dossard']] ?? '');
            $nomCsv = $this->nettoyerValeur($cols[$index['nom']] ?? '');
            $prenomCsv = $this->nettoyerValeur($cols[$index['prenom']] ?? '');
            $anneeCsv = $this->extraireAnnee($this->nettoyerValeur($cols[$index['annee']] ?? ''));

            // Ignorer d'éventuelles lignes annulées/remboursées si l'état est présent
            if ($index['etat'] !== null) {
                $etat = mb_strtolower($this->nettoyerValeur($cols[$index['etat']] ?? ''));
                if ($etat !== '' && (str_contains($etat, 'annul') || str_contains($etat, 'rembours'))) {
                    continue;
                }
            }

            $cible = $this->resoudreParticipant($dossardCsv, $nomCsv, $prenomCsv, $anneeCsv, $parDossard, $parIdentite);
            if ($cible['statut'] === 'non_trouve') {
                if (count($stats['non_trouves']) < 30) {
                    $stats['non_trouves'][] = trim("{$dossardCsv} {$nomCsv} {$prenomCsv}");
                }
                continue;
            }
            if ($cible['statut'] === 'ambigu') {
                if (count($stats['ambigus']) < 30) {
                    $stats['ambigus'][] = trim("{$nomCsv} {$prenomCsv}");
                }
                continue;
            }

            /** @var array<string, mixed> $rowRun */
            $rowRun = $cible['row'];
            $dossardCible = trim((string) $rowRun['dossard']);
            ++$stats['apparies'];

            // 1. Extraction e-mail + options repas vers rc_dossard_retrait
            $emailCsv = $this->nettoyerValeur($cols[$index['email']] ?? '');
            $emailValide = filter_var($emailCsv, \FILTER_VALIDATE_EMAIL) ? $emailCsv : null;

            $formuleVal = $index['formule'] !== null ? $this->nettoyerValeur($cols[$index['formule']] ?? '') : '';
            $repasColVal = $index['repas'] !== null ? $this->nettoyerValeur($cols[$index['repas']] ?? '') : '';
            [$repasNb, $optionsDetail] = $this->calculerRepasEtOptions($formuleVal, $repasColVal);

            $retrait = $this->distributionService->obtenirOuCreerPourDossard($idHtml, $dossardCible);
            $retrait->setRepasNb($repasNb);
            $retrait->setOptionsDetail($optionsDetail);
            if ($emailValide !== null) {
                $emailActuelRun = trim((string) ($rowRun['email'] ?? ''));
                if ($emailActuelRun === '' || strcasecmp($emailActuelRun, $emailValide) !== 0) {
                    $retrait->setEmailOverride($emailValide);
                }
            }

            if ($repasNb > 0) {
                ++$stats['avec_repas'];
                $stats['total_repas'] += $repasNb;
            }

            // 2. Mise à jour optionnelle des colonnes déjà existantes dans run_* (aucun ALTER TABLE)
            if ($majPpsSiColonnesPresentes) {
                $majRun = [];
                if ($index['pps'] !== null && isset($colonnesRun['pps'])) {
                    $majRun['pps'] = mb_substr($this->nettoyerValeur($cols[$index['pps']] ?? ''), 0, 30);
                }
                if ($index['att_mineur'] !== null && isset($colonnesRun['att_mineur'])) {
                    $majRun['att_mineur'] = mb_substr($this->nettoyerValeur($cols[$index['att_mineur']] ?? ''), 0, 30);
                }
                if ($index['anotations'] !== null && isset($colonnesRun['anotations'])) {
                    $majRun['anotations'] = mb_substr(
                        mb_strtoupper(LegacyStringHelper::strToNoAccent($this->nettoyerValeur($cols[$index['anotations']] ?? ''))),
                        0,
                        200
                    );
                }
                if ($emailValide !== null && isset($colonnesRun['email'])) {
                    $majRun['email'] = mb_substr($emailValide, 0, 50);
                }
                if ($index['phone'] !== null && isset($colonnesRun['phone'])) {
                    $phone = preg_replace('/\s+/', '', $this->nettoyerValeur($cols[$index['phone']] ?? '')) ?? '';
                    $majRun['phone'] = mb_substr($phone, 0, 12);
                }

                if ($majRun !== []) {
                    $this->db->update("`{$tableRun}`", $majRun, ['dossard' => $dossardCible]);
                    ++$stats['run_pps_maj'];
                }
            }
        }

        $this->em->flush();

        return $stats;
    }

    /**
     * Lit un fichier CSV en UTF-8 en recollant les lignes parasites "Frais de transfert :" (spécifique onsinscrit).
     *
     * @return list<string>
     */
    private function lireLignesNormalisees(string $cheminFichier): array
    {
        $contenu = @file_get_contents($cheminFichier);
        if ($contenu === false || $contenu === '') {
            return [];
        }

        // Retrait éventuel du BOM UTF-8
        $contenu = preg_replace('/^\xEF\xBB\xBF/', '', $contenu) ?? $contenu;
        $encodage = mb_detect_encoding($contenu, ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true);
        if ($encodage !== false && $encodage !== 'UTF-8') {
            $contenu = mb_convert_encoding($contenu, 'UTF-8', $encodage);
        }

        $brutes = preg_split("/\r\n|\n|\r/", $contenu) ?: [];
        $lignes = [];
        $courante = '';

        foreach ($brutes as $ligne) {
            $trimmed = trim($ligne);
            if ($trimmed === '') {
                continue;
            }
            if (str_starts_with($trimmed, 'Frais de transfert :')) {
                $courante .= ' ' . $trimmed;
                continue;
            }
            if ($courante !== '') {
                $lignes[] = $courante;
            }
            $courante = $trimmed;
        }
        if ($courante !== '') {
            $lignes[] = $courante;
        }

        return $lignes;
    }

    private function detecterSeparateur(string $enteteLigne): string
    {
        $nbTab = substr_count($enteteLigne, "\t");
        $nbSemi = substr_count($enteteLigne, ';');
        $nbComma = substr_count($enteteLigne, ',');

        if ($nbTab >= $nbSemi && $nbTab >= $nbComma && $nbTab > 0) {
            return "\t";
        }
        if ($nbSemi >= $nbComma && $nbSemi > 0) {
            return ';';
        }

        return ',';
    }

    /**
     * @param list<string> $entetes
     * @return array<string, ?int>
     */
    private function detecterIndexColonnes(array $entetes, ?string $colonneRepasForcee): array
    {
        $map = [
            'dossard' => null,
            'nom' => null,
            'prenom' => null,
            'email' => null,
            'annee' => null,
            'etat' => null,
            'phone' => null,
            'pps' => null,
            'att_mineur' => null,
            'anotations' => null,
            'formule' => null,
            'repas' => null,
        ];

        $forceeNorm = $colonneRepasForcee !== null && trim($colonneRepasForcee) !== ''
            ? $this->normaliserEntete($colonneRepasForcee)
            : null;

        foreach ($entetes as $idx => $brut) {
            $h = $this->normaliserEntete($brut);
            if ($h === '') {
                continue;
            }

            if ($forceeNorm !== null && $h === $forceeNorm) {
                $map['repas'] = $idx;
            }

            if ($map['dossard'] === null && in_array($h, ['dossard', 'num dossard', 'numero dossard', 'numero de dossard'], true)) {
                $map['dossard'] = $idx;
            } elseif ($map['nom'] === null && $h === 'nom') {
                $map['nom'] = $idx;
            } elseif ($map['prenom'] === null && in_array($h, ['prenom', 'prénom'], true)) {
                $map['prenom'] = $idx;
            } elseif ($map['email'] === null && in_array($h, ['mail', 'email', 'e-mail', 'adresse mail', 'courriel'], true)) {
                $map['email'] = $idx;
            } elseif ($map['annee'] === null && (str_contains($h, 'annee naissance') || str_contains($h, 'date naissance') || $h === 'annee')) {
                $map['annee'] = $idx;
            } elseif ($map['etat'] === null && $h === 'etat') {
                $map['etat'] = $idx;
            } elseif ($map['phone'] === null && in_array($h, ['gsm', 'telephone', 'tel', 'phone', 'portable'], true)) {
                $map['phone'] = $idx;
            } elseif ($map['pps'] === null && str_contains($h, 'pps') && str_contains($h, 'statut')) {
                $map['pps'] = $idx;
            } elseif ($map['att_mineur'] === null && str_contains($h, 'mineur') && str_contains($h, 'statut')) {
                $map['att_mineur'] = $idx;
            } elseif ($map['anotations'] === null && in_array($h, ['annotations', 'anotations', 'remarques'], true)) {
                $map['anotations'] = $idx;
            } elseif ($map['formule'] === null && in_array($h, ['formule', 'option', 'options'], true)) {
                $map['formule'] = $idx;
            } elseif ($map['repas'] === null && str_contains($h, 'repas')) {
                $map['repas'] = $idx;
            }
        }

        // Repli tolérant si la colonne PPS ne contient pas "statut"
        if ($map['pps'] === null) {
            foreach ($entetes as $idx => $brut) {
                if ($this->normaliserEntete($brut) === 'pps') {
                    $map['pps'] = $idx;
                    break;
                }
            }
        }

        return $map;
    }

    private function normaliserEntete(string $entete): string
    {
        $sansAccent = LegacyStringHelper::strToNoAccent(trim($entete));
        $lower = mb_strtolower($sansAccent);

        return trim((string) preg_replace('/\s+/', ' ', $lower));
    }

    private function nettoyerValeur(string $valeur): string
    {
        $v = trim($valeur);
        // Retire la notation Excel ="..." utilisée dans les exports onsinscrit.com
        if (preg_match('/^="(.*)"$/', $v, $m)) {
            $v = $m[1];
        }

        return trim(str_replace('"', '', $v));
    }

    private function extraireAnnee(string $valeur): string
    {
        if (preg_match('/\b(19\d{2}|20\d{2})\b/', $valeur, $m)) {
            return $m[1];
        }

        return '';
    }

    private function cleIdentite(string $nom, string $prenom, string $nomPrenom = ''): string
    {
        $n = mb_strtoupper(LegacyStringHelper::strToNoAccent(trim($nom)));
        $p = mb_strtoupper(LegacyStringHelper::strToNoAccent(trim($prenom)));

        if ($n !== '' || $p !== '') {
            return trim((string) preg_replace('/\s+/', ' ', "{$n} {$p}"));
        }

        return mb_strtoupper(LegacyStringHelper::strToNoAccent(trim((string) preg_replace('/\s+/', ' ', $nomPrenom))));
    }

    /**
     * @param array<string, array<string, mixed>> $parDossard
     * @param array<string, list<array<string, mixed>>> $parIdentite
     * @return array{statut: 'ok'|'non_trouve'|'ambigu', row?: array<string, mixed>}
     */
    private function resoudreParticipant(
        string $dossardCsv,
        string $nomCsv,
        string $prenomCsv,
        string $anneeCsv,
        array $parDossard,
        array $parIdentite,
    ): array {
        if ($dossardCsv !== '' && isset($parDossard[$dossardCsv])) {
            return ['statut' => 'ok', 'row' => $parDossard[$dossardCsv]];
        }

        $cle = $this->cleIdentite($nomCsv, $prenomCsv);
        if ($cle === '' || !isset($parIdentite[$cle])) {
            return ['statut' => 'non_trouve'];
        }

        $candidats = $parIdentite[$cle];
        if (count($candidats) === 1) {
            return ['statut' => 'ok', 'row' => $candidats[0]];
        }

        // Départage d'homonymes par année de naissance si disponible
        if ($anneeCsv !== '') {
            $filtres = array_values(array_filter(
                $candidats,
                static fn (array $r): bool => trim((string) ($r['annee'] ?? '')) === $anneeCsv
            ));
            if (count($filtres) === 1) {
                return ['statut' => 'ok', 'row' => $filtres[0]];
            }
        }

        return ['statut' => 'ambigu'];
    }

    /**
     * Calcule le nombre total de repas et le libellé d'options depuis les colonnes Formule / Repas.
     *
     * @return array{0: int, 1: ?string}
     */
    private function calculerRepasEtOptions(string $formuleVal, string $repasColVal): array
    {
        $repasNb = 0;
        $details = [];

        if ($formuleVal !== '') {
            $details[] = $formuleVal;
            $formuleLower = mb_strtolower(LegacyStringHelper::strToNoAccent($formuleVal));
            if (str_contains($formuleLower, 'repas') && !str_contains($formuleLower, 'sans repas')) {
                if (preg_match('/(\d+)\s*repas/i', $formuleLower, $m)) {
                    $repasNb += (int) $m[1];
                } else {
                    ++$repasNb;
                }
            }
        }

        if ($repasColVal !== '') {
            $repasLower = mb_strtolower(LegacyStringHelper::strToNoAccent($repasColVal));
            if (ctype_digit($repasColVal)) {
                $nb = (int) $repasColVal;
                $repasNb += $nb;
                if ($nb > 0) {
                    $details[] = sprintf('%d repas suppl.', $nb);
                }
            } elseif (in_array($repasLower, ['oui', 'yes', 'o', '1'], true)) {
                ++$repasNb;
                $details[] = 'Repas : Oui';
            } elseif (!in_array($repasLower, ['non', 'no', 'n', '0', 'aucun', '-'], true)) {
                if (preg_match('/(\d+)/', $repasColVal, $m)) {
                    $repasNb += (int) $m[1];
                }
                $details[] = $repasColVal;
            }
        }

        $optionsDetail = $details !== [] ? implode(' | ', array_unique($details)) : null;

        return [$repasNb, $optionsDetail];
    }
}
