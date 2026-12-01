<?php

namespace App\Service;

use App\Entity\DossardRetrait;
use App\Repository\DossardRetraitRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Orchestration métier de la distribution des dossards (synchronisation, contrôle dossier, scan et compteurs).
 * S'appuie sur la table compagnon rc_dossard_retrait sans jamais altérer la structure des tables run_*.
 */
class DossardDistributionService
{
    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly DossardRetraitRepository $retraitRepository,
        private readonly ParticipantsService $participantsService,
        private readonly EvenementActifService $evenementActifService,
    ) {
    }

    /**
     * Synchronise les inscrits d'une table run_* avec rc_dossard_retrait de façon idempotente.
     * Crée uniquement les fiches manquantes avec leur jeton QR unique, sans écraser les retraits/options existants.
     *
     * @param array<string, mixed> $evenement
     * @return array{crees: int, total: int, table_run_existe: bool}
     */
    public function synchroniserEvenement(array $evenement): array
    {
        $idHtml = trim((string) ($evenement['id_html'] ?? ''));
        $tableRun = trim((string) ($evenement['table_run'] ?? ''));

        if ($idHtml === '' || !$this->participantsService->tableExists($tableRun)) {
            return ['crees' => 0, 'total' => 0, 'table_run_existe' => false];
        }

        $dossards = $this->db->fetchFirstColumn("SELECT DISTINCT dossard FROM `{$tableRun}` WHERE dossard IS NOT NULL AND TRIM(dossard) != ''");
        $existants = $this->retraitRepository->findIndexedByDossardForEvent($idHtml);

        $crees = 0;
        $vus = [];

        foreach ($dossards as $rawDossard) {
            $dossard = trim((string) $rawDossard);
            if ($dossard === '' || isset($vus[$dossard])) {
                continue;
            }
            $vus[$dossard] = true;

            if (!isset($existants[$dossard])) {
                $fiche = new DossardRetrait($idHtml, $dossard);
                $this->em->persist($fiche);
                ++$crees;
            }
        }

        if ($crees > 0) {
            $this->em->flush();
        }

        return [
            'crees' => $crees,
            'total' => count($vus),
            'table_run_existe' => true,
        ];
    }

    /**
     * Garantit l'existence d'une fiche DossardRetrait pour un (idHtml, dossard) donné.
     */
    public function obtenirOuCreerPourDossard(string $idHtml, string $dossard): DossardRetrait
    {
        $dossard = trim($dossard);
        $fiche = $this->retraitRepository->findOneByEventAndDossard($idHtml, $dossard);
        if ($fiche !== null) {
            return $fiche;
        }

        $fiche = new DossardRetrait($idHtml, $dossard);
        $this->em->persist($fiche);
        $this->em->flush();

        return $fiche;
    }

    /**
     * Charge la liste complète des participants enrichie avec leur suivi QR/retrait/repas et les compteurs temps réel.
     *
     * @param array<string, mixed> $evenement
     * @return array<string, mixed>
     */
    public function getTableauPreparation(array $evenement, bool $autoSync = true): array
    {
        $idHtml = trim((string) ($evenement['id_html'] ?? ''));
        $tableRun = trim((string) ($evenement['table_run'] ?? ''));

        if ($idHtml === '' || !$this->participantsService->tableExists($tableRun)) {
            return [
                'table_run_existe' => false,
                'has_pps_schema' => false,
                'participants' => [],
                'courses_stats' => [],
                'compteurs' => $this->creerCompteursVides(),
            ];
        }

        if ($autoSync) {
            $this->synchroniserEvenement($evenement);
        }

        $colonnes = $this->participantsService->getColonnesTable($tableRun);
        $hasPpsSchema = $this->participantsService->possedeColonnesPps($colonnes);

        $lignes = $this->db->fetchAllAssociative("SELECT * FROM `{$tableRun}`");
        $retraitsIndex = $this->retraitRepository->findIndexedByDossardForEvent($idHtml);

        $participants = [];
        $statsParCourse = [];
        $compteurs = $this->creerCompteursVides();

        foreach ($lignes as $ligne) {
            $dossard = trim((string) ($ligne['dossard'] ?? ''));
            if ($dossard === '') {
                continue;
            }

            $retrait = $retraitsIndex[$dossard] ?? null;
            $fiche = $this->construireFicheEnrichie($ligne, $retrait, $hasPpsSchema);
            $participants[] = $fiche;

            ++$compteurs['total_inscrits'];
            if ($fiche['dossier_complet']) {
                ++$compteurs['dossiers_complets'];
            } else {
                ++$compteurs['dossiers_incomplets'];
            }
            if ($fiche['email_effectif'] !== null) {
                ++$compteurs['avec_email'];
            }
            if ($fiche['mail_envoye_le'] !== null) {
                ++$compteurs['mails_envoyes'];
            }
            if ($fiche['est_retire']) {
                ++$compteurs['dossards_distribues'];
                $compteurs['repas_distribues'] += $fiche['repas_nb'];
            }
            $compteurs['repas_reserves'] += $fiche['repas_nb'];

            $course = $fiche['distance'] !== '' ? $fiche['distance'] : 'Non définie';
            if (!isset($statsParCourse[$course])) {
                $statsParCourse[$course] = [
                    'course' => $course,
                    'inscrits' => 0,
                    'distribues' => 0,
                    'restants' => 0,
                    'repas_reserves' => 0,
                    'repas_distribues' => 0,
                ];
            }
            ++$statsParCourse[$course]['inscrits'];
            $statsParCourse[$course]['repas_reserves'] += $fiche['repas_nb'];
            if ($fiche['est_retire']) {
                ++$statsParCourse[$course]['distribues'];
                $statsParCourse[$course]['repas_distribues'] += $fiche['repas_nb'];
            }
        }

        $compteurs['dossards_restants'] = max(0, $compteurs['total_inscrits'] - $compteurs['dossards_distribues']);
        foreach ($statsParCourse as &$stat) {
            $stat['restants'] = max(0, $stat['inscrits'] - $stat['distribues']);
        }
        unset($stat);

        usort($participants, static function (array $a, array $b): int {
            if ($a['dossard_num'] !== $b['dossard_num']) {
                return $a['dossard_num'] <=> $b['dossard_num'];
            }

            return strcmp($a['nom_complet'], $b['nom_complet']);
        });

        return [
            'table_run_existe' => true,
            'has_pps_schema' => $hasPpsSchema,
            'participants' => $participants,
            'courses_stats' => array_values($statsParCourse),
            'compteurs' => $compteurs,
        ];
    }

    /**
     * Retourne les compteurs rapides de distribution pour un événement.
     *
     * @param array<string, mixed> $evenement
     * @return array<string, int>
     */
    public function getCompteursRapides(array $evenement): array
    {
        $idHtml = trim((string) ($evenement['id_html'] ?? ''));
        $tableRun = trim((string) ($evenement['table_run'] ?? ''));

        if ($idHtml === '' || !$this->participantsService->tableExists($tableRun)) {
            return $this->creerCompteursVides();
        }

        $totalInscrits = (int) $this->db->fetchOne(
            "SELECT COUNT(DISTINCT dossard) FROM `{$tableRun}` WHERE dossard IS NOT NULL AND TRIM(dossard) != ''"
        );
        $agg = $this->retraitRepository->getCompteursForEvent($idHtml);

        return [
            'total_inscrits' => $totalInscrits,
            'dossiers_complets' => 0,
            'dossiers_incomplets' => 0,
            'avec_email' => 0,
            'mails_envoyes' => $agg['mails_envoyes'],
            'dossards_distribues' => $agg['retires'],
            'dossards_restants' => max(0, $totalInscrits - $agg['retires']),
            'repas_reserves' => $agg['repas_reserves'],
            'repas_distribues' => $agg['repas_distribues'],
        ];
    }

    /**
     * Résout un participant complet à partir du jeton QR scanné (sans exiger de connaître l'événement à l'avance).
     *
     * @return array<string, mixed>|null
     */
    public function resoudreParQrToken(string $token, bool $incrementerScan = true): ?array
    {
        $retrait = $this->retraitRepository->findOneByQrToken($token);
        if ($retrait === null) {
            return null;
        }

        $evenement = $this->evenementActifService->trouverEvenementParId($retrait->getIdHtml());
        if ($evenement === null) {
            return null;
        }

        $tableRun = trim((string) ($evenement['table_run'] ?? ''));
        if (!$this->participantsService->tableExists($tableRun)) {
            return null;
        }

        $ligne = $this->db->fetchAssociative(
            "SELECT * FROM `{$tableRun}` WHERE dossard = :dossard LIMIT 1",
            ['dossard' => $retrait->getDossard()]
        );
        if (!$ligne) {
            return null;
        }

        if ($incrementerScan) {
            $retrait->incrementerScans();
            $this->em->flush();
        }

        $colonnes = $this->participantsService->getColonnesTable($tableRun);
        $hasPpsSchema = $this->participantsService->possedeColonnesPps($colonnes);

        return [
            'evenement' => $evenement,
            'retrait' => $retrait,
            'fiche' => $this->construireFicheEnrichie($ligne, $retrait, $hasPpsSchema),
            'compteurs' => $this->getCompteursRapides($evenement),
        ];
    }

    /**
     * Charge une fiche complète à partir de l'identifiant rc_dossard_retrait.
     *
     * @return array<string, mixed>|null
     */
    public function resoudreParRetraitId(int $retraitId): ?array
    {
        $retrait = $this->retraitRepository->find($retraitId);
        if ($retrait === null) {
            return null;
        }

        $evenement = $this->evenementActifService->trouverEvenementParId($retrait->getIdHtml());
        if ($evenement === null) {
            return null;
        }

        $tableRun = trim((string) ($evenement['table_run'] ?? ''));
        if (!$this->participantsService->tableExists($tableRun)) {
            return null;
        }

        $ligne = $this->db->fetchAssociative(
            "SELECT * FROM `{$tableRun}` WHERE dossard = :dossard LIMIT 1",
            ['dossard' => $retrait->getDossard()]
        );
        if (!$ligne) {
            return null;
        }

        $colonnes = $this->participantsService->getColonnesTable($tableRun);
        $hasPpsSchema = $this->participantsService->possedeColonnesPps($colonnes);

        return [
            'evenement' => $evenement,
            'retrait' => $retrait,
            'fiche' => $this->construireFicheEnrichie($ligne, $retrait, $hasPpsSchema),
            'compteurs' => $this->getCompteursRapides($evenement),
        ];
    }

    /**
     * Recherche rapide sur l'événement actif (dossard exact/partiel ou nom/prénom) pour secours sans QR.
     *
     * @param array<string, mixed> $evenement
     * @return list<array<string, mixed>>
     */
    public function rechercherParticipants(array $evenement, string $terme, int $limit = 15): array
    {
        $terme = trim($terme);
        $idHtml = trim((string) ($evenement['id_html'] ?? ''));
        $tableRun = trim((string) ($evenement['table_run'] ?? ''));

        if ($terme === '' || $idHtml === '' || !$this->participantsService->tableExists($tableRun)) {
            return [];
        }

        $limit = max(1, min(50, $limit));
        $this->synchroniserEvenement($evenement);

        $like = '%' . addcslashes($terme, '%_\\') . '%';
        $lignes = $this->db->fetchAllAssociative(
            "SELECT * FROM `{$tableRun}`
             WHERE dossard = :exact
                OR dossard LIKE :like
                OR nom_prenom LIKE :like
             ORDER BY (dossard = :exact) DESC, CAST(dossard AS UNSIGNED) ASC
             LIMIT {$limit}",
            [
                'exact' => $terme,
                'like' => $like,
            ]
        );

        if ($lignes === []) {
            return [];
        }

        $colonnes = $this->participantsService->getColonnesTable($tableRun);
        $hasPpsSchema = $this->participantsService->possedeColonnesPps($colonnes);
        $retraitsIndex = $this->retraitRepository->findIndexedByDossardForEvent($idHtml);

        $resultats = [];
        foreach ($lignes as $ligne) {
            $dossard = trim((string) ($ligne['dossard'] ?? ''));
            if ($dossard === '') {
                continue;
            }
            $retrait = $retraitsIndex[$dossard] ?? $this->obtenirOuCreerPourDossard($idHtml, $dossard);
            $resultats[] = $this->construireFicheEnrichie($ligne, $retrait, $hasPpsSchema);
        }

        return $resultats;
    }

    /**
     * Valide la remise d'un dossard (avec garde-fou anti-double-distribution et contrôle dossier complet).
     *
     * @return array{statut: 'ok'|'deja_retire'|'dossier_incomplet'|'introuvable', message: string, fiche: ?array<string, mixed>, compteurs: array<string, int>}
     */
    public function validerRetrait(
        int $retraitId,
        string $operateur,
        bool $regulariserSurPlace = false,
        ?string $noteRegularisation = null,
    ): array {
        $bundle = $this->resoudreParRetraitId($retraitId);
        if ($bundle === null) {
            return [
                'statut' => 'introuvable',
                'message' => 'Fiche participant introuvable.',
                'fiche' => null,
                'compteurs' => $this->creerCompteursVides(),
            ];
        }

        /** @var DossardRetrait $retrait */
        $retrait = $bundle['retrait'];
        $evenement = $bundle['evenement'];
        $fiche = $bundle['fiche'];

        // Mise à jour conditionnelle atomique pour éviter les doubles validations concurrentes entre bénévoles
        if ($retrait->estRetire()) {
            return [
                'statut' => 'deja_retire',
                'message' => sprintf(
                    'Dossard #%s déjà distribué le %s par %s.',
                    $retrait->getDossard(),
                    $retrait->getRetireLe()?->format('d/m/Y à H:i') ?? '—',
                    $retrait->getRetirePar() ?? 'inconnu'
                ),
                'fiche' => $fiche,
                'compteurs' => $bundle['compteurs'],
            ];
        }

        if (!$fiche['dossier_complet'] && !$regulariserSurPlace) {
            return [
                'statut' => 'dossier_incomplet',
                'message' => sprintf(
                    'Dossier incomplet (%s). Vérifiez le justificatif avant de remettre le dossard.',
                    $fiche['dossier_motif'] ?? 'pièce manquante'
                ),
                'fiche' => $fiche,
                'compteurs' => $bundle['compteurs'],
            ];
        }

        $now = new \DateTimeImmutable();
        $operateurClean = mb_substr(trim($operateur) ?: 'benevole', 0, 100);

        $sqlSetRegularise = '';
        $params = [
            'id' => $retrait->getId(),
            'retireLe' => $now->format('Y-m-d H:i:s'),
            'retirePar' => $operateurClean,
            'modifieLe' => $now->format('Y-m-d H:i:s'),
        ];

        if (!$fiche['dossier_complet'] && $regulariserSurPlace) {
            $note = trim((string) $noteRegularisation);
            $sqlSetRegularise = ', regularise_le = :regLe, regularise_par = :regPar, regularise_note = :regNote';
            $params['regLe'] = $now->format('Y-m-d H:i:s');
            $params['regPar'] = $operateurClean;
            $params['regNote'] = mb_substr($note !== '' ? $note : 'Justificatif vérifié sur place', 0, 255);
        }

        $affected = $this->db->executeStatement(
            "UPDATE rc_dossard_retrait
             SET retire_le = :retireLe, retire_par = :retirePar, modifie_le = :modifieLe{$sqlSetRegularise}
             WHERE id = :id AND retire_le IS NULL",
            $params
        );

        $this->em->refresh($retrait);
        $bundleMaj = $this->resoudreParRetraitId((int) $retrait->getId());

        if ($affected === 0) {
            return [
                'statut' => 'deja_retire',
                'message' => sprintf(
                    'Dossard #%s déjà distribué le %s par %s.',
                    $retrait->getDossard(),
                    $retrait->getRetireLe()?->format('d/m/Y à H:i') ?? '—',
                    $retrait->getRetirePar() ?? 'inconnu'
                ),
                'fiche' => $bundleMaj['fiche'] ?? $fiche,
                'compteurs' => $bundleMaj['compteurs'] ?? $this->getCompteursRapides($evenement),
            ];
        }

        return [
            'statut' => 'ok',
            'message' => sprintf('Dossard #%s remis à %s.', $retrait->getDossard(), $fiche['nom_complet']),
            'fiche' => $bundleMaj['fiche'] ?? $fiche,
            'compteurs' => $bundleMaj['compteurs'] ?? $this->getCompteursRapides($evenement),
        ];
    }

    public function annulerRetrait(DossardRetrait $retrait): void
    {
        $retrait->annulerRetrait();
        $this->em->flush();
    }

    public function mettreAJourOptions(
        DossardRetrait $retrait,
        int $repasNb,
        ?string $optionsDetail,
        ?string $emailOverride,
    ): void {
        $retrait->setRepasNb($repasNb);
        $retrait->setOptionsDetail($optionsDetail);
        $retrait->setEmailOverride($emailOverride);
        $retrait->touch();
        $this->em->flush();
    }

    /**
     * Construit le tableau normalisé d'un participant en fusionnant table run_* et rc_dossard_retrait.
     *
     * @param array<string, mixed> $ligne
     * @return array<string, mixed>
     */
    private function construireFicheEnrichie(array $ligne, ?DossardRetrait $retrait, bool $hasPpsSchema): array
    {
        $dossard = trim((string) ($ligne['dossard'] ?? ''));
        $nom = trim((string) ($ligne['nom'] ?? ''));
        $prenom = trim((string) ($ligne['prenom'] ?? ''));
        $nomComplet = trim((string) ($ligne['nom_prenom'] ?? ''));
        if ($nomComplet === '') {
            $nomComplet = trim("{$nom} {$prenom}");
        }

        $statutDossier = $this->participantsService->evaluerStatutDossier($ligne, $hasPpsSchema);
        $estRegularise = $retrait !== null && $retrait->estRegularise();
        $dossierComplet = $statutDossier['complet'] || $estRegularise;

        if (!$statutDossier['has_pps_schema']) {
            $statutLabel = 'Non vérifié (pas de colonnes PPS)';
        } elseif ($estRegularise && !$statutDossier['complet']) {
            $statutLabel = 'Complet (régularisé sur place)';
        } elseif ($dossierComplet) {
            $statutLabel = 'Complet';
        } else {
            $statutLabel = 'Incomplet';
        }

        $emailRun = trim((string) ($ligne['email'] ?? ''));
        $emailOverride = $retrait?->getEmailOverride();
        $emailEffectif = $emailOverride ?: ($emailRun !== '' ? $emailRun : null);
        if ($emailEffectif !== null && !filter_var($emailEffectif, \FILTER_VALIDATE_EMAIL)) {
            $emailEffectif = null;
        }

        return [
            'retrait_id' => $retrait?->getId(),
            'qr_token' => $retrait?->getQrToken(),
            'dossard' => $dossard,
            'dossard_num' => ctype_digit($dossard) ? (int) $dossard : (int) preg_replace('/\D+/', '', $dossard),
            'nom' => $nom,
            'prenom' => $prenom,
            'nom_complet' => $nomComplet,
            'sexe' => strtoupper(trim((string) ($ligne['sexe'] ?? ''))),
            'categorie' => trim((string) ($ligne['categorie'] ?? '')),
            'distance' => trim((string) ($ligne['distance'] ?? '')),
            'club' => trim((string) ($ligne['club'] ?? '')),
            'licence' => trim((string) ($ligne['licence'] ?? '')),
            'phone' => trim((string) ($ligne['phone'] ?? '')),
            'email_run' => $emailRun !== '' ? $emailRun : null,
            'email_override' => $emailOverride,
            'email_effectif' => $emailEffectif,
            'has_pps_schema' => $statutDossier['has_pps_schema'],
            'dossier_complet' => $dossierComplet,
            'dossier_statut_label' => $statutLabel,
            'dossier_motif' => $statutDossier['motif'],
            'dossier_annotation' => $statutDossier['annotation'],
            'est_regularise' => $estRegularise,
            'regularise_le' => $retrait?->getRegulariseLe()?->format('d/m/Y H:i'),
            'regularise_par' => $retrait?->getRegularisePar(),
            'regularise_note' => $retrait?->getRegulariseNote(),
            'repas_nb' => $retrait?->getRepasNb() ?? 0,
            'options_detail' => $retrait?->getOptionsDetail(),
            'mail_envoye_le' => $retrait?->getMailEnvoyeLe()?->format('d/m/Y H:i'),
            'mail_destinataire' => $retrait?->getMailDestinataire(),
            'est_retire' => $retrait !== null && $retrait->estRetire(),
            'retire_le' => $retrait?->getRetireLe()?->format('d/m/Y H:i'),
            'retire_par' => $retrait?->getRetirePar(),
            'nb_scans' => $retrait?->getNbScans() ?? 0,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function creerCompteursVides(): array
    {
        return [
            'total_inscrits' => 0,
            'dossiers_complets' => 0,
            'dossiers_incomplets' => 0,
            'avec_email' => 0,
            'mails_envoyes' => 0,
            'dossards_distribues' => 0,
            'dossards_restants' => 0,
            'repas_reserves' => 0,
            'repas_distribues' => 0,
        ];
    }
}
