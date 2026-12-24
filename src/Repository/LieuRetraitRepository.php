<?php

namespace App\Repository;

use App\Entity\LieuRetrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<LieuRetrait>
 */
class LieuRetraitRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LieuRetrait::class);
    }

    /** @return LieuRetrait[] Tous les lieux, dans l'ordre d'affichage */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['ordre' => 'ASC', 'nom' => 'ASC']);
    }

    /** @return LieuRetrait[] Lieux proposés à la saisie */
    public function findActifs(): array
    {
        return $this->findBy(['actif' => true], ['ordre' => 'ASC', 'nom' => 'ASC']);
    }

    /** @return array<int, int> Nombre de commandes par lieu (id du lieu => nombre) */
    public function countCommandesParLieu(): array
    {
        $rows = $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT lieu_retrait_id, COUNT(*) AS nb FROM commandes WHERE lieu_retrait_id IS NOT NULL GROUP BY lieu_retrait_id'
        )->fetchAllAssociative();

        return array_column(array_map(fn ($r) => [(int) $r['lieu_retrait_id'], (int) $r['nb']], $rows), 1, 0);
    }
}
