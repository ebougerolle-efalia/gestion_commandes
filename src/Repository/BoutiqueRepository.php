<?php

namespace App\Repository;

use App\Entity\Boutique;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Boutique>
 */
class BoutiqueRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Boutique::class);
    }

    /** @return Boutique[] */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['ordre' => 'ASC', 'nom' => 'ASC']);
    }

    /** @return Boutique[] */
    public function findActives(): array
    {
        return $this->findBy(['actif' => true], ['ordre' => 'ASC', 'nom' => 'ASC']);
    }

    /** @return array<int, int> nombre de commandes par boutique (id => nb) */
    public function countCommandesParBoutique(): array
    {
        $rows = $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT boutique_id, COUNT(*) nb FROM commandes WHERE boutique_id IS NOT NULL GROUP BY boutique_id'
        )->fetchAllAssociative();

        return array_column(array_map(fn ($r) => [(int) $r['boutique_id'], (int) $r['nb']], $rows), 1, 0);
    }
}
