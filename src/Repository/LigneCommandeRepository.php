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
     * @param int[]|null $boutiques limiter aux commandes de ces boutiques (null = toutes)
     * @return int[] Lignes réellement modifiées (celles déjà dans l'état demandé n'y sont pas)
     */
    public function marquerProduction(array $ids, bool $fait, ?array $boutiques = null): array
    {
        return $this->getEntityManager()->getConnection()->transactional(function ($conn) use ($ids, $fait, $boutiques) {
            $sql = 'SELECT lc.id FROM lignes_commande lc JOIN commandes c ON c.id = lc.commande_id WHERE lc.id IN (?) AND lc.produit_fait <> ?';
            $params = [$ids, (int) $fait];
            $types = [ArrayParameterType::INTEGER, ParameterType::INTEGER];
            if ($boutiques !== null) {
                $sql .= ' AND c.boutique_id IN (?)';
                $params[] = $boutiques;
                $types[] = ArrayParameterType::INTEGER;
            }
            $modifiees = array_map('intval', $conn->executeQuery($sql, $params, $types)->fetchFirstColumn());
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
