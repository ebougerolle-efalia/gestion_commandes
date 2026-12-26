<?php

namespace App\Service;

use App\Entity\Carte;
use App\Repository\CarteRepository;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Carte « en cours » : la dernière carte consultée (cookie), sinon celle qui a reçu
 * la commande la plus récente, sinon la dernière créée.
 * Sert à la page d'accueil et à la barre latérale des pages qui ne dépendent pas d'une carte.
 * Seules les cartes proposées dans la boutique en cours sont retenues.
 */
class CarteCourante
{
    public const COOKIE = 'carte_courante';

    private bool $resolu = false;
    private ?Carte $carte = null;

    public function __construct(
        private readonly CarteRepository $carteRepo,
        private readonly RequestStack $requestStack,
        private readonly BoutiqueCourante $boutiques,
    ) {
    }

    public function get(): ?Carte
    {
        if ($this->resolu) {
            return $this->carte;
        }
        $this->resolu = true;

        $id = (int) $this->requestStack->getCurrentRequest()?->cookies->get(self::COOKIE, 0);
        if ($id > 0 && ($carte = $this->carteRepo->find($id)) && $this->boutiques->proposeCarte($carte)) {
            return $this->carte = $carte;
        }

        $recente = $this->carteRepo->findAvecCommandeLaPlusRecente();
        if ($recente && $this->boutiques->proposeCarte($recente)) {
            return $this->carte = $recente;
        }

        return $this->carte = $this->proposees()[0] ?? null;
    }

    /** @return Carte[] cartes proposées dans la boutique en cours */
    public function proposees(): array
    {
        return array_values(array_filter($this->carteRepo->findAllOrdered(), fn (Carte $c) => $this->boutiques->proposeCarte($c)));
    }
}
