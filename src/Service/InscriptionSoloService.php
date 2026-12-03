<?php

namespace App\Service;

use App\Model\CoureurSoloData;
use Psr\Log\LoggerInterface;

/**
 * Service métier pour l'inscription et la modification à la volée d'un coureur solo (tables run_*).
 * Équivalent modernisé et sécurisé de dag/15_GET_run_form_ajout.php + 15R_run_form_ajout_COUREUR_SOLO.php.
 */
final class InscriptionSoloService
{
    public function __construct(
        private readonly InscriptionTableRunService $tableRunService,
        private readonly CategorieFfaCalculator $categorieCalculator,
        private readonly ClubNormalizer $clubNormalizer,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Charge le contexte complet d'un événement actif pour l'écran Inscription > Coureur (solo).
     *
     * @param array<string, mixed> $evenement
     * @return array<string, mixed>
     */
    public function getContexte(array $evenement): array
    {
        return $this->tableRunService->getContexte($evenement);
    }

    /**
     * Recherche un coureur par son numéro de dossard dans la table run_* active.
     *
     * @param array<string, mixed> $evenement
     * @return array<string, mixed>|null
     */
    public function rechercherParDossard(array $evenement, int $dossard): ?array
    {
        return $this->tableRunService->rechercherParDossard($evenement, $dossard);
    }

    /**
     * Pré-remplit un DTO CoureurSoloData depuis une fiche existante trouvée en base.
     *
     * @param array<string, mixed> $fiche
     */
    public function hydraterDtoDepuisFiche(array $fiche): CoureurSoloData
    {
        $dto = new CoureurSoloData();
        $dto->dossard = isset($fiche['dossard']) ? (int) $fiche['dossard'] : null;
        $dto->nom = (string) ($fiche['nom'] ?? '');
        $dto->prenom = (string) ($fiche['prenom'] ?? '');
        $dto->sexe = in_array($fiche['sexe'] ?? '', ['H', 'F'], true) ? (string) $fiche['sexe'] : '';
        $dto->annee = isset($fiche['annee']) && $fiche['annee'] !== null ? (int) $fiche['annee'] : null;
        $dto->club = ($fiche['club'] ?? '') !== '' ? (string) $fiche['club'] : null;
        $dto->licence = ($fiche['licence'] ?? '') !== '' ? (string) $fiche['licence'] : null;

        return $dto;
    }

    /**
     * Insère ou met à jour un coureur solo dans la table run_* de l'événement actif.
     *
     * @param array<string, mixed> $evenement
     * @return array<string, mixed>
     */
    public function enregistrerCoureur(array $evenement, CoureurSoloData $data, string $operateur = 'admin'): array
    {
        $dossard = (int) $data->dossard;
        $nom = $this->clubNormalizer->normaliserIdentite($data->nom);
        $prenom = $this->clubNormalizer->normaliserIdentite($data->prenom);
        $nomPrenom = trim("{$nom} {$prenom}");
        $sexe = strtoupper(trim($data->sexe));
        $annee = (int) $data->annee;
        $club = $this->clubNormalizer->normaliserClub($data->club);
        $licence = $this->clubNormalizer->normaliserLicence($data->licence);

        $categories = $this->categorieCalculator->calculerAvecSexe($annee, $sexe);
        $resolution = $this->tableRunService->resoudreDistance($evenement, $dossard, $data->distanceManuelle);

        $donnees = [
            'dossard' => (string) $dossard,
            'nom_prenom' => $nomPrenom,
            'annee' => (string) $annee,
            'categorie' => $categories['categorie'],
            'sexe' => $sexe,
            'club' => $club,
            'licence' => $licence,
            'distance' => $resolution['distance'],
            'nom' => $nom,
            'prenom' => $prenom,
            'categorie_2019' => $categories['categorie_2019'],
        ];

        $persistance = $this->tableRunService->persisterLigne($evenement, $dossard, $donnees);

        $this->logger->info('Inscription coureur solo enregistrée', [
            'evenement' => $evenement['id_html'] ?? '',
            'table_run' => $persistance['table_run'],
            'action' => $persistance['action'],
            'dossard' => $dossard,
            'nom_prenom' => $nomPrenom,
            'distance' => $resolution['distance'],
            'categorie' => $categories['categorie'],
            'operateur' => $operateur,
        ]);

        return [
            'action' => $persistance['action'],
            'dossard' => $dossard,
            'nom_prenom' => $nomPrenom,
            'distance' => $resolution['distance'],
            'hors_plage' => $resolution['hors_plage'],
            'categorie' => $categories['categorie'],
            'total_participants' => $persistance['total_participants'],
        ];
    }
}
