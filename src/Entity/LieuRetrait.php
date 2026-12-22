<?php

namespace App\Entity;

use App\Repository\LieuRetraitRepository;
use Doctrine\ORM\Mapping as ORM;

/** Lieu où le client retire sa commande (ex. Magasin Saulieu, Marché Beaune). Liste commune à toutes les cartes. */
#[ORM\Entity(repositoryClass: LieuRetraitRepository::class)]
#[ORM\Table(name: 'lieux_retrait')]
class LieuRetrait
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $nom;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $ordre = 0;

    /** Un lieu inactif n'est plus proposé à la saisie, mais reste affiché sur les commandes existantes */
    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $actif = true;

    /** Lieu présélectionné à la saisie d'une nouvelle commande (un seul à la fois) */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $parDefaut = false;

    public function getId(): ?int { return $this->id; }
    public function getNom(): string { return $this->nom; }
    public function setNom(string $nom): self { $this->nom = $nom; return $this; }
    public function getOrdre(): int { return $this->ordre; }
    public function setOrdre(int $ordre): self { $this->ordre = $ordre; return $this; }
    public function isActif(): bool { return $this->actif; }
    public function setActif(bool $v): self { $this->actif = $v; return $this; }
    public function isParDefaut(): bool { return $this->parDefaut; }
    public function setParDefaut(bool $v): self { $this->parDefaut = $v; return $this; }

    public function __toString(): string { return $this->nom; }
}
