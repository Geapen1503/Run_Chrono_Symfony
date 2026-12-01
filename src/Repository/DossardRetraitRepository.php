<?php

namespace App\Repository;

use App\Entity\DossardRetrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Accès aux fiches de retrait et QR codes (table rc_dossard_retrait).
 *
 * @extends ServiceEntityRepository<DossardRetrait>
 */
class DossardRetraitRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DossardRetrait::class);
    }

    public function findOneByEventAndDossard(string $idHtml, string $dossard): ?DossardRetrait
    {
        return $this->findOneBy([
            'idHtml' => trim($idHtml),
            'dossard' => trim($dossard),
        ]);
    }

    public function findOneByQrToken(string $qrToken): ?DossardRetrait
    {
        $clean = trim($qrToken);
        if ($clean === '') {
            return null;
        }

        return $this->findOneBy(['qrToken' => $clean]);
    }

    /**
     * Retourne toutes les fiches d'un événement indexées par numéro de dossard.
     *
     * @return array<string, DossardRetrait>
     */
    public function findIndexedByDossardForEvent(string $idHtml): array
    {
        $items = $this->findBy(['idHtml' => trim($idHtml)]);
        $indexed = [];
        foreach ($items as $item) {
            $indexed[$item->getDossard()] = $item;
        }

        return $indexed;
    }

    /**
     * Calcule les compteurs agrégés directement en SQL pour un événement donné.
     *
     * @return array{total_suivis: int, retires: int, mails_envoyes: int, repas_reserves: int, repas_distribues: int}
     */
    public function getCompteursForEvent(string $idHtml): array
    {
        $row = $this->createQueryBuilder('r')
            ->select(
                'COUNT(r.id) AS total_suivis',
                'SUM(CASE WHEN r.retireLe IS NOT NULL THEN 1 ELSE 0 END) AS retires',
                'SUM(CASE WHEN r.mailEnvoyeLe IS NOT NULL THEN 1 ELSE 0 END) AS mails_envoyes',
                'COALESCE(SUM(r.repasNb), 0) AS repas_reserves',
                'COALESCE(SUM(CASE WHEN r.retireLe IS NOT NULL THEN r.repasNb ELSE 0 END), 0) AS repas_distribues'
            )
            ->andWhere('r.idHtml = :idHtml')
            ->setParameter('idHtml', trim($idHtml))
            ->getQuery()
            ->getSingleResult();

        return [
            'total_suivis' => (int) ($row['total_suivis'] ?? 0),
            'retires' => (int) ($row['retires'] ?? 0),
            'mails_envoyes' => (int) ($row['mails_envoyes'] ?? 0),
            'repas_reserves' => (int) ($row['repas_reserves'] ?? 0),
            'repas_distribues' => (int) ($row['repas_distribues'] ?? 0),
        ];
    }
}
