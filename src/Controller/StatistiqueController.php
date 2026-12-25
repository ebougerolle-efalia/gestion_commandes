<?php

namespace App\Controller;

use App\Entity\Carte;
use App\Repository\CarteRepository;
use App\Repository\CommandeRepository;
use Sensiolabs\GotenbergBundle\GotenbergPdfInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class StatistiqueController extends AbstractController
{
    #[Route('/statistiques/{carteId}', name: 'app_statistique_index')]
    public function index(int $carteId, Request $request, CarteRepository $carteRepo, CommandeRepository $cmdRepo): Response
    {
        $carte = $this->carte($carteRepo, $carteId);
        $filtres = $this->filtres($request);
        $stats = $cmdRepo->getStats($carte, $filtres);

        // Comparaison avec une autre carte (ex. l'an dernier) : sur l'ensemble des deux cartes,
        // avec le même filtre de lieu (les dates ne se correspondent pas d'une carte à l'autre)
        $cartes = $carteRepo->findAllOrdered();
        $autres = array_values(array_filter($cartes, fn (Carte $c) => $c->getId() !== $carte->getId()));
        $comparaison = null;
        $autre = $request->query->getInt('comparer') ? $carteRepo->find($request->query->getInt('comparer')) : null;
        if ($autre && $autre->getId() !== $carte->getId()) {
            $filtreLieu = ['lieu' => $filtres['lieu']];
            $comparaison = $this->comparer($autre, $cmdRepo->getStats($carte, $filtreLieu), $cmdRepo->getStats($autre, $filtreLieu));
        }

        return $this->render('statistique/index.html.twig', [
            'carte' => $carte,
            'cartes' => $cartes,
            'autresCartes' => $autres,
            'filtres' => $filtres,
            'options' => $cmdRepo->getOptionsFiltres($carte),
            'aucun' => CommandeRepository::FILTRE_AUCUN,
            'stats' => $stats,
            'statsParDate' => $cmdRepo->getStatsParDate($carte, $filtres),
            'caParLieu' => $cmdRepo->getCaParLieu($carte, $filtres),
            'caParBoutique' => $cmdRepo->getCaParBoutique($carte, $filtres),
            'caParCategorie' => $cmdRepo->getCaParCategorie($carte, $filtres),
            'comparaison' => $comparaison,
        ]);
    }

    /** PDF des statistiques de la carte (mêmes filtres que l'écran) */
    #[Route('/statistiques/{carteId}/pdf', name: 'app_statistique_pdf')]
    public function pdf(int $carteId, Request $request, CarteRepository $carteRepo, CommandeRepository $cmdRepo, GotenbergPdfInterface $gotenberg): Response
    {
        $carte = $this->carte($carteRepo, $carteId);
        $filtres = $this->filtres($request);
        if ($request->query->getBoolean('labo')) {
            // Ancien lien de la fiche labo (favori) : ne pas sortir les montants à sa place
            return $this->redirectToRoute('app_production_pdf', ['carteId' => $carteId] + $filtres);
        }

        return $gotenberg->html()
            ->content('statistique/print.html.twig', [
                'carte' => $carte,
                'filtres' => $filtres,
                'options' => $cmdRepo->getOptionsFiltres($carte),
                'aucun' => CommandeRepository::FILTRE_AUCUN,
                'stats' => $cmdRepo->getStats($carte, $filtres),
                'statsParDate' => $cmdRepo->getStatsParDate($carte, $filtres),
                'caParLieu' => $cmdRepo->getCaParLieu($carte, $filtres),
                'caParBoutique' => $cmdRepo->getCaParBoutique($carte, $filtres),
                'caParCategorie' => $cmdRepo->getCaParCategorie($carte, $filtres),
                'labo' => false,
            ])
            ->paperSize(8.27, 11.69)          // A4 en pouces
            ->margins(0.59, 0.59, 0.59, 0.59) // ~15mm
            ->printBackground(true)
            ->preferCssPageSize(false)
            ->fileName('statistiques-' . $carte->getNom())
            ->generate()
            ->stream();
    }

    /** Décompte par produit au format CSV (ouvrable dans Excel), avec les filtres de l'écran */
    #[Route('/statistiques/{carteId}/export', name: 'app_statistique_export')]
    public function export(int $carteId, Request $request, CarteRepository $carteRepo, CommandeRepository $cmdRepo): Response
    {
        $carte = $this->carte($carteRepo, $carteId);
        $stats = $cmdRepo->getStats($carte, $this->filtres($request));
        $nombre = fn (float $v) => str_replace('.', ',', (string) round($v, 3));
        $libelleDate = fn (string $d) => $d === CommandeRepository::FILTRE_AUCUN ? 'Sans date' : (new \DateTimeImmutable($d))->format('d/m/Y');

        $lignes = [array_merge(
            ['Catégorie', 'Produit', 'Unité'],
            array_map($libelleDate, $stats['dates']),
            ['Total', 'Déjà fait', 'Reste à faire', 'Commandes', 'Détail (nombre × quantité)']
        )];
        foreach ($stats['parCategorie'] as $cat) {
            foreach ($cat['produits'] as $p) {
                $lignes[] = array_merge(
                    [$cat['nom'], $p['produit_nom'], $p['unite']],
                    array_map(fn ($d) => !isset($p['parDate'][$d]) ? '' : ($p['parDate'][$d] == 0 && $p['unite'] === 'kg' ? 'à peser' : $nombre($p['parDate'][$d])), $stats['dates']),
                    [$nombre($p['quantite']), $nombre($p['quantiteFaite']), $nombre($p['reste']), $p['nbCommandes'],
                     implode(' · ', array_map(fn ($d) => $d[0] . '×' . $nombre($d[1]), $p['detail']))]
                );
            }
        }

        // Point-virgule et BOM UTF-8 : Excel en français l'ouvre directement avec les accents
        $csv = "\u{FEFF}";
        $flux = fopen('php://temp', 'r+');
        foreach ($lignes as $l) {
            fputcsv($flux, $l, ';', '"', '');
        }
        rewind($flux);
        $csv .= stream_get_contents($flux);
        fclose($flux);

        $response = new Response($csv);
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            'decompte-' . $carte->getNom() . '.csv',
            'decompte.csv'
        ));

        return $response;
    }

    /**
     * Compare le décompte de deux cartes, produit par produit (même nom, sans tenir compte
     * des accents ni des majuscules, et même unité).
     */
    private function comparer(Carte $autre, array $stats, array $statsAutre): array
    {
        $cle = fn (array $p) => preg_replace('/\p{Mn}/u', '', mb_strtolower(trim(\Normalizer::normalize($p['produit_nom'], \Normalizer::FORM_D) ?: $p['produit_nom']))) . '|' . $p['unite'];

        $produits = [];
        foreach ($stats['decompte'] as $p) {
            $produits[$cle($p)] = ['nom' => $p['produit_nom'], 'unite' => $p['unite'], 'actuel' => $p['quantite'], 'autre' => null];
        }
        foreach ($statsAutre['decompte'] as $p) {
            $k = $cle($p);
            if (isset($produits[$k])) {
                $produits[$k]['autre'] = $p['quantite'];
            } else {
                $produits[$k] = ['nom' => $p['produit_nom'], 'unite' => $p['unite'], 'actuel' => null, 'autre' => $p['quantite']];
            }
        }
        // Produits des deux cartes d'abord (par quantité actuelle), puis nouveaux, puis plus proposés
        usort($produits, fn ($a, $b) => [$a['actuel'] === null, $a['autre'] === null, -($a['actuel'] ?? $a['autre'])]
            <=> [$b['actuel'] === null, $b['autre'] === null, -($b['actuel'] ?? $b['autre'])]);

        $resume = fn (array $s) => [
            'commandes' => $s['totalCommandes'],
            'ca' => $s['chiffreAffaires'],
            'panier' => $s['totalCommandes'] > 0 ? $s['chiffreAffaires'] / $s['totalCommandes'] : 0,
        ];

        return ['carte' => $autre, 'actuel' => $resume($stats), 'autre' => $resume($statsAutre), 'produits' => $produits];
    }

    private function carte(CarteRepository $carteRepo, int $carteId): Carte
    {
        return $carteRepo->find($carteId) ?? throw $this->createNotFoundException();
    }

    /** @return array{date: string, lieu: string} */
    private function filtres(Request $request): array
    {
        return [
            'date' => (string) $request->query->get('date', ''),
            'lieu' => (string) $request->query->get('lieu', ''),
        ];
    }
}
