<?php

namespace App\Controller;

use App\Repository\CarteRepository;
use App\Repository\CommandeRepository;
use Sensiolabs\GotenbergBundle\GotenbergPdfInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class StatistiqueController extends AbstractController
{
    #[Route('/statistiques/{carteId}', name: 'app_statistique_index')]
    public function index(int $carteId, CarteRepository $carteRepo, CommandeRepository $cmdRepo): Response
    {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException();
        }

        return $this->render('statistique/index.html.twig', [
            'carte' => $carte,
            'cartes' => $carteRepo->findAllOrdered(),
            'stats' => $cmdRepo->getStats($carte),
            'statsParDate' => $cmdRepo->getStatsParDate($carte),
        ]);
    }

    /** PDF des statistiques de la carte */
    #[Route('/statistiques/{carteId}/pdf', name: 'app_statistique_pdf')]
    public function pdf(int $carteId, CarteRepository $carteRepo, CommandeRepository $cmdRepo, GotenbergPdfInterface $gotenberg): Response
    {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException();
        }

        return $gotenberg->html()
            ->content('statistique/print.html.twig', [
                'carte' => $carte,
                'stats' => $cmdRepo->getStats($carte),
                'statsParDate' => $cmdRepo->getStatsParDate($carte),
            ])
            ->paperSize(8.27, 11.69)          // A4 en pouces
            ->margins(0.59, 0.59, 0.59, 0.59) // ~15mm
            ->printBackground(true)
            ->preferCssPageSize(false)
            ->fileName('statistiques-' . $carte->getNom() . '.pdf')
            ->generate()
            ->stream();
    }
}
