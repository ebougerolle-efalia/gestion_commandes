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
    /** @var array<int, array<string, list<array{id: int, code: string, nom: string, unite: string, quantite: float, choix: ?string, categorie: ?string, categorie_ordre: ?int}>>> */
    private array $parCarte = [];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Composant::class);
    }

    /**
     * Plats de chaque menu d'une carte, par code du menu (les lignes de commande gardent ce code).
     *
     * @return array<string, list<array{id: int, code: string, nom: string, unite: string, quantite: float, choix: ?string, categorie: ?string, categorie_ordre: ?int}>>
     */
    public function parCode(int $carteId): array
    {
        if (isset($this->parCarte[$carteId])) {
            return $this->parCarte[$carteId];
        }
        $menus = [];
        foreach ($this->getEntityManager()->getConnection()->executeQuery(
            "SELECT m.code as menu_code, p.id, p.code, p.nom, CASE WHEN p.a_peser = 1 THEN 'parts' ELSE p.unite END as unite,
                    co.quantite, co.choix, cat.nom as categorie, cat.ordre as categorie_ordre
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

    /**
     * Plats à produire pour une quantité de menus : plats toujours compris, plats choisis par le client,
     * et une ligne « à choisir » (identifiant négatif) tant qu'un choix n'est pas réparti.
     *
     * @param list<array<string, mixed>> $plats composition du menu (voir parCode)
     * @param array<int, float> $choix nombre de menus par plat choisi
     * @return list<array{id: int, code: string, nom: string, unite: string, quantite: float, par_menu: ?float, a_choisir: bool, categorie: ?string, categorie_ordre: ?int}>
     */
    public static function detailler(array $plats, float $quantite, array $choix): array
    {
        $detail = [];
        $restes = [];
        foreach ($plats as $p) {
            if ($p['choix'] === null) {
                $detail[] = ['quantite' => round($quantite * $p['quantite'], 3), 'par_menu' => $p['quantite'], 'a_choisir' => false] + $p;
                continue;
            }
            $restes[$p['choix']] ??= ['plat' => $p, 'nb' => $quantite];
            $nb = min((float) ($choix[$p['id']] ?? 0), $restes[$p['choix']]['nb']);
            if ($nb > 0) {
                $restes[$p['choix']]['nb'] -= $nb;
                $detail[] = ['quantite' => round($nb * $p['quantite'], 3), 'par_menu' => null, 'a_choisir' => false] + $p;
            }
        }
        foreach ($restes as $nom => ['plat' => $p, 'nb' => $nb]) {
            if ($nb > 0.0005) {
                $detail[] = [
                    'id' => -$p['id'], 'code' => 'a-choisir', 'nom' => $nom . ' – à choisir',
                    'quantite' => round($nb * $p['quantite'], 3), 'par_menu' => null, 'a_choisir' => true,
                ] + $p;
            }
        }

        return $detail;
    }

    /**
     * Plats à produire pour une ligne de commande, [] si ce n'est pas un menu (voir detailler).
     *
     * @return list<array{id: int, code: string, nom: string, unite: string, quantite: float, par_menu: ?float, a_choisir: bool, categorie: ?string, categorie_ordre: ?int}>
     */
    public function pourLigne(LigneCommande $ligne): array
    {
        $carteId = $ligne->getCommande()?->getCarte()?->getId();
        $plats = $carteId && !$ligne->isAPeser() ? $this->parCode($carteId)[$ligne->getProduitCode()] ?? [] : [];

        return self::detailler($plats, $ligne->getQuantite(), $ligne->getChoixPlats());
    }

    /**
     * Choix à faire à la saisie, par code de menu.
     *
     * @return array<string, list<array{nom: string, plats: list<array{id: int, nom: string}>}>>
     */
    public function choixParCode(int $carteId): array
    {
        $choix = [];
        foreach ($this->parCode($carteId) as $code => $plats) {
            foreach ($plats as $p) {
                if ($p['choix'] !== null) {
                    $choix[$code][$p['choix']] ??= ['nom' => $p['choix'], 'plats' => []];
                    $choix[$code][$p['choix']]['plats'][] = ['id' => $p['id'], 'nom' => $p['nom']];
                }
            }
        }

        return array_map('array_values', $choix);
    }

    /** À appeler après un changement de composition */
    public function oublier(): void
    {
        $this->parCarte = [];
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
