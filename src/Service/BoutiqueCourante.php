<?php

namespace App\Service;

use App\Entity\Boutique;
use App\Entity\Carte;
use App\Entity\Commande;
use App\Entity\User;
use App\Repository\BoutiqueRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Boutique en cours de l'utilisateur et boutiques auxquelles il a accès.
 *
 * - Un administrateur, ou un utilisateur sans boutique attribuée, a accès à toutes les boutiques.
 * - La boutique en cours est choisie dans l'en-tête (cookie) ; « toutes » (null) regroupe
 *   les boutiques accessibles (ex. production du labo).
 * - Avec une seule boutique, rien ne change dans l'interface : aucun sélecteur, aucun filtre.
 *
 * Disponible dans Twig sous le nom « boutique_courante ».
 */
class BoutiqueCourante
{
    public const COOKIE = 'boutique_courante';
    public const TOUTES = 'toutes';

    /** @var Boutique[]|null */
    private ?array $actives = null;
    /** @var Boutique[]|null */
    private ?array $accessibles = null;
    private bool $resolu = false;
    private ?Boutique $boutique = null;

    public function __construct(
        private readonly BoutiqueRepository $repo,
        private readonly Security $security,
        private readonly RequestStack $requestStack,
    ) {
    }

    /** @return Boutique[] boutiques actives de l'instance */
    public function actives(): array
    {
        return $this->actives ??= $this->repo->findActives();
    }

    /** Plusieurs boutiques actives : afficher le sélecteur, les colonnes et les filtres de boutique */
    public function multi(): bool
    {
        return count($this->actives()) > 1;
    }

    private function user(): ?User
    {
        $u = $this->security->getUser();
        return $u instanceof User ? $u : null;
    }

    public function accedeAToutes(): bool
    {
        return $this->user()?->accedeAToutesLesBoutiques() ?? false;
    }

    /** @return Boutique[] boutiques actives accessibles à l'utilisateur connecté */
    public function accessibles(): array
    {
        if ($this->accessibles !== null) {
            return $this->accessibles;
        }
        if ($this->accedeAToutes()) {
            return $this->accessibles = $this->actives();
        }
        $siennes = $this->user()?->getBoutiques()->toArray() ?? [];
        return $this->accessibles = array_values(array_filter($this->actives(), fn (Boutique $b) => in_array($b, $siennes, true)));
    }

    /** Boutique en cours ; null = toutes les boutiques accessibles */
    public function get(): ?Boutique
    {
        if ($this->resolu) {
            return $this->boutique;
        }
        $this->resolu = true;
        $accessibles = $this->accessibles();
        if (count($accessibles) === 1) {
            return $this->boutique = $accessibles[0];
        }
        $choix = (string) $this->requestStack->getCurrentRequest()?->cookies->get(self::COOKIE, '');
        foreach ($accessibles as $b) {
            if ((string) $b->getId() === $choix) {
                return $this->boutique = $b;
            }
        }
        return $this->boutique = null;
    }

    /** Peut choisir « Toutes les boutiques » dans le sélecteur */
    public function peutChoisirToutes(): bool
    {
        return count($this->accessibles()) > 1;
    }

    /**
     * Boutiques à retenir dans les requêtes sur les commandes.
     * null = pas de filtre (accès à toutes et « toutes » choisi, ou instance à une seule boutique).
     *
     * @return int[]|null
     */
    public function idsFiltre(): ?array
    {
        if (!$this->multi()) {
            return $this->accedeAToutes() || $this->accessibles() !== [] ? null : [0];
        }
        if ($courante = $this->get()) {
            return [$courante->getId()];
        }
        if ($this->accedeAToutes()) {
            return null;
        }
        // Aucune boutique accessible : rien à voir (0 ne correspond à aucune boutique)
        return array_map(fn (Boutique $b) => $b->getId(), $this->accessibles()) ?: [0];
    }

    /** La commande est-elle visible par l'utilisateur (sinon 404) */
    public function peutVoir(Commande $commande): bool
    {
        if ($this->accedeAToutes()) {
            return true;
        }
        $b = $commande->getBoutique();
        // Sans boutique (avant le rattachement) : visible tant qu'il n'y a qu'une boutique
        return $b === null ? !$this->multi() : in_array($b, $this->accessibles(), true);
    }

    /** La carte est-elle proposée dans la boutique en cours (ou dans l'une des boutiques accessibles) */
    public function proposeCarte(Carte $carte): bool
    {
        if (!$this->multi() || $carte->getBoutiques()->isEmpty()) {
            return true;
        }
        $boutiques = ($b = $this->get()) ? [$b] : $this->accessibles();
        foreach ($boutiques as $boutique) {
            if ($carte->getBoutiques()->contains($boutique)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Boutiques proposées à la saisie d'une commande sur cette carte :
     * accessibles à l'utilisateur et où la carte est proposée.
     *
     * @return Boutique[]
     */
    public function pourSaisie(Carte $carte, ?Commande $commande = null): array
    {
        $liste = array_values(array_filter($this->accessibles(), fn (Boutique $b) => $carte->estProposeeDans($b)));
        // En modification : garder la boutique actuelle même si elle n'est plus proposée
        if ($commande?->getBoutique() && !in_array($commande->getBoutique(), $liste, true)) {
            $liste[] = $commande->getBoutique();
        }
        return $liste;
    }

    /** Boutique présélectionnée à la saisie */
    public function parDefautPourSaisie(Carte $carte, ?Commande $commande = null): ?Boutique
    {
        if ($commande?->getBoutique()) {
            return $commande->getBoutique();
        }
        $liste = $this->pourSaisie($carte);
        $courante = $this->get();
        if ($courante && in_array($courante, $liste, true)) {
            return $courante;
        }
        return count($liste) === 1 ? $liste[0] : null;
    }
}
