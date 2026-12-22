<?php

namespace App\Controller;

use App\Entity\Carte;
use App\Repository\CarteRepository;
use App\Repository\CommandeRepository;
use Sensiolabs\GotenbergBundle\GotenbergPdfInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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

        return $this->render('statistique/index.html.twig', [
            'carte' => $carte,
            'cartes' => $carteRepo->findAllOrdered(),
            'filtres' => $filtres,
            'options' => $cmdRepo->getOptionsFiltres($carte),
            'aucun' => CommandeRepository::FILTRE_AUCUN,
            'stats' => $cmdRepo->getStats($carte, $filtres),
            'statsParDate' => $cmdRepo->getStatsParDate($carte, $filtres),
        ]);
    }

    /**
     * PDF des statistiques de la carte (mêmes filtres que l'écran).
     * ?labo=1 : version pour le labo / les salariés, sans aucun montant.
     */
    #[Route('/statistiques/{carteId}/pdf', name: 'app_statistique_pdf')]
    public function pdf(int $carteId, Request $request, CarteRepository $carteRepo, CommandeRepository $cmdRepo, GotenbergPdfInterface $gotenberg): Response
    {
        $carte = $this->carte($carteRepo, $carteId);
        $filtres = $this->filtres($request);
        $labo = $request->query->getBoolean('labo');

        return $gotenberg->html()
            ->content('statistique/print.html.twig', [
                'carte' => $carte,
                'filtres' => $filtres,
                'options' => $cmdRepo->getOptionsFiltres($carte),
                'aucun' => CommandeRepository::FILTRE_AUCUN,
                'stats' => $cmdRepo->getStats($carte, $filtres),
                'statsParDate' => $cmdRepo->getStatsParDate($carte, $filtres),
                'labo' => $labo,
            ])
            ->paperSize(8.27, 11.69)          // A4 en pouces
            ->margins(0.59, 0.59, 0.59, 0.59) // ~15mm
            ->printBackground(true)
            ->preferCssPageSize(false)
            ->fileName(($labo ? 'production-' : 'statistiques-') . $carte->getNom())
            ->generate()
            ->stream();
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
