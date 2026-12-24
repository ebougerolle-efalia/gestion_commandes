<?php

namespace App\Repository;

use App\Entity\LigneCommande;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<LigneCommande>
 */
class LigneCommandeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LigneCommande::class);
    }

    /**
     * Marque des lignes « Fait » ou « À faire ».
     *
     * @param int[] $ids
     * @return int[] Lignes réellement modifiées (celles déjà dans l'état demandé n'y sont pas)
     */
    public function marquerProduction(array $ids, bool $fait): array
    {
        return $this->getEntityManager()->getConnection()->transactional(function ($conn) use ($ids, $fait) {
            $modifiees = array_map('intval', $conn->executeQuery(
                'SELECT id FROM lignes_commande WHERE id IN (?) AND produit_fait <> ?',
                [$ids, (int) $fait],
                [ArrayParameterType::INTEGER, ParameterType::INTEGER]
            )->fetchFirstColumn());
            $conn->executeStatement(
                'UPDATE lignes_commande SET produit_fait = ? WHERE id IN (?)',
                [(int) $fait, $modifiees],
                [ParameterType::INTEGER, ArrayParameterType::INTEGER]
            );

            return $modifiees;
        });
    }

    /**
     * Reporte le nouveau nom d'un produit sur les lignes des commandes de sa carte
     * (les lignes gardent une copie du nom saisi). Les autres cartes ne sont pas touchées.
     *
     * @return int Nombre de lignes mises à jour
     */
    public function renommerProduit(string $produitCode, int $carteId, string $nouveauNom): int
    {
        return $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE lignes_commande SET produit_nom = ?
             WHERE produit_code = ? AND produit_nom <> ?
               AND commande_id IN (SELECT id FROM commandes WHERE carte_id = ?)',
            [$nouveauNom, $produitCode, $nouveauNom, $carteId]
        );
    }
}
