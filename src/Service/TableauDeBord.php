<?php

namespace App\Service;

use App\Entity\Carte;
use App\Entity\Commande;
use App\Repository\CommandeRepository;
use App\Repository\ComposantRepository;

/**
 * Données du tableau de bord (page d'accueil) : retraits du jour, encaissements, production à finir,
 * commandes en retard et les 7 prochains jours, toutes cartes proposées dans la boutique en cours.
 */
class TableauDeBord
{
    public const NB_JOURS = 7;

    public function __construct(private readonly CommandeRepository $commandes, private readonly ComposantRepository $composants)
    {
    }

    /** @param Carte[] $cartes */
    public function calculer(array $cartes, ?\DateTimeImmutable $aujourdhui = null): array
    {
        $aujourdhui ??= new \DateTimeImmutable('today', new \DateTimeZone(Commande::FUSEAU));
        $aujourdhui = $aujourdhui->setTime(0, 0);
        $demain = $aujourdhui->modify('+1 day');
        $fin = $aujourdhui->modify('+' . (self::NB_JOURS - 1) . ' days');
        $jour = $aujourdhui->format('Y-m-d');
        $jourDemain = $demain->format('Y-m-d');

        $duJour = [];
        $enRetard = [];
        $jours = [];
        for ($d = $aujourdhui; $d <= $fin; $d = $d->modify('+1 day')) {
            $jours[$d->format('Y-m-d')] = ['date' => $d, 'nb' => 0, 'montant' => 0.0, 'lignes' => 0, 'lignesFaites' => 0];
        }
        $aProduire = [];

        foreach ($this->commandes->findPourTableauDeBord($cartes, $aujourdhui, $fin) as $c) {
            $date = $c->getDateRetrait()?->format('Y-m-d');
            if ($date === null) {
                continue;
            }
            if ($date < $jour) {
                $enRetard[] = $c;
                continue;
            }
            if ($date === $jour) {
                $duJour[] = $c;
            }

            $j = &$jours[$date];
            $j['nb']++;
            $j['montant'] += $c->getTotal();
            foreach ($c->getLignes() as $l) {
                $j['lignes']++;
                if ($l->isProduitFait()) {
                    $j['lignesFaites']++;
                } elseif (!$c->isRetiree() && ($date === $jour || $date === $jourDemain)) {
                    // Reste à produire pour aujourd'hui et demain, regroupé par produit (menus : par plat)
                    [$q, $unite] = $l->getQuantiteProduction();
                    $plats = $this->composants->pourLigne($l);
                    $restants = $plats
                        ? array_map(fn ($p) => [$p['nom'], $q * $p['quantite'], $p['unite']], array_filter($plats, fn ($p) => !$l->isPlatFait($p['id'])))
                        : [[$l->getProduitNom(), $q, $unite]];
                    foreach ($restants as [$nom, $qte, $u]) {
                        $cle = $nom . '|' . $u;
                        $aProduire[$cle] ??= ['nom' => $nom, 'unite' => $u, 'aujourdhui' => 0.0, 'demain' => 0.0, 'commandes' => []];
                        $aProduire[$cle][$date === $jour ? 'aujourdhui' : 'demain'] += $qte;
                        $aProduire[$cle]['commandes'][$c->getId()] = true;
                    }
                }
            }
            unset($j);
        }

        usort($duJour, fn (Commande $a, Commande $b) => [self::ordreCreneau($a->getCreneauRetrait()), $a->getNomClient()] <=> [self::ordreCreneau($b->getCreneauRetrait()), $b->getNomClient()]);
        usort($enRetard, fn (Commande $a, Commande $b) => [$a->getDateRetrait(), $a->getNomClient()] <=> [$b->getDateRetrait(), $b->getNomClient()]);
        $aProduire = array_values(array_map(fn ($p) => $p + ['nbCommandes' => count($p['commandes'])], $aProduire));
        usort($aProduire, fn ($a, $b) => [$b['aujourdhui'] > 0, $b['nbCommandes'], $a['nom']] <=> [$a['aujourdhui'] > 0, $a['nbCommandes'], $b['nom']]);

        $retirees = array_filter($duJour, fn (Commande $c) => $c->isRetiree());
        $restantes = array_filter($duJour, fn (Commande $c) => !$c->isRetiree());
        $pretes = array_filter($restantes, fn (Commande $c) => self::estPrete($c));
        $lignesAFaire = $jours[$jour]['lignes'] - $jours[$jour]['lignesFaites'] + $jours[$jourDemain]['lignes'] - $jours[$jourDemain]['lignesFaites'];

        return [
            'aujourdhui' => $aujourdhui,
            'retraits' => $duJour,
            'nbRetraits' => count($duJour),
            'nbRetirees' => count($retirees),
            'nbRestantes' => count($restantes),
            'nbPretes' => count($pretes),
            'aEncaisser' => array_sum(array_map(fn (Commande $c) => $c->getReste(), $restantes)),
            'encaisse' => array_sum(array_map(fn (Commande $c) => $c->getTotal() - $c->getAcompte(), $retirees)),
            'aProduire' => $aProduire,
            'lignesAFaire' => $lignesAFaire,
            'enRetard' => $enRetard,
            'resteEnRetard' => array_sum(array_map(fn (Commande $c) => $c->getReste(), $enRetard)),
            'jours' => array_values($jours),
        ];
    }

    /** Toutes les lignes de la commande sont « Fait » */
    public static function estPrete(Commande $c): bool
    {
        foreach ($c->getLignes() as $l) {
            if (!$l->isProduitFait()) {
                return false;
            }
        }
        return count($c->getLignes()) > 0;
    }

    /** Ordre d'affichage des créneaux : par heure de début (« Matin » ≈ 9h…), sans créneau à la fin */
    public static function ordreCreneau(?string $creneau): int
    {
        if ($creneau === null || $creneau === '') {
            return 99;
        }
        if (preg_match('/^(\d{1,2})h/', $creneau, $m)) {
            return (int) $m[1];
        }
        return match (mb_strtolower($creneau)) {
            'matin' => 9,
            'après-midi', 'apres-midi' => 14,
            'soir' => 18,
            default => 98,
        };
    }
}
