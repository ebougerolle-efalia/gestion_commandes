<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Informations de l'entreprise cliente de l'instance (une seule ligne) :
 * nom, coordonnées, mentions légales et logo, affichés dans l'application et sur les éditions.
 * Une boutique peut avoir ses propres coordonnées, qui remplacent alors celles-ci sur ses éditions.
 */
#[ORM\Entity]
#[ORM\Table(name: 'parametres')]
class Parametres
{
    public const NOM_PAR_DEFAUT = 'Gestion des commandes';

    #[ORM\Id]
    #[ORM\Column]
    private int $id = 1;

    /** Nom affiché (menu, connexion, en-tête des éditions), ex. « Pierrick Bougerolle » */
    #[ORM\Column(length: 150, nullable: true)]
    private ?string $nomCommercial = null;

    /** Ex. « Charcutier - Traiteur » */
    #[ORM\Column(length: 150, nullable: true)]
    private ?string $activite = null;

    /** Ex. « SARL Pierrick Bougerolle » (mentions légales) */
    #[ORM\Column(length: 150, nullable: true)]
    private ?string $raisonSociale = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $adresse = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $codePostal = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $ville = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $telephone = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $siteWeb = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $siret = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $tvaIntracom = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $codeNaf = null;

    /** Texte libre en pied des fiches commande (conditions, horaires…) */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $piedEditions = null;

    /** Nom du fichier logo dans var/data/logo/ (null = pas de logo) */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $logo = null;

    public function getId(): int { return $this->id; }

    public function getNomCommercial(): ?string { return $this->nomCommercial; }
    public function setNomCommercial(?string $v): self { $this->nomCommercial = self::vide($v); return $this; }
    public function getActivite(): ?string { return $this->activite; }
    public function setActivite(?string $v): self { $this->activite = self::vide($v); return $this; }
    public function getRaisonSociale(): ?string { return $this->raisonSociale; }
    public function setRaisonSociale(?string $v): self { $this->raisonSociale = self::vide($v); return $this; }
    public function getAdresse(): ?string { return $this->adresse; }
    public function setAdresse(?string $v): self { $this->adresse = self::vide($v); return $this; }
    public function getCodePostal(): ?string { return $this->codePostal; }
    public function setCodePostal(?string $v): self { $this->codePostal = self::vide($v); return $this; }
    public function getVille(): ?string { return $this->ville; }
    public function setVille(?string $v): self { $this->ville = self::vide($v); return $this; }
    public function getTelephone(): ?string { return $this->telephone; }
    public function setTelephone(?string $v): self { $this->telephone = self::vide($v); return $this; }
    public function getEmail(): ?string { return $this->email; }
    public function setEmail(?string $v): self { $this->email = self::vide($v); return $this; }
    public function getSiteWeb(): ?string { return $this->siteWeb; }
    public function setSiteWeb(?string $v): self { $this->siteWeb = self::vide($v); return $this; }
    public function getSiret(): ?string { return $this->siret; }
    public function setSiret(?string $v): self { $this->siret = self::vide($v); return $this; }
    public function getTvaIntracom(): ?string { return $this->tvaIntracom; }
    public function setTvaIntracom(?string $v): self { $this->tvaIntracom = self::vide($v); return $this; }
    public function getCodeNaf(): ?string { return $this->codeNaf; }
    public function setCodeNaf(?string $v): self { $this->codeNaf = self::vide($v); return $this; }
    public function getPiedEditions(): ?string { return $this->piedEditions; }
    public function setPiedEditions(?string $v): self { $this->piedEditions = self::vide($v); return $this; }
    public function getLogo(): ?string { return $this->logo; }
    public function setLogo(?string $v): self { $this->logo = $v; return $this; }

    /** Nom à afficher, jamais vide */
    public function getNomAffiche(): string { return $this->nomCommercial ?? self::NOM_PAR_DEFAUT; }

    /** Ligne des mentions légales : raison sociale, SIRET, TVA, NAF (parties vides omises) */
    public function getMentionsLegales(): string
    {
        return implode(' · ', array_filter([
            $this->raisonSociale,
            $this->siret ? 'SIRET ' . $this->siret : null,
            $this->tvaIntracom ? 'TVA ' . $this->tvaIntracom : null,
            $this->codeNaf ? 'NAF ' . $this->codeNaf : null,
        ]));
    }

    private static function vide(?string $v): ?string
    {
        $v = $v !== null ? trim($v) : null;
        return $v === '' ? null : $v;
    }
}
