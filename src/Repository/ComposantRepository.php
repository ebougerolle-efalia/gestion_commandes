<?php

namespace App\Repository;

use App\Entity\Composant;
use App\Entity\LigneCommande;
use App\Entity\Produit;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Composition des menus. Disponible dans Twig sous le nom « composition_menus ».
 *
 * @extends ServiceEntityRepository<Composant>
 */
class ComposantRepository extends ServiceEntityRepository
{
    /** @var array<int, array<string, list<array{id: int, code: string, nom: string, unite: string, quantite: float, categorie: ?string, categorie_ordre: ?int}>>> */
    private array $parCarte = [];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Composant::class);
    }

    /**
     * Plats de chaque menu d'une carte, par code du menu (les lignes de commande gardent ce code).
     *
     * @return array<string, list<array{id: int, code: string, nom: string, unite: string, quantite: float, categorie: ?string, categorie_ordre: ?int}>>
     */
    public function parCode(int $carteId): array
    {
        if (isset($this->parCarte[$carteId])) {
            return $this->parCarte[$carteId];
        }
        $menus = [];
        foreach ($this->getEntityManager()->getConnection()->executeQuery(
            "SELECT m.code as menu_code, p.id, p.code, p.nom, CASE WHEN p.a_peser = 1 THEN 'parts' ELSE p.unite END as unite,
                    co.quantite, cat.nom as categorie, cat.ordre as categorie_ordre
             FROM composants co
             JOIN produits m ON m.id = co.menu_id
             JOIN produits p ON p.id = co.produit_id
             LEFT JOIN categories cat ON cat.id = p.categorie_id
             WHERE m.carte_id = ? ORDER BY co.ordre, co.id",
            [$carteId]
        )->fetchAllAssociative() as $r) {
            $code = $r['menu_code'];
            unset($r['menu_code']);
            $menus[$code][] = ['id' => (int) $r['id'], 'quantite' => (float) $r['quantite']] + $r;
        }

        return $this->parCarte[$carteId] = $menus;
    }

    /** @return list<array{id: int, code: string, nom: string, unite: string, quantite: float, categorie: ?string, categorie_ordre: ?int}> Plats du menu, [] si ce n'est pas un menu */
    public function pourLigne(LigneCommande $ligne): array
    {
        $carteId = $ligne->getCommande()?->getCarte()?->getId();

        return $carteId && !$ligne->isAPeser() ? $this->parCode($carteId)[$ligne->getProduitCode()] ?? [] : [];
    }

    /** Nombre de menus qui comprennent ce produit */
    public function nbMenusAvec(Produit $produit): int
    {
        return $this->count(['produit' => $produit]);
    }

    /** Retire le produit des menus qui le comprennent (avant sa suppression) */
    public function retirerDesMenus(Produit $produit): int
    {
        return $this->createQueryBuilder('c')->delete()->where('c.produit = :p')->setParameter('p', $produit)->getQuery()->execute();
    }
}
