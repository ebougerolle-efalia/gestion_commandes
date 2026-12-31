<?php

namespace App\Controller;

use App\Repository\CarteRepository;
use App\Repository\CommandeRepository;
use App\Repository\ComposantRepository;
use App\Repository\LigneCommandeRepository;
use App\Service\BoutiqueCourante;
use Sensiolabs\GotenbergBundle\GotenbergPdfInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Suivi de la fabrication par produit (sans aucun montant) */
class ProductionController extends AbstractController
{
    #[Route('/production/{carteId}', name: 'app_production_index', requirements: ['carteId' => '\d+'])]
    public function index(int $carteId, Request $request, CarteRepository $carteRepo, CommandeRepository $cmdRepo, ComposantRepository $composants): Response
    {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException('Carte non trouvée');
        }

        $filtres = $this->filtres($request);

        return $this->render('production/index.html.twig', [
            'carte' => $carte,
            'cartes' => $carteRepo->findAllOrdered(),
            'filtres' => $filtres,
            'options' => $cmdRepo->getOptionsFiltres($carte),
            'aucun' => CommandeRepository::FILTRE_AUCUN,
            'stats' => $cmdRepo->getStats($carte, $filtres, $composants->parCode($carte->getId())),
        ]);
    }

    /** Fiche labo en PDF : quantités à produire, sans aucun montant, avec les filtres de l'écran */
    #[Route('/production/{carteId}/pdf', name: 'app_production_pdf', requirements: ['carteId' => '\d+'])]
    public function pdf(int $carteId, Request $request, CarteRepository $carteRepo, CommandeRepository $cmdRepo, ComposantRepository $composants, GotenbergPdfInterface $gotenberg): Response
    {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException('Carte non trouvée');
        }
        $filtres = $this->filtres($request);

        return $gotenberg->html()
            ->content('statistique/print.html.twig', [
                'carte' => $carte,
                'filtres' => $filtres,
                'options' => $cmdRepo->getOptionsFiltres($carte),
                'aucun' => CommandeRepository::FILTRE_AUCUN,
                'stats' => $cmdRepo->getStats($carte, $filtres, $composants->parCode($carte->getId())),
                'statsParDate' => $cmdRepo->getStatsParDate($carte, $filtres),
                'labo' => true,
            ])
            ->paperSize(8.27, 11.69)          // A4 en pouces
            ->margins(0.59, 0.59, 0.59, 0.59) // ~15mm
            ->printBackground(true)
            ->preferCssPageSize(false)
            ->fileName('production-' . $carte->getNom())
            ->generate()
            ->stream();
    }

    /**
     * Marquer plusieurs lignes « Fait » (ou « À faire ») d'un coup (AJAX).
     * « lignes » : identifiants de lignes, ou « ligne:plat » pour un plat de menu.
     * La page envoie les lignes qu'elle affiche : une commande saisie entre-temps n'est pas marquée à l'insu de l'utilisateur.
     */
    #[Route('/api/lignes/production', name: 'app_production_lot', methods: ['POST'])]
    public function lot(Request $request, LigneCommandeRepository $repo, BoutiqueCourante $boutiques): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!is_bool($data['produitFait'] ?? null) || !is_array($data['lignes'] ?? null)) {
            return new JsonResponse(['error' => 'Paramètres « lignes » et « produitFait » attendus'], 400);
        }

        return new JsonResponse([
            'ok' => true,
            'modifiees' => $repo->marquerProduction(array_map('strval', array_filter($data['lignes'], 'is_scalar')), $data['produitFait'], $boutiques->idsFiltre()),
        ]);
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
