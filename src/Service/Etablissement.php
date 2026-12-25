<?php

namespace App\Service;

use App\Entity\Boutique;
use App\Entity\Parametres;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Informations de l'entreprise (paramètres de l'instance), pour l'application et les éditions.
 * Disponible dans Twig sous le nom « etablissement ».
 */
class Etablissement
{
    public const FORMATS_LOGO = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/svg+xml' => 'svg'];

    private ?Parametres $parametres = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        #[Autowire('%kernel.project_dir%/var/data/logo')]
        private readonly string $dossierLogo,
    ) {
    }

    /** Paramètres de l'instance (créés vides au premier accès en écriture) */
    public function parametres(): Parametres
    {
        return $this->parametres ??= $this->em->find(Parametres::class, 1) ?? new Parametres();
    }

    public function enregistrer(): void
    {
        $p = $this->parametres();
        if (!$this->em->contains($p)) {
            $this->em->persist($p);
        }
        $this->em->flush();
    }

    public function nom(): string { return $this->parametres()->getNomAffiche(); }
    public function activite(): ?string { return $this->parametres()->getActivite(); }

    /**
     * Coordonnées à imprimer pour une boutique : les siennes si elle a une adresse, sinon celles de l'instance.
     * Téléphone et email : ceux de la boutique, sinon ceux de l'instance.
     *
     * @return array{nom: string, activite: ?string, boutique: ?string, adresse: ?string, ville: ?string, telephone: ?string, email: ?string, siteWeb: ?string, mentions: string}
     */
    public function coordonnees(?Boutique $boutique = null): array
    {
        $p = $this->parametres();
        $source = $boutique && $boutique->hasAdresse() ? $boutique : $p;

        return [
            'nom' => $p->getNomAffiche(),
            'activite' => $p->getActivite(),
            'boutique' => $boutique?->getNom(),
            'adresse' => $source->getAdresse(),
            'ville' => trim(($source->getCodePostal() ?? '') . ' ' . ($source->getVille() ?? '')) ?: null,
            'telephone' => $boutique?->getTelephone() ?? $p->getTelephone(),
            'email' => $boutique?->getEmail() ?? $p->getEmail(),
            'siteWeb' => $p->getSiteWeb(),
            'mentions' => $p->getMentionsLegales(),
        ];
    }

    public function cheminLogo(): ?string
    {
        $fichier = $this->parametres()->getLogo();
        $chemin = $fichier ? $this->dossierLogo . '/' . basename($fichier) : null;
        return $chemin && is_file($chemin) ? $chemin : null;
    }

    public function hasLogo(): bool { return $this->cheminLogo() !== null; }

    /** Logo intégré en data URI, pour les PDF (Gotenberg ne peut pas appeler l'application) */
    public function logoDataUri(): ?string
    {
        $chemin = $this->cheminLogo();
        if (!$chemin) {
            return null;
        }
        $mime = array_search(pathinfo($chemin, PATHINFO_EXTENSION), self::FORMATS_LOGO, true) ?: 'image/png';
        return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($chemin));
    }

    /** Remplace le logo (fichier déjà vérifié : type image accepté) */
    public function changerLogo(string $cheminTemporaire, string $mime): void
    {
        $this->supprimerLogo();
        if (!is_dir($this->dossierLogo)) {
            mkdir($this->dossierLogo, 0775, true);
        }
        // Nom changeant à chaque envoi : le navigateur ne garde pas l'ancien logo en cache
        $nom = 'logo-' . bin2hex(random_bytes(4)) . '.' . self::FORMATS_LOGO[$mime];
        if (!move_uploaded_file($cheminTemporaire, $this->dossierLogo . '/' . $nom) && !rename($cheminTemporaire, $this->dossierLogo . '/' . $nom)) {
            throw new \RuntimeException('Impossible d\'enregistrer le logo.');
        }
        $this->parametres()->setLogo($nom);
    }

    public function supprimerLogo(): void
    {
        if ($chemin = $this->cheminLogo()) {
            @unlink($chemin);
        }
        $this->parametres()->setLogo(null);
    }
}
