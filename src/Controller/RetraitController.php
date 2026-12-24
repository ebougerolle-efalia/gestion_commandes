<?php

namespace App\Controller;

use App\Entity\Commande;
use App\Repository\CarteRepository;
use App\Repository\CommandeRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Écran simplifié pour remettre les commandes aux clients */
class RetraitController extends AbstractController
{
    /** Valeur du filtre date pour afficher tous les jours (sans ce paramètre : le jour même) */
    private const TOUTES = 'toutes';

    #[Route('/retraits/{carteId}', name: 'app_retrait_index', requirements: ['carteId' => '\d+'])]
    public function index(int $carteId, Request $request, CarteRepository $carteRepo, CommandeRepository $cmdRepo): Response
    {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException('Carte non trouvée');
        }

        $options = $cmdRepo->getOptionsFiltres($carte);
        $lieu = (string) $request->query->get('lieu', '');
        $date = (string) $request->query->get('date', '');
        if ($date === '') {
            // Par défaut : les retraits du jour, s'il y en a
            $aujourdhui = (new \DateTimeImmutable('now', new \DateTimeZone(Commande::FUSEAU)))->format('Y-m-d');
            $date = isset($options['dates'][$aujourdhui]) ? $aujourdhui : self::TOUTES;
        }

        $aucun = CommandeRepository::FILTRE_AUCUN;
        $commandes = array_filter($cmdRepo->findByCarte($carte), function (Commande $c) use ($date, $lieu, $aucun) {
            $dateCommande = $c->getDateRetrait()?->format('Y-m-d') ?? $aucun;
            $lieuCommande = (string) ($c->getLieuRetrait()?->getId() ?? $aucun);

            return ($date === self::TOUTES || $date === $dateCommande) && ($lieu === '' || $lieu === $lieuCommande);
        });
        $collator = new \Collator('fr_FR');
        usort($commandes, fn (Commande $a, Commande $b) => $collator->compare($a->getNomClient(), $b->getNomClient()));

        return $this->render('retrait/index.html.twig', [
            'carte' => $carte,
            'cartes' => $carteRepo->findAllOrdered(),
            'commandes' => $commandes,
            'options' => $options,
            'filtres' => ['date' => $date, 'lieu' => $lieu],
            'aucun' => $aucun,
            'toutes' => self::TOUTES,
        ]);
    }
}
