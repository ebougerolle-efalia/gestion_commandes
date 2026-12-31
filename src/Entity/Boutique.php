<?php

namespace App\Entity;

use App\Repository\BoutiqueRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Point de vente de l'entreprise. Chaque commande est prise dans une boutique.
 * Coordonnées facultatives : vides, ce sont celles des paramètres de l'instance qui s'appliquent.
 */
#[ORM\Entity(repositoryClass: BoutiqueRepository::class)]
#[ORM\Table(name: 'boutiques')]
class Boutique
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $nom = '';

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

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $ordre = 0;

    /** Une boutique inactive n'est plus proposée, mais garde ses commandes */
    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $actif = true;

    public function getId(): ?int { return $this->id; }
    public function getNom(): string { return $this->nom; }
    public function setNom(string $v): self { $this->nom = trim($v); return $this; }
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
    public function getOrdre(): int { return $this->ordre; }
    public function setOrdre(int $v): self { $this->ordre = $v; return $this; }
    public function isActif(): bool { return $this->actif; }
    public function setActif(bool $v): self { $this->actif = $v; return $this; }

    /** La boutique a-t-elle sa propre adresse (sinon celle de l'instance) */
    public function hasAdresse(): bool { return $this->adresse !== null || $this->ville !== null; }

    public function __toString(): string { return $this->nom; }

    private static function vide(?string $v): ?string
    {
        $v = $v !== null ? trim($v) : null;
        return $v === '' ? null : $v;
    }
}
