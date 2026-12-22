<?php

namespace App\Service;

use App\Entity\Commande;
use App\Entity\LigneCommande;
use Symfony\Component\HttpFoundation\Request;

/**
 * Sélection des étiquettes à imprimer (une étiquette par ligne de commande),
 * filtrées au choix par produit, date de retrait et lieu de retrait.
 * Chaque filtre est facultatif : vide = tous.
 */
class EtiquettesService
{
    /** Valeur de filtre pour « commandes sans date » / « sans lieu » */
    public const AUCUN = 'aucun';

    /** @return array{produit: string, date: string, lieu: string} */
    public function criteres(Request $request): array
    {
        return [
            'produit' => (string) $request->query->get('produit', ''),
            'date' => (string) $request->query->get('date', ''),
            'lieu' => (string) $request->query->get('lieu', ''),
        ];
    }

    /**
     * @param Commande[] $commandes
     * @param array{produit: string, date: string, lieu: string} $criteres
     * @return LigneCommande[] Lignes à imprimer, dans l'ordre des commandes
     */
    public function filtrer(array $commandes, array $criteres): array
    {
        $lignes = [];
        foreach ($commandes as $cmd) {
            if (!$this->dateCorrespond($cmd, $criteres['date']) || !$this->lieuCorrespond($cmd, $criteres['lieu'])) {
                continue;
            }
            foreach ($cmd->getLignes() as $ligne) {
                if ($criteres['produit'] === '' || $ligne->getProduitCode() === $criteres['produit']) {
                    $lignes[] = $ligne;
                }
            }
        }
        return $lignes;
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
            $nb = count($cmd->getLignes());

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

            foreach ($cmd->getLignes() as $ligne) {
                $code = $ligne->getProduitCode();
                $produits[$code] ??= ['nom' => $ligne->getProduitNom(), 'nb' => 0];
                $produits[$code]['nb']++;
            }
        }

        uasort($produits, fn ($a, $b) => strcasecmp($a['nom'], $b['nom']));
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
