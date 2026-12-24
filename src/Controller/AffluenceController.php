<?php

namespace App\Controller;

use App\Entity\Commande;
use App\Repository\CarteRepository;
use App\Repository\CommandeRepository;
use App\Service\AffluenceService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Affluence des retraits, pour conseiller une heure creuse aux clients */
class AffluenceController extends AbstractController
{
    private const TOUTES = 'toutes';

    #[Route('/affluence/{carteId}', name: 'app_affluence_index', requirements: ['carteId' => '\d+'])]
    public function index(int $carteId, Request $request, CarteRepository $carteRepo, CommandeRepository $cmdRepo, AffluenceService $affluence): Response
    {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException('Carte non trouvée');
        }

        $maintenant = new \DateTimeImmutable('now', new \DateTimeZone(Commande::FUSEAU));
        $aujourdhui = $maintenant->format('Y-m-d');
        $options = $cmdRepo->getOptionsFiltres($carte);
        $lieu = (string) $request->query->get('lieu', '');
        $date = (string) $request->query->get('date', '');
        if ($date === '') {
            // Par défaut : aujourd'hui, sinon le prochain jour de retrait
            $aVenir = array_filter(array_keys($options['dates']), fn (string $d) => $d >= $aujourdhui);
            $date = $aVenir ? min($aVenir) : self::TOUTES;
        }

        $aucun = CommandeRepository::FILTRE_AUCUN;
        $duLieu = array_filter($cmdRepo->findByCarte($carte), fn (Commande $c) => $lieu === '' || $lieu === (string) ($c->getLieuRetrait()?->getId() ?? $aucun));
        $prevues = array_filter($duLieu, fn (Commande $c) => $date === self::TOUTES || $date === ($c->getDateRetrait()?->format('Y-m-d') ?? $aucun));
        // Retraits réels : le jour choisi est celui où le client est venu, même s'il était attendu un autre jour
        $effectues = $date === $aucun ? $affluence->effectues($prevues) : $affluence->effectues($duLieu, $date === self::TOUTES ? null : $date);

        return $this->render('affluence/index.html.twig', [
            'carte' => $carte,
            'cartes' => $carteRepo->findAllOrdered(),
            'options' => $options,
            'filtres' => ['date' => $date, 'lieu' => $lieu],
            'aucun' => $aucun,
            'toutes' => self::TOUTES,
            'unJour' => !in_array($date, [self::TOUTES, $aucun], true),
            'nbPrevues' => count($prevues),
            'prevus' => $affluence->prevus($prevues, $date === $aujourdhui ? (int) $maintenant->format('G') : null),
            'effectues' => $effectues,
        ]);
    }
}
