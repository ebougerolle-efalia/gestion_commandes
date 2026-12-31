<?php

namespace App\Repository;

use App\Entity\Carte;
use App\Entity\Commande;
use App\Service\BoutiqueCourante;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Commande>
 */
class CommandeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly BoutiqueCourante $boutiqueCourante)
    {
        parent::__construct($registry, Commande::class);
    }

    /**
     * Condition SQL (alias « c ») limitant aux boutiques en cours / accessibles. Vide si pas de filtre.
     *
     * @return array{0: string, 1: list<int>}
     */
    private function conditionBoutique(): array
    {
        $ids = $this->boutiqueCourante->idsFiltre();
        if ($ids === null) {
            return ['', []];
        }
        return [' AND c.boutique_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids];
    }

    /** Commandes de la carte, dans la boutique en cours (ou les boutiques accessibles) */
    public function findByCarte(Carte $carte): array
    {
        $qb = $this->createQueryBuilder('c')
            ->leftJoin('c.client', 'cl')->addSelect('cl')   // fiche client affichée dans le détail : pas une requête par commande
            ->leftJoin('c.boutique', 'b')->addSelect('b')
            ->where('c.carte = :carte')
            ->setParameter('carte', $carte)
            ->orderBy('c.createdAt', 'DESC');

        if (($ids = $this->boutiqueCourante->idsFiltre()) !== null) {
            $qb->andWhere('IDENTITY(c.boutique) IN (:boutiques)')->setParameter('boutiques', $ids);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Tableau de bord : commandes des cartes données à retirer entre $du et $au (inclus),
     * plus celles d'avant $du qui n'ont pas été retirées (en retard). Boutique en cours appliquée.
     *
     * @param Carte[] $cartes
     * @return Commande[]
     */
    public function findPourTableauDeBord(array $cartes, \DateTimeImmutable $du, \DateTimeImmutable $au): array
    {
        if (!$cartes) {
            return [];
        }
        $qb = $this->createQueryBuilder('c')
            ->leftJoin('c.lignes', 'l')->addSelect('l')
            ->leftJoin('c.lieuRetrait', 'lr')->addSelect('lr')
            ->leftJoin('c.carte', 'ca')->addSelect('ca')
            ->leftJoin('c.boutique', 'b')->addSelect('b')
            ->where('c.carte IN (:cartes)')
            ->andWhere('(c.dateRetrait >= :du AND c.dateRetrait <= :au) OR (c.dateRetrait < :du AND c.retireeLe IS NULL)')
            ->setParameter('cartes', $cartes)
            ->setParameter('du', $du->format('Y-m-d'))
            ->setParameter('au', $au->format('Y-m-d'))
            ->orderBy('c.dateRetrait')->addOrderBy('c.numero');

        if (($ids = $this->boutiqueCourante->idsFiltre()) !== null) {
            $qb->andWhere('IDENTITY(c.boutique) IN (:boutiques)')->setParameter('boutiques', $ids);
        }

        return $qb->getQuery()->getResult();
    }

    /** Prochain numéro de commande pour une carte */
    public function getProchainNumero(Carte $carte): string
    {
        $prefix = $carte->getPrefix();

        // Plus grand numéro déjà attribué sur la carte (quel que soit le préfixe :
        // une carte renommée garde ses anciens numéros), puis +1.
        $numeros = $this->createQueryBuilder('c')
            ->select('c.numero')
            ->where('c.carte = :carte')
            ->setParameter('carte', $carte)
            ->getQuery()
            ->getSingleColumnResult();

        $next = 1;
        foreach ($numeros as $numero) {
            if (preg_match('/-(\d+)$/', (string) $numero, $m)) {
                $next = max($next, (int) $m[1] + 1);
            }
        }

        // Le numéro est unique dans toute la base : éviter une collision avec une autre carte de même préfixe
        while ($this->findOneBy(['numero' => sprintf('%s-%03d', $prefix, $next)]) !== null) {
            $next++;
        }

        return sprintf('%s-%03d', $prefix, $next);
    }

    /** Prochain numéro de devis pour l'année courante */
    public function getProchainNumeroDevis(): int
    {
        $annee = (int) date('Y');
        $pattern = sprintf('D-%d-%%', $annee);

        $conn = $this->getEntityManager()->getConnection();
        $result = $conn->executeQuery(
            'SELECT numero_devis FROM commandes WHERE numero_devis LIKE ? ORDER BY numero_devis DESC LIMIT 1',
            [$pattern]
        )->fetchOne();

        if ($result && preg_match('/-(\d+)$/', $result, $m)) {
            return (int) $m[1] + 1;
        }

        return 1;
    }

    /** Valeur de filtre pour « commandes sans date » / « sans lieu » */
    public const FILTRE_AUCUN = 'aucun';

    /**
     * Conditions SQL (sur l'alias « c » de commandes) pour les filtres date / lieu de retrait,
     * plus la boutique en cours (toujours appliquée).
     * Filtre vide = pas de filtre ; FILTRE_AUCUN = commandes sans date / sans lieu.
     *
     * @param array{date?: string, lieu?: string} $filtres
     * @return array{0: string, 1: list<mixed>} [« AND ... », paramètres]
     */
    private function conditionsFiltres(array $filtres): array
    {
        [$sql, $params] = $this->conditionBoutique();

        $date = $filtres['date'] ?? '';
        if ($date === self::FILTRE_AUCUN) {
            $sql .= ' AND c.date_retrait IS NULL';
        } elseif ($date !== '') {
            $sql .= ' AND c.date_retrait = ?';
            $params[] = $date;
        }

        $lieu = $filtres['lieu'] ?? '';
        if ($lieu === self::FILTRE_AUCUN) {
            $sql .= ' AND c.lieu_retrait_id IS NULL';
        } elseif ($lieu !== '') {
            $sql .= ' AND c.lieu_retrait_id = ?';
            $params[] = (int) $lieu;
        }

        return [$sql, $params];
    }

    /**
     * Statistiques pour une carte, éventuellement filtrées par date / lieu de retrait.
     *
     * Le décompte par produit donne, pour chaque produit :
     *  - quantite : le total (parts pour les produits à peser ; kg demandés pour ceux commandés au poids,
     *    ou kg pesés si le poids demandé n'est pas connu, 0 tant qu'ils ne sont pas pesés ;
     *    sinon quantité dans l'unité du produit)
     *  - parDate  : quantité par date de retrait ('Y-m-d', ou FILTRE_AUCUN pour les commandes sans date)
     *  - quantiteFaite / reste : quantité déjà marquée « Fait » et ce qu'il reste à produire
     *  - nbLignes / nbFaites : nombre de lignes concernées / déjà faites (un plat séparé, ex. gratin 5 + 1, fait 2 lignes)
     *  - nbCommandes / nbCommandesFaites : nombre de commandes concernées / dont toutes les lignes du produit sont faites
     *  - categorie, categorieOrdre : catégorie du produit sur la carte (null si aucune)
     *  - detail   : [[nombre de lignes (plats), quantité], ...] du plus gros au plus petit (ex. 3×6)
     *  - commandes : les lignes concernées (n°, client, quantité, date, lieu, fait)
     *
     * « parCategorie » regroupe le même décompte par catégorie, dans l'ordre des catégories de la carte.
     * « dates » liste les dates de retrait présentes (colonnes du décompte).
     *
     * Avec $menus (plats de chaque menu, voir ComposantRepository::parCode), les menus sont remplacés par leurs plats,
     * additionnés aux mêmes plats vendus à la carte : c'est ce que le labo doit produire. « ligne_id » vaut alors
     * « ligne:plat » et « menu » donne le nom du menu.
     *
     * @param array{date?: string, lieu?: string} $filtres
     * @param array<string, list<array{id: int, code: string, nom: string, unite: string, quantite: float, choix: ?string, categorie: ?string, categorie_ordre: ?int}>> $menus
     */
    public function getStats(Carte $carte, array $filtres = [], array $menus = []): array
    {
        $conn = $this->getEntityManager()->getConnection();
        [$where, $params] = $this->conditionsFiltres($filtres);

        $row = $conn->executeQuery(
            "SELECT COUNT(*) as total_commandes, COALESCE(SUM(total), 0) as chiffre_affaires, COALESCE(SUM(acompte), 0) as total_acomptes,
                    COALESCE(SUM(CASE WHEN retiree_le IS NULL THEN total - acompte ELSE 0 END), 0) as reste_a_encaisser
             FROM commandes c WHERE c.carte_id = ? $where",
            [$carte->getId(), ...$params]
        )->fetchAssociative();

        // Produits à peser : décompte en parts commandées ; commandés au poids : en kg demandés
        // (poids_commande est en grammes), ou en kg pesés si le poids demandé n'est pas connu (0 part).
        // Sinon en quantité/unité. La catégorie vient du produit de la carte (même code).
        $lignes = $conn->executeQuery(
            "SELECT lc.id as ligne_id, lc.produit_code, lc.produit_nom, lc.produit_fait, lc.plats_faits, lc.choix_plats, lc.a_peser, lc.commentaire,
                    CASE WHEN lc.a_peser = 1 AND lc.commande_au_poids = 1 AND lc.poids_commande > 0 THEN lc.poids_commande / 1000.0
                         WHEN lc.a_peser = 1 AND lc.commande_au_poids = 0 AND lc.nombre_parts > 0 THEN lc.nombre_parts
                         ELSE lc.quantite END as quantite,
                    CASE WHEN lc.a_peser = 1 AND lc.commande_au_poids = 0 AND lc.nombre_parts > 0 THEN 'parts'
                         WHEN lc.a_peser = 1 THEN 'kg'
                         ELSE lc.unite END as unite,
                    c.id as commande_id, c.numero, c.nom_client, c.date_retrait, l.nom as lieu,
                    cat.nom as categorie, cat.ordre as categorie_ordre
             FROM lignes_commande lc
             JOIN commandes c ON lc.commande_id = c.id
             LEFT JOIN lieux_retrait l ON l.id = c.lieu_retrait_id
             LEFT JOIN produits p ON p.code = lc.produit_code AND p.carte_id = c.carte_id
             LEFT JOIN categories cat ON cat.id = p.categorie_id
             WHERE c.carte_id = ? $where
             ORDER BY c.numero",
            [$carte->getId(), ...$params]
        )->fetchAllAssociative();

        $lignes = $this->detaillerMenus($lignes, $menus);

        $decompte = [];
        $dates = [];
        foreach ($lignes as $l) {
            $cle = $l['produit_code'] . '|' . $l['produit_nom'] . '|' . $l['unite'];
            $q = round((float) $l['quantite'], 3);
            $jour = $l['date_retrait'] ? substr($l['date_retrait'], 0, 10) : self::FILTRE_AUCUN;
            $dates[$jour] = true;
            $fait = (bool) $l['produit_fait'];
            $decompte[$cle] ??= [
                'produit_nom' => $l['produit_nom'], 'unite' => $l['unite'], 'aChoisir' => $l['a_choisir'],
                'categorie' => $l['categorie'], 'categorieOrdre' => $l['categorie'] !== null ? (int) $l['categorie_ordre'] : PHP_INT_MAX,
                'quantite' => 0.0, 'quantiteFaite' => 0.0, 'nbLignes' => 0, 'nbFaites' => 0,
                'parDate' => [], 'parQuantite' => [], 'commandes' => [], 'parCommande' => [],
            ];
            $d = &$decompte[$cle];
            $d['quantite'] += $q;
            $d['parDate'][$jour] = ($d['parDate'][$jour] ?? 0) + $q;
            $d['nbLignes']++;
            if ($fait) {
                $d['quantiteFaite'] += $q;
                $d['nbFaites']++;
            }
            $d['parCommande'][$l['commande_id']] = ($d['parCommande'][$l['commande_id']] ?? true) && $fait;
            $d['parQuantite'][(string) $q] = ($d['parQuantite'][(string) $q] ?? 0) + 1;
            $d['commandes'][] = $l;
            unset($d);
        }
        foreach ($decompte as &$d) {
            // Arrondis : 0,6 + 0,3 + 0,3 = 1,2 et non 1,2000000000000002
            $d['quantite'] = round($d['quantite'], 3);
            $d['quantiteFaite'] = round($d['quantiteFaite'], 3);
            $d['reste'] = round($d['quantite'] - $d['quantiteFaite'], 3);
            $d['parDate'] = array_map(fn ($v) => round($v, 3), $d['parDate']);
            krsort($d['parQuantite'], SORT_NUMERIC);
            $d['detail'] = array_map(fn ($q, $nb) => [$nb, (float) $q], array_keys($d['parQuantite']), $d['parQuantite']);
            unset($d['parQuantite']);
            $d['nbCommandes'] = count($d['parCommande']);
            $d['nbCommandesFaites'] = count(array_filter($d['parCommande']));
            unset($d['parCommande']);
            // Commandes de la plus grosse quantité à la plus petite
            usort($d['commandes'], fn ($a, $b) => [(float) $b['quantite'], $a['numero']] <=> [(float) $a['quantite'], $b['numero']]);
        }
        unset($d);
        usort($decompte, fn ($a, $b) => [$a['aChoisir'], $b['quantite']] <=> [$b['aChoisir'], $a['quantite']]);

        // Même décompte par catégorie (ordre de la carte, « Sans catégorie » à la fin)
        $parCategorie = [];
        foreach ($decompte as $d) {
            $parCategorie[$d['categorie'] ?? ''] ??= ['nom' => $d['categorie'] ?? 'Sans catégorie', 'ordre' => $d['categorieOrdre'], 'produits' => []];
            $parCategorie[$d['categorie'] ?? '']['produits'][] = $d;
        }
        uasort($parCategorie, fn ($a, $b) => [$a['ordre'], $a['nom']] <=> [$b['ordre'], $b['nom']]);

        // Colonnes de dates : dans l'ordre, « sans date » à la fin
        $dates = array_keys($dates);
        usort($dates, fn ($a, $b) => [$a === self::FILTRE_AUCUN, $a] <=> [$b === self::FILTRE_AUCUN, $b]);

        $nbLignes = array_sum(array_column($decompte, 'nbLignes'));
        $nbFaites = array_sum(array_column($decompte, 'nbFaites'));

        return [
            'totalCommandes' => (int) $row['total_commandes'],
            'chiffreAffaires' => (float) $row['chiffre_affaires'],
            'totalAcomptes' => (float) $row['total_acomptes'],
            'resteAEncaisser' => (float) $row['reste_a_encaisser'],   // commande retirée = soldée
            'decompte' => $decompte,
            'parCategorie' => array_values($parCategorie),
            'dates' => $dates,
            'nbLignes' => $nbLignes,
            'nbFaites' => $nbFaites,
        ];
    }

    /** Remplace chaque ligne de menu par une ligne par plat */
    private function detaillerMenus(array $lignes, array $menus): array
    {
        $detail = [];
        foreach ($lignes as $l) {
            $plats = $l['a_peser'] ? [] : ComposantRepository::detailler($menus[$l['produit_code']] ?? [], (float) $l['quantite'], json_decode($l['choix_plats'] ?? '[]', true) ?: []);
            $faits = json_decode($l['plats_faits'] ?? '[]', true) ?: [];
            foreach ($plats as $p) {
                $detail[] = [
                    'ligne_id' => $l['ligne_id'] . ':' . $p['id'],
                    'menu' => $l['produit_nom'],
                    'produit_code' => $p['code'],
                    'produit_nom' => $p['nom'],
                    'unite' => $p['unite'],
                    'quantite' => $p['quantite'],
                    'a_choisir' => $p['a_choisir'],
                    'produit_fait' => $l['produit_fait'] || in_array($p['id'], $faits, true),
                    'categorie' => $p['categorie'],
                    'categorie_ordre' => $p['categorie_ordre'],
                ] + $l;
            }
            if (!$plats) {
                $detail[] = $l + ['menu' => null, 'a_choisir' => false];
            }
        }
        return $detail;
    }

    /**
     * Chiffre d'affaires par lieu de retrait (mêmes filtres que getStats).
     *
     * @param array{date?: string, lieu?: string} $filtres
     * @return list<array{lieu: ?string, nb_commandes: int, total: float}>
     */
    public function getCaParLieu(Carte $carte, array $filtres = []): array
    {
        [$where, $params] = $this->conditionsFiltres($filtres);

        return $this->getEntityManager()->getConnection()->executeQuery(
            "SELECT l.nom as lieu, COUNT(*) as nb_commandes, COALESCE(SUM(c.total), 0) as total
             FROM commandes c LEFT JOIN lieux_retrait l ON l.id = c.lieu_retrait_id
             WHERE c.carte_id = ? $where
             GROUP BY c.lieu_retrait_id ORDER BY total DESC",
            [$carte->getId(), ...$params]
        )->fetchAllAssociative();
    }

    /**
     * Chiffre d'affaires par catégorie de produit (mêmes filtres que getStats).
     * Produits à peser : montant pesé seulement (rien tant que le poids n'est pas saisi), d'où « nbAPeser ».
     *
     * @param array{date?: string, lieu?: string} $filtres
     * @return list<array{categorie: ?string, total: float, nb_a_peser: int}>
     */
    public function getCaParCategorie(Carte $carte, array $filtres = []): array
    {
        [$where, $params] = $this->conditionsFiltres($filtres);

        return $this->getEntityManager()->getConnection()->executeQuery(
            "SELECT cat.nom as categorie,
                    ROUND(SUM(CASE WHEN lc.a_peser = 1 THEN lc.montant_pese ELSE ROUND(lc.quantite * lc.prix_unitaire, 2) END), 2) as total,
                    SUM(CASE WHEN lc.a_peser = 1 AND lc.montant_pese <= 0 THEN 1 ELSE 0 END) as nb_a_peser
             FROM lignes_commande lc
             JOIN commandes c ON lc.commande_id = c.id
             LEFT JOIN produits p ON p.code = lc.produit_code AND p.carte_id = c.carte_id
             LEFT JOIN categories cat ON cat.id = p.categorie_id
             WHERE c.carte_id = ? $where
             GROUP BY cat.id ORDER BY total DESC",
            [$carte->getId(), ...$params]
        )->fetchAllAssociative();
    }

    /**
     * Stats par date de retrait (mêmes filtres que getStats)
     *
     * @param array{date?: string, lieu?: string} $filtres
     */
    public function getStatsParDate(Carte $carte, array $filtres = []): array
    {
        $conn = $this->getEntityManager()->getConnection();
        [$where, $params] = $this->conditionsFiltres($filtres);

        return $conn->executeQuery(
            "SELECT c.date_retrait, COUNT(*) as nb_commandes, SUM(c.total) as total
             FROM commandes c
             WHERE c.carte_id = ? AND c.date_retrait IS NOT NULL $where
             GROUP BY c.date_retrait
             ORDER BY c.date_retrait",
            [$carte->getId(), ...$params]
        )->fetchAllAssociative();
    }

    /**
     * Valeurs proposées dans les filtres des statistiques, avec le nombre de commandes.
     *
     * @return array{dates: array<string, int>, sansDate: int, lieux: array<int, array{nom: string, nb: int}>, sansLieu: int}
     */
    public function getOptionsFiltres(Carte $carte): array
    {
        $conn = $this->getEntityManager()->getConnection();

        [$where, $params] = $this->conditionBoutique();

        $dates = [];
        $sansDate = 0;
        foreach ($conn->executeQuery("SELECT c.date_retrait, COUNT(*) nb FROM commandes c WHERE c.carte_id = ? $where GROUP BY c.date_retrait ORDER BY c.date_retrait", [$carte->getId(), ...$params])->fetchAllAssociative() as $r) {
            if ($r['date_retrait'] === null) {
                $sansDate = (int) $r['nb'];
            } else {
                $dates[substr($r['date_retrait'], 0, 10)] = (int) $r['nb'];
            }
        }

        $lieux = [];
        $sansLieu = 0;
        foreach ($conn->executeQuery(
            'SELECT c.lieu_retrait_id id, l.nom, COUNT(*) nb FROM commandes c LEFT JOIN lieux_retrait l ON l.id = c.lieu_retrait_id
             WHERE c.carte_id = ? ' . $where . ' GROUP BY c.lieu_retrait_id ORDER BY l.ordre, l.nom', [$carte->getId(), ...$params]
        )->fetchAllAssociative() as $r) {
            if ($r['id'] === null) {
                $sansLieu = (int) $r['nb'];
            } else {
                $lieux[(int) $r['id']] = ['nom' => $r['nom'], 'nb' => (int) $r['nb']];
            }
        }

        return compact('dates', 'sansDate', 'lieux', 'sansLieu');
    }

    /**
     * Chiffre d'affaires par boutique (mêmes filtres que getStats).
     *
     * @param array{date?: string, lieu?: string} $filtres
     * @return list<array{boutique: ?string, nb_commandes: int, total: float}>
     */
    public function getCaParBoutique(Carte $carte, array $filtres = []): array
    {
        [$where, $params] = $this->conditionsFiltres($filtres);

        return $this->getEntityManager()->getConnection()->executeQuery(
            "SELECT b.nom as boutique, COUNT(*) as nb_commandes, COALESCE(SUM(c.total), 0) as total
             FROM commandes c LEFT JOIN boutiques b ON b.id = c.boutique_id
             WHERE c.carte_id = ? $where
             GROUP BY c.boutique_id ORDER BY b.ordre, b.nom",
            [$carte->getId(), ...$params]
        )->fetchAllAssociative();
    }
}
