<?php

namespace App\Service;

use App\Entity\Carte;
use App\Repository\CarteRepository;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Carte « en cours » : la dernière carte consultée (cookie), sinon celle qui a reçu
 * la commande la plus récente, sinon la dernière créée.
 * Sert à la page d'accueil et à la barre latérale des pages qui ne dépendent pas d'une carte.
 */
class CarteCourante
{
    public const COOKIE = 'carte_courante';

    private bool $resolu = false;
    private ?Carte $carte = null;

    public function __construct(
        private readonly CarteRepository $carteRepo,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function get(): ?Carte
    {
        if ($this->resolu) {
            return $this->carte;
        }
        $this->resolu = true;

        $id = (int) $this->requestStack->getCurrentRequest()?->cookies->get(self::COOKIE, 0);
        if ($id > 0 && ($carte = $this->carteRepo->find($id))) {
            return $this->carte = $carte;
        }

        return $this->carte = $this->carteRepo->findAvecCommandeLaPlusRecente()
            ?? ($this->carteRepo->findAllOrdered()[0] ?? null);
    }
}
