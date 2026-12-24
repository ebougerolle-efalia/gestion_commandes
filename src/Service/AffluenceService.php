<?php

namespace App\Service;

use App\Entity\Commande;

/** Affluence des retraits : prévue (créneau noté à la commande) et réelle (heure de validation du retrait) */
class AffluenceService
{
    /** Plages horaires : libellé => [heure de fin, plage proposée à la saisie (donc conseillable)] */
    private const PLAGES = [
        'Avant 10h' => [10, false],
        '10h-12h' => [12, true],
        '12h-14h' => [14, true],
        '14h-16h' => [16, true],
        '16h-18h' => [18, true],
        'Après 18h' => [24, false],
    ];

    /** Créneaux larges : répartis à parts égales sur les plages qu'ils couvrent */
    private const LARGES = [
        'Matin' => ['Avant 10h', '10h-12h'],
        'Après-midi' => ['14h-16h', '16h-18h'],
        'Soir' => ['Après 18h'],
    ];

    /**
     * Retraits prévus par plage horaire.
     *
     * @param Commande[] $commandes
     * @param ?int $heureActuelle Si le jour affiché est aujourd'hui : les plages terminées ne sont plus conseillées
     * @return array{plages: array<string, array{precis: int, estime: float, total: float, passee: bool, calme: bool}>, avecHoraire: int, larges: array<string, int>, autres: array<string, int>}
     */
    public function prevus(array $commandes, ?int $heureActuelle = null): array
    {
        $plages = [];
        foreach (self::PLAGES as $nom => [$fin]) {
            $plages[$nom] = ['precis' => 0, 'estime' => 0.0, 'total' => 0.0, 'passee' => $heureActuelle !== null && $heureActuelle >= $fin, 'calme' => false];
        }

        $avecHoraire = 0;
        $larges = $autres = [];
        foreach ($commandes as $c) {
            $creneau = trim((string) $c->getCreneauRetrait());
            if ($creneau === '') {
                continue;
            }
            $avecHoraire++;
            if (isset($plages[$creneau])) {
                $plages[$creneau]['precis']++;
            } elseif (isset(self::LARGES[$creneau])) {
                $larges[$creneau] = ($larges[$creneau] ?? 0) + 1;
                foreach (self::LARGES[$creneau] as $p) {
                    $plages[$p]['estime'] += 1 / count(self::LARGES[$creneau]);
                }
            } else {
                $autres[$creneau] = ($autres[$creneau] ?? 0) + 1;   // ancien libellé : signalé, pas deviné
            }
        }
        foreach ($plages as &$p) {
            $p['total'] = $p['precis'] + $p['estime'];
        }
        unset($p);

        // Plages les plus calmes, parmi celles proposées à la saisie et pas encore passées
        $candidates = array_filter($plages, fn (array $p, string $nom) => self::PLAGES[$nom][1] && !$p['passee'], ARRAY_FILTER_USE_BOTH);
        $totaux = array_column($candidates, 'total');
        if (count($totaux) > 1 && min($totaux) < max($totaux)) {
            foreach ($candidates as $nom => $p) {
                $plages[$nom]['calme'] = $p['total'] === min($totaux);
            }
        }

        return compact('plages', 'avecHoraire', 'larges', 'autres');
    }

    /**
     * Retraits validés : jour et minute de la journée (heure de Paris).
     *
     * @param Commande[] $commandes
     * @return list<array{jour: string, minute: int}>
     */
    public function effectues(array $commandes, ?string $jour = null): array
    {
        $retraits = [];
        foreach ($commandes as $c) {
            $le = $c->getRetireeLeLocale();
            if ($le && ($jour === null || $jour === $le->format('Y-m-d'))) {
                $retraits[] = ['jour' => $le->format('Y-m-d'), 'minute' => (int) $le->format('G') * 60 + (int) $le->format('i')];
            }
        }

        return $retraits;
    }
}
