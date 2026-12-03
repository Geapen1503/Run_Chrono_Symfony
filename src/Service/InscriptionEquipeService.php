<?php

namespace App\Service;

use App\Model\EquipeInscriptionData;
use App\Model\EquipeMode;
use App\Model\MembreEquipeData;
use Psr\Log\LoggerInterface;

/**
 * Service métier unifié pour l'inscription et la modification sur place des équipes DUO et TRIO (tables run_*).
 * Équivalent modernisé de 15_GET_run_form_ajout_COUREUR_EQUIPE*.php + 15R_run_form_ajout_COUREUR_EQUIPE*.php.
 */
final class InscriptionEquipeService
{
    public function __construct(
        private readonly InscriptionTableRunService $tableRunService,
        private readonly CategorieFfaCalculator $categorieCalculator,
        private readonly ClubNormalizer $clubNormalizer,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Calcule le sexe collectif d'une équipe : H si tous H, F si tous F, sinon X (mixte).
     *
     * @param list<string> $sexes
     */
    public function calculerSexeCollectif(array $sexes): string
    {
        $normalises = array_values(array_unique(array_map(
            static fn (string $s): string => strtoupper(trim($s)),
            $sexes
        )));

        if (count($normalises) === 1 && in_array($normalises[0], ['H', 'F'], true)) {
            return $normalises[0];
        }

        return 'X';
    }

    /**
     * Calcule l'année de référence d'équipe comme l'ancien site : moyenne arrondie au supérieur.
     *
     * @param list<int> $annees
     */
    public function calculerAnneeMoyenne(array $annees): int
    {
        if ($annees === []) {
            return (int) date('Y');
        }

        return (int) ceil(array_sum($annees) / count($annees));
    }

    /**
     * Formate les colonnes nom / prenom / nom_prenom selon les conventions legacy DUO / TRIO,
     * en tronquant proprement aux tailles réelles des colonnes de la table run_*.
     *
     * @param list<MembreEquipeData> $membres
     * @param array<string, int> $longueursColonnes
     * @return array{nom: string, prenom: string, nom_prenom: string}
     */
    public function formaterIdentiteEquipe(
        EquipeMode $mode,
        array $membres,
        array $longueursColonnes = [],
    ): array {
        $identites = [];
        foreach ($membres as $membre) {
            $nom = $this->clubNormalizer->normaliserIdentite($membre->nom);
            $prenom = $this->clubNormalizer->normaliserIdentite($membre->prenom);
            $identites[] = trim("{$nom} {$prenom}");
        }

        $nomBrut = $mode->prefixe().' '.($identites[0] ?? '');
        $restants = array_slice($identites, 1);

        if ($mode === EquipeMode::Duo) {
            $prenomBrut = $restants[0] ?? '';
            $nomPrenomBrut = trim($nomBrut.' '.$prenomBrut);
        } else {
            $prenomBrut = implode('-', $restants);
            $nomPrenomBrut = $nomBrut.($prenomBrut !== '' ? '-'.$prenomBrut : '');
        }

        return [
            'nom' => $this->tableRunService->tronquerPourColonne('nom', $nomBrut, $longueursColonnes),
            'prenom' => $this->tableRunService->tronquerPourColonne('prenom', $prenomBrut, $longueursColonnes),
            'nom_prenom' => $this->tableRunService->tronquerPourColonne('nom_prenom', $nomPrenomBrut, $longueursColonnes),
        ];
    }

    /**
     * Décode une fiche existante de la table run_* en liste de membres pour pré-remplir DUO ou TRIO.
     *
     * @param array<string, mixed> $fiche
     * @return list<array{nom: string, prenom: string, sexe: string, annee: ?int}>
     */
    public function extraireMembresDepuisFiche(array $fiche, EquipeMode $mode): array
    {
        $nomBrut = trim((string) ($fiche['nom'] ?? ''));
        $prenomBrut = trim((string) ($fiche['prenom'] ?? ''));
        $nomPrenomBrut = trim((string) ($fiche['nom_prenom'] ?? ''));
        $sexeFiche = strtoupper(trim((string) ($fiche['sexe'] ?? '')));
        $anneeFiche = isset($fiche['annee']) && is_numeric($fiche['annee']) ? (int) $fiche['annee'] : null;

        // Pour un sexe homogène (H ou F), on connaît avec certitude le sexe de chaque coureur.
        // En mixte (X), on laisse vide pour éviter de deviner arbitrairement lors d'une modification.
        $sexeMembre = in_array($sexeFiche, ['H', 'F'], true) ? $sexeFiche : '';

        $segments = [];
        if ($mode === EquipeMode::Trio) {
            $sansPrefixeNp = $this->retirerPrefixeEquipe($nomPrenomBrut);
            if ($sansPrefixeNp !== '' && str_contains($sansPrefixeNp, '-')) {
                $candidats = array_map('trim', explode('-', $sansPrefixeNp, 3));
                if (count($candidats) === 3) {
                    $segments = $candidats;
                }
            }

            if ($segments === []) {
                $seg1 = $this->retirerPrefixeEquipe($nomBrut);
                $reste = $prenomBrut !== '' ? array_map('trim', explode('-', $prenomBrut, 2)) : [];
                $segments = [$seg1, $reste[0] ?? '', $reste[1] ?? ''];
            }
        } else {
            $seg1 = $this->retirerPrefixeEquipe($nomBrut);
            $seg2 = $prenomBrut;
            $segments = [$seg1, $seg2];
        }

        $membres = [];
        for ($i = 0; $i < $mode->taille(); ++$i) {
            [$nomMembre, $prenomMembre] = $this->separerNomEtPrenom($segments[$i] ?? '');
            $membres[] = [
                'nom' => $nomMembre,
                'prenom' => $prenomMembre,
                'sexe' => $sexeMembre,
                'annee' => $anneeFiche,
            ];
        }

        return $membres;
    }

    /**
     * Pré-remplit un DTO EquipeInscriptionData depuis une fiche existante trouvée en base.
     *
     * @param array<string, mixed> $fiche
     */
    public function hydraterDtoDepuisFiche(array $fiche, EquipeMode $mode): EquipeInscriptionData
    {
        $dto = new EquipeInscriptionData();
        $dto->dossard = isset($fiche['dossard']) ? (int) $fiche['dossard'] : null;
        $dto->nomEquipe = ($fiche['club'] ?? '') !== '' ? (string) $fiche['club'] : null;

        foreach ($this->extraireMembresDepuisFiche($fiche, $mode) as $m) {
            $membre = new MembreEquipeData();
            $membre->nom = $m['nom'];
            $membre->prenom = $m['prenom'];
            $membre->sexe = $m['sexe'];
            $membre->annee = $m['annee'];
            $dto->membres[] = $membre;
        }

        return $dto;
    }

    /**
     * Insère ou met à jour une équipe DUO ou TRIO dans la table run_* de l'événement actif.
     *
     * @param array<string, mixed> $evenement
     * @return array<string, mixed>
     */
    public function enregistrerEquipe(
        array $evenement,
        EquipeMode $mode,
        EquipeInscriptionData $data,
        string $operateur = 'admin',
    ): array {
        $tableRun = trim((string) ($evenement['table_run'] ?? ''));
        $longueurs = $this->tableRunService->getLongueursColonnes($tableRun);

        $dossard = (int) $data->dossard;
        $membres = array_slice($data->membres, 0, $mode->taille());

        $sexes = array_map(static fn (MembreEquipeData $m): string => $m->sexe, $membres);
        $annees = array_map(static fn (MembreEquipeData $m): int => (int) $m->annee, $membres);

        $sexeCollectif = $this->calculerSexeCollectif($sexes);
        $anneeMoyenne = $this->calculerAnneeMoyenne($annees);
        $categories = $this->categorieCalculator->calculerAvecSexe($anneeMoyenne, $sexeCollectif);

        $identite = $this->formaterIdentiteEquipe($mode, $membres, $longueurs);
        $club = $this->clubNormalizer->normaliserClub($data->nomEquipe);
        $resolution = $this->tableRunService->resoudreDistance($evenement, $dossard, $data->distanceManuelle);

        $donnees = [
            'dossard' => (string) $dossard,
            'nom_prenom' => $identite['nom_prenom'],
            'annee' => (string) $anneeMoyenne,
            'categorie' => $categories['categorie'],
            'sexe' => $sexeCollectif,
            'club' => $club,
            'licence' => '',
            'distance' => $resolution['distance'],
            'nom' => $identite['nom'],
            'prenom' => $identite['prenom'],
            'categorie_2019' => $categories['categorie_2019'],
        ];

        $persistance = $this->tableRunService->persisterLigne($evenement, $dossard, $donnees);

        $this->logger->info('Inscription équipe enregistrée', [
            'mode' => $mode->libelle(),
            'evenement' => $evenement['id_html'] ?? '',
            'table_run' => $persistance['table_run'],
            'action' => $persistance['action'],
            'dossard' => $dossard,
            'nom_prenom' => $identite['nom_prenom'],
            'distance' => $resolution['distance'],
            'categorie' => $categories['categorie'],
            'operateur' => $operateur,
        ]);

        return [
            'action' => $persistance['action'],
            'mode' => $mode->libelle(),
            'dossard' => $dossard,
            'nom_prenom' => $identite['nom_prenom'],
            'distance' => $resolution['distance'],
            'hors_plage' => $resolution['hors_plage'],
            'categorie' => $categories['categorie'],
            'total_participants' => $persistance['total_participants'],
        ];
    }

    private function retirerPrefixeEquipe(string $valeur): string
    {
        $nettoye = trim($valeur);
        $motif = '/^(?:DUO|TRIO)\s+/i';
        if (preg_match($motif, $nettoye) === 1) {
            return trim((string) preg_replace($motif, '', $nettoye, 1));
        }

        return $nettoye;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function separerNomEtPrenom(string $segment): array
    {
        $segment = trim($segment);
        if ($segment === '') {
            return ['', ''];
        }

        $parties = preg_split('/\s+/', $segment, 2) ?: [];

        return [
            trim($parties[0] ?? ''),
            trim($parties[1] ?? ''),
        ];
    }
}
