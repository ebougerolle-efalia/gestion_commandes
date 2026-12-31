<?php

namespace App\Service;

use App\Entity\Commande;
use App\Entity\LigneCommande;
use App\Repository\ComposantRepository;
use Symfony\Component\HttpFoundation\Request;

/**
 * Sélection des étiquettes à imprimer (une étiquette par ligne de commande, ou par plat pour un menu),
 * filtrées au choix par produit, date de retrait et lieu de retrait.
 * Chaque filtre est facultatif : vide = tous.
 * Ordre d'impression au choix : par retrait ou par produit.
 */
class EtiquettesService
{
    /** Valeur de filtre pour « commandes sans date » / « sans lieu » */
    public const AUCUN = 'aucun';

    /** Tris proposés (le premier est celui par défaut) */
    public const TRIS = [
        'retrait' => 'Retrait : date, lieu puis n° de commande',
        'produit' => 'Produit, puis date, lieu et n° de commande',
    ];

    private ?\Collator $collator = null;

    public function __construct(private readonly ComposantRepository $composants)
    {
    }

    /**
     * Étiquettes d'une ligne de commande : une seule, ou une par plat pour un menu.
     *
     * @return list<array{ligne: LigneCommande, code: string, nom: string, menu: ?string, quantite: float, unite: string}>
     */
    private function etiquettes(LigneCommande $ligne): array
    {
        $plats = $this->composants->pourLigne($ligne);
        if (!$plats) {
            return [['ligne' => $ligne, 'code' => $ligne->getProduitCode(), 'nom' => $ligne->getProduitNom(), 'menu' => null, 'quantite' => $ligne->getQuantite(), 'unite' => $ligne->getUnite()]];
        }

        return array_map(fn (array $p) => [
            'ligne' => $ligne, 'code' => $p['code'], 'nom' => $p['nom'], 'menu' => $ligne->getProduitNom(),
            'quantite' => $p['quantite'], 'unite' => $p['unite'],
        ], array_values(array_filter($plats, fn (array $p) => !$p['a_choisir'])));   // pas d'étiquette tant que le choix n'est pas fait
    }

    /** @return array{produit: string, date: string, lieu: string, tri: string} */
    public function criteres(Request $request): array
    {
        $tri = (string) $request->query->get('tri', '');

        return [
            'produit' => (string) $request->query->get('produit', ''),
            'date' => (string) $request->query->get('date', ''),
            'lieu' => (string) $request->query->get('lieu', ''),
            'tri' => isset(self::TRIS[$tri]) ? $tri : array_key_first(self::TRIS),
        ];
    }

    /**
     * @param Commande[] $commandes
     * @param array{produit: string, date: string, lieu: string, tri?: string} $criteres
     * @return list<array{ligne: LigneCommande, code: string, nom: string, menu: ?string, quantite: float, unite: string}> Étiquettes à imprimer, triées selon $criteres['tri']
     */
    public function filtrer(array $commandes, array $criteres): array
    {
        $etiquettes = [];
        foreach ($commandes as $cmd) {
            if (!$this->dateCorrespond($cmd, $criteres['date']) || !$this->lieuCorrespond($cmd, $criteres['lieu'])) {
                continue;
            }
            foreach ($cmd->getLignes() as $ligne) {
                foreach ($this->etiquettes($ligne) as $etiquette) {
                    if ($criteres['produit'] === '' || $etiquette['code'] === $criteres['produit']) {
                        $etiquettes[] = $etiquette;
                    }
                }
            }
        }

        return $this->trier($etiquettes, $criteres['tri'] ?? array_key_first(self::TRIS));
    }

    /**
     * Tri des étiquettes. Les commandes sans date ou sans lieu passent en dernier ;
     * dans une même commande, les produits gardent l'ordre de saisie.
     *
     * @param list<array{ligne: LigneCommande, code: string, nom: string}> $etiquettes
     */
    private function trier(array $etiquettes, string $tri): array
    {
        $cles = [];
        foreach ($etiquettes as $i => $etiquette) {
            $cmd = $etiquette['ligne']->getCommande();
            $lieu = $cmd->getLieuRetrait();
            $retrait = [
                $cmd->getDateRetrait()?->format('Y-m-d') ?? '9999',
                $lieu ? sprintf('%06d', $lieu->getOrdre()) . $lieu->getNom() : '~',
                $cmd->getNumero(),
            ];
            $cles[$i] = $tri === 'produit'
                ? [$etiquette['nom'], $etiquette['code'], ...$retrait]
                : $retrait;
        }

        uksort($etiquettes, function (int $a, int $b) use ($cles): int {
            foreach ($cles[$a] as $k => $va) {
                $c = $this->comparer($va, $cles[$b][$k]);
                if ($c !== 0) {
                    return $c;
                }
            }
            return $a <=> $b; // ordre de saisie
        });

        return array_values($etiquettes);
    }

    /** Comparaison à la française (accents, majuscules, nombres dans les n°) */
    private function comparer(string $a, string $b): int
    {
        if (!class_exists(\Collator::class)) {
            return strnatcasecmp($a, $b);
        }
        if ($this->collator === null) {
            $this->collator = new \Collator('fr_FR');
            $this->collator->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
        }
        return (int) $this->collator->compare($a, $b);
    }

    /**
     * Valeurs proposées dans les listes déroulantes, d'après les commandes de la carte.
     *
     * @param Commande[] $commandes
     * @return array{
     *     produits: array<string, array{nom: string, nb: int}>,
     *     dates: array<string, int>,
     *     sansDate: int,
     *     lieux: array<int, array{nom: string, ordre: int, nb: int}>,
     *     sansLieu: int
     * }
     */
    public function options(array $commandes): array
    {
        $produits = $dates = $lieux = [];
        $sansDate = $sansLieu = 0;

        foreach ($commandes as $cmd) {
            $etiquettes = array_merge(...array_map($this->etiquettes(...), $cmd->getLignes()->getValues()));
            $nb = count($etiquettes);

            if ($cmd->getDateRetrait()) {
                $d = $cmd->getDateRetrait()->format('Y-m-d');
                $dates[$d] = ($dates[$d] ?? 0) + $nb;
            } else {
                $sansDate += $nb;
            }

            if ($lieu = $cmd->getLieuRetrait()) {
                $lieux[$lieu->getId()] ??= ['nom' => $lieu->getNom(), 'ordre' => $lieu->getOrdre(), 'nb' => 0];
                $lieux[$lieu->getId()]['nb'] += $nb;
            } else {
                $sansLieu += $nb;
            }

            foreach ($etiquettes as $etiquette) {
                $code = $etiquette['code'];
                $produits[$code] ??= ['nom' => $etiquette['nom'], 'nb' => 0];
                $produits[$code]['nb']++;
            }
        }

        uasort($produits, fn ($a, $b) => $this->comparer($a['nom'], $b['nom']));
        ksort($dates);
        uasort($lieux, fn ($a, $b) => [$a['ordre'], $a['nom']] <=> [$b['ordre'], $b['nom']]);

        return compact('produits', 'dates', 'sansDate', 'lieux', 'sansLieu');
    }

    private function dateCorrespond(Commande $cmd, string $filtre): bool
    {
        if ($filtre === '') {
            return true;
        }
        $date = $cmd->getDateRetrait();
        if ($filtre === self::AUCUN) {
            return $date === null;
        }
        return $date !== null && $date->format('Y-m-d') === $filtre;
    }

    private function lieuCorrespond(Commande $cmd, string $filtre): bool
    {
        if ($filtre === '') {
            return true;
        }
        $lieu = $cmd->getLieuRetrait();
        if ($filtre === self::AUCUN) {
            return $lieu === null;
        }
        return $lieu !== null && (string) $lieu->getId() === $filtre;
    }
}
