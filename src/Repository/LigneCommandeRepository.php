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
    public function __construct(ManagerRegistry $registry, private readonly ComposantRepository $composants)
    {
        parent::__construct($registry, LigneCommande::class);
    }

    /**
     * Marque des lignes « Fait » ou « À faire ». Un plat de menu se désigne par « ligne:plat » :
     * la ligne du menu passe à « Fait » quand tous ses plats le sont.
     *
     * @param string[] $ids « 12 » (ligne entière) ou « 12:34 » (plat 34 du menu de la ligne 12)
     * @param int[]|null $boutiques limiter aux commandes de ces boutiques (null = toutes)
     * @return string[] Lignes (ou plats) réellement modifiées (celles déjà dans l'état demandé n'y sont pas)
     */
    public function marquerProduction(array $ids, bool $fait, ?array $boutiques = null): array
    {
        // Plats demandés par ligne ; [] = la ligne entière
        $demandes = [];
        foreach ($ids as $id) {
            if (!preg_match('/^(\d+)(?::(\d+))?$/', $id, $m)) {
                continue;
            }
            $demandes[(int) $m[1]] ??= [];
            if (isset($m[2])) {
                $demandes[(int) $m[1]][] = (int) $m[2];
            }
        }

        return $this->getEntityManager()->getConnection()->transactional(function ($conn) use ($demandes, $fait, $boutiques) {
            $sql = 'SELECT lc.id, lc.produit_code, lc.produit_fait, lc.plats_faits, c.carte_id
                    FROM lignes_commande lc JOIN commandes c ON c.id = lc.commande_id WHERE lc.id IN (?)';
            $params = [array_keys($demandes)];
            $types = [ArrayParameterType::INTEGER];
            if ($boutiques !== null) {
                $sql .= ' AND c.boutique_id IN (?)';
                $params[] = $boutiques;
                $types[] = ArrayParameterType::INTEGER;
            }
            $modifiees = [];
            foreach ($conn->executeQuery($sql, $params, $types)->fetchAllAssociative() as $l) {
                $id = (int) $l['id'];
                if (!$demandes[$id]) {
                    if ((bool) $l['produit_fait'] !== $fait) {
                        $this->enregistrerEtat($id, $fait, []);
                        $modifiees[] = (string) $id;
                    }
                    continue;
                }
                $plats = array_column($this->composants->parCode((int) $l['carte_id'])[$l['produit_code']] ?? [], 'id');
                $faits = $l['produit_fait'] ? $plats : array_values(array_intersect($plats, json_decode($l['plats_faits'] ?? '[]', true) ?: []));
                $demandesPlats = array_intersect(array_unique($demandes[$id]), $plats);
                $changes = $fait ? array_diff($demandesPlats, $faits) : array_intersect($demandesPlats, $faits);
                if ($changes) {
                    $faits = $fait ? [...$faits, ...$changes] : array_diff($faits, $changes);
                    $this->enregistrerEtat($id, !array_diff($plats, $faits), $faits);
                    foreach ($changes as $plat) {
                        $modifiees[] = $id . ':' . $plat;
                    }
                }
            }

            return $modifiees;
        });
    }

    /** @param int[] $platsFaits plats déjà faits d'un menu commencé */
    private function enregistrerEtat(int $ligneId, bool $fait, array $platsFaits): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE lignes_commande SET produit_fait = ?, plats_faits = ? WHERE id = ?',
            [(int) $fait, $fait || !$platsFaits ? null : json_encode(array_values($platsFaits)), $ligneId]
        );
    }

    /**
     * Après un changement de composition : les menus commencés dont tous les plats restants sont faits passent à « Fait ».
     *
     * @param int[] $plats plats du menu (vide = ce n'est plus un menu)
     */
    public function resynchroniserMenu(string $menuCode, int $carteId, array $plats): void
    {
        foreach ($this->getEntityManager()->getConnection()->executeQuery(
            'SELECT id, plats_faits FROM lignes_commande WHERE produit_code = ? AND plats_faits IS NOT NULL
             AND commande_id IN (SELECT id FROM commandes WHERE carte_id = ?)',
            [$menuCode, $carteId]
        )->fetchAllAssociative() as $l) {
            $faits = array_intersect($plats, json_decode($l['plats_faits'], true) ?: []);
            $this->enregistrerEtat((int) $l['id'], $plats && !array_diff($plats, $faits), $faits);
        }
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
