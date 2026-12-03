<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

/**
 * Socle partagé d'accès, de résolution et de persistance sur les tables dynamiques run_*.
 * Mutualisé entre les inscriptions Solo, DUO et TRIO sans modifier la structure SQL existante.
 */
final class InscriptionTableRunService
{
    /**
     * Tailles maximales par défaut des colonnes texte dans les tables run_* (mode strict MySQL 8).
     *
     * @var array<string, int>
     */
    private const LONGUEURS_DEFAUT = [
        'dossard' => 10,
        'nom_prenom' => 80,
        'categorie' => 10,
        'sexe' => 1,
        'club' => 50,
        'licence' => 20,
        'distance' => 100,
        'annee' => 4,
        'categorie_2019' => 10,
        'nom' => 40,
        'prenom' => 40,
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly ParticipantsService $participantsService,
        private readonly DossardResolverService $dossardResolver,
    ) {
    }

    /**
     * Charge le contexte complet d'un événement actif (statistiques dossards, clubs, liste rapide).
     *
     * @param array<string, mixed> $evenement
     * @return array<string, mixed>
     */
    public function getContexte(array $evenement): array
    {
        $tableRun = trim((string) ($evenement['table_run'] ?? ''));
        $tableExiste = $this->participantsService->tableExists($tableRun);
        $coursesConfig = $this->dossardResolver->getCoursesConfig($evenement);
        $coursesNoms = array_values(array_map(static fn ($c): string => $c->nomCourse, $coursesConfig));

        if (!$tableExiste) {
            return [
                'table_run_existe' => false,
                'regles_dossards_actives' => $this->dossardResolver->possedeReglesDossards($evenement),
                'courses_noms' => $coursesNoms,
                'stats_dossards' => $this->dossardResolver->calculerStatsDossards($evenement, []),
                'total_participants' => 0,
                'clubs_existants' => [],
                'participants_rapides' => [],
            ];
        }

        $lignes = $this->db->fetchAllAssociative("SELECT * FROM `{$tableRun}`");
        $participants = [];
        $clubsMap = [];
        $dossardsDistincts = [];

        foreach ($lignes as $ligne) {
            $dossardStr = trim((string) ($ligne['dossard'] ?? ''));
            $dossardNum = ctype_digit($dossardStr) ? (int) $dossardStr : (int) preg_replace('/\D+/', '', $dossardStr);
            $club = trim((string) ($ligne['club'] ?? ''));

            if ($dossardStr !== '') {
                $dossardsDistincts[$dossardStr] = true;
            }
            if ($club !== '') {
                $clubsMap[$club] = true;
            }

            $participants[] = [
                'id_dossard' => isset($ligne['id_dossard']) ? (int) $ligne['id_dossard'] : 0,
                'dossard' => $dossardStr,
                'dossard_num' => $dossardNum,
                'nom' => trim((string) ($ligne['nom'] ?? '')),
                'prenom' => trim((string) ($ligne['prenom'] ?? '')),
                'nom_prenom' => trim((string) ($ligne['nom_prenom'] ?? '')),
                'sexe' => strtoupper(trim((string) ($ligne['sexe'] ?? ''))),
                'annee' => trim((string) ($ligne['annee'] ?? '')),
                'categorie' => trim((string) ($ligne['categorie'] ?? '')),
                'club' => $club,
                'licence' => trim((string) ($ligne['licence'] ?? '')),
                'distance' => trim((string) ($ligne['distance'] ?? '')),
            ];
        }

        // Tri des plus récemment saisis en premier pour l'accès rapide jour J
        usort($participants, static fn (array $a, array $b): int => $b['id_dossard'] <=> $a['id_dossard']);

        $clubsExistants = array_keys($clubsMap);
        sort($clubsExistants, \SORT_NATURAL | \SORT_FLAG_CASE);

        return [
            'table_run_existe' => true,
            'regles_dossards_actives' => $this->dossardResolver->possedeReglesDossards($evenement),
            'courses_noms' => $coursesNoms,
            'stats_dossards' => $this->dossardResolver->calculerStatsDossards($evenement, $participants),
            'total_participants' => count($dossardsDistincts),
            'clubs_existants' => $clubsExistants,
            'participants_rapides' => $participants,
        ];
    }

    /**
     * Recherche un dossard dans la table run_* active et normalise les champs lus.
     *
     * @param array<string, mixed> $evenement
     * @return array<string, mixed>|null
     */
    public function rechercherParDossard(array $evenement, int $dossard): ?array
    {
        $tableRun = trim((string) ($evenement['table_run'] ?? ''));
        if ($dossard <= 0 || !$this->participantsService->tableExists($tableRun)) {
            return null;
        }

        $row = $this->db->fetchAssociative(
            "SELECT * FROM `{$tableRun}` WHERE dossard = :dossard LIMIT 1",
            ['dossard' => (string) $dossard]
        );

        if (!$row) {
            return null;
        }

        $nom = trim((string) ($row['nom'] ?? ''));
        $prenom = trim((string) ($row['prenom'] ?? ''));
        $nomPrenom = trim((string) ($row['nom_prenom'] ?? ''));
        if ($nom === '' && $nomPrenom !== '') {
            $parties = preg_split('/\s+/', $nomPrenom, 2) ?: [];
            $nom = $parties[0] ?? '';
            $prenom = $prenom !== '' ? $prenom : ($parties[1] ?? '');
        }

        return [
            'id_dossard' => isset($row['id_dossard']) ? (int) $row['id_dossard'] : null,
            'dossard' => (int) ($row['dossard'] ?? $dossard),
            'nom' => $nom,
            'prenom' => $prenom,
            'nom_prenom' => $nomPrenom !== '' ? $nomPrenom : trim("{$nom} {$prenom}"),
            'sexe' => strtoupper(trim((string) ($row['sexe'] ?? ''))),
            'annee' => is_numeric($row['annee'] ?? null) ? (int) $row['annee'] : null,
            'categorie' => trim((string) ($row['categorie'] ?? '')),
            'club' => trim((string) ($row['club'] ?? '')),
            'licence' => trim((string) ($row['licence'] ?? '')),
            'distance' => trim((string) ($row['distance'] ?? '')),
        ];
    }

    /**
     * Résout la course d'un dossard depuis les plages codées ou la distance de repli.
     *
     * @param array<string, mixed> $evenement
     * @return array{distance: string, hors_plage: bool}
     */
    public function resoudreDistance(array $evenement, int $dossard, ?string $distanceManuelle): array
    {
        $courseResolue = $this->dossardResolver->resoudreCoursePourDossard($evenement, $dossard);
        if ($courseResolue !== null) {
            return ['distance' => $courseResolue, 'hors_plage' => false];
        }

        if ($distanceManuelle !== null && trim($distanceManuelle) !== '') {
            return [
                'distance' => trim($distanceManuelle),
                'hors_plage' => $this->dossardResolver->possedeReglesDossards($evenement),
            ];
        }

        return [
            'distance' => DossardResolverService::COURSE_NON_CODE,
            'hors_plage' => true,
        ];
    }

    /**
     * Retourne les longueurs réelles des colonnes varchar/char d'une table run_* pour tronquer sans erreur SQL.
     *
     * @return array<string, int>
     */
    public function getLongueursColonnes(string $tableRun): array
    {
        $longueurs = self::LONGUEURS_DEFAUT;
        if ($tableRun === '' || !$this->participantsService->tableExists($tableRun)) {
            return $longueurs;
        }

        try {
            $colonnes = $this->db->fetchAllAssociative("SHOW COLUMNS FROM `{$tableRun}`");
        } catch (\Throwable) {
            return $longueurs;
        }

        foreach ($colonnes as $col) {
            $champ = (string) ($col['Field'] ?? '');
            $type = (string) ($col['Type'] ?? '');
            if ($champ !== '' && preg_match('/^(?:var)?char\((\d+)\)/i', $type, $match) === 1) {
                $longueurs[$champ] = max(1, (int) $match[1]);
            }
        }

        return $longueurs;
    }

    /**
     * Tronque une valeur chaîne à la taille réelle de sa colonne cible (UTF-8).
     *
     * @param array<string, int> $longueursColonnes
     */
    public function tronquerPourColonne(string $colonne, string $valeur, array $longueursColonnes = []): string
    {
        $limite = $longueursColonnes[$colonne] ?? self::LONGUEURS_DEFAUT[$colonne] ?? null;
        if ($limite === null || $limite <= 0) {
            return $valeur;
        }

        return trim(mb_substr($valeur, 0, $limite, 'UTF-8'));
    }

    /**
     * Insère ou met à jour une ligne participant dans la table run_* de l'événement actif.
     *
     * @param array<string, mixed> $evenement
     * @param array<string, mixed> $donnees
     * @return array{action: string, total_participants: int, table_run: string}
     */
    public function persisterLigne(array $evenement, int $dossard, array $donnees): array
    {
        $tableRun = trim((string) ($evenement['table_run'] ?? ''));
        if (!$this->participantsService->tableExists($tableRun)) {
            throw new \RuntimeException(sprintf("La table '%s' est introuvable en base.", $tableRun));
        }

        $colonnes = $this->participantsService->getColonnesTable($tableRun);
        if ($colonnes === []) {
            throw new \RuntimeException(sprintf("Impossible de lire les colonnes de '%s'.", $tableRun));
        }

        $longueurs = $this->getLongueursColonnes($tableRun);
        foreach ($donnees as $col => $val) {
            if (\is_string($val)) {
                $donnees[$col] = $this->tronquerPourColonne($col, $val, $longueurs);
            }
        }

        $action = $this->db->transactional(function () use ($tableRun, $dossard, $donnees, $colonnes): string {
            $existant = $this->db->fetchOne(
                "SELECT id_dossard FROM `{$tableRun}` WHERE dossard = :dossard LIMIT 1",
                ['dossard' => (string) $dossard]
            );

            $colonnesMap = array_flip($colonnes);
            $payload = array_intersect_key($donnees, $colonnesMap);

            if ($existant === false) {
                // Valeurs par défaut explicites pour les colonnes NOT NULL sans défaut (mode strict MySQL 8)
                foreach (['naissance' => '', 'abandon' => 0, 'rgpd' => 0] as $colDefaut => $valDefaut) {
                    if (isset($colonnesMap[$colDefaut]) && !array_key_exists($colDefaut, $payload)) {
                        $payload[$colDefaut] = $valDefaut;
                    }
                }
                $this->db->insert("`{$tableRun}`", $payload);

                return 'insert';
            }

            $this->db->update("`{$tableRun}`", $payload, ['dossard' => (string) $dossard]);

            return 'update';
        });

        $totalParticipants = (int) $this->db->fetchOne("SELECT COUNT(DISTINCT dossard) FROM `{$tableRun}`");

        return [
            'action' => $action,
            'total_participants' => $totalParticipants,
            'table_run' => $tableRun,
        ];
    }
}
