<?php

namespace App\Entity;

use App\Repository\ComposantRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Plat compris dans un menu : « 1 Menu de Noël = 1 foie gras + 1 chapon + 1 cocotte ».
 * Sert à la production (chaque plat est compté) ; le prix reste celui du menu.
 */
#[ORM\Entity(repositoryClass: ComposantRepository::class)]
#[ORM\Table(name: 'composants')]
#[ORM\UniqueConstraint(name: 'uniq_composant', columns: ['menu_id', 'produit_id'])]
class Composant
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Produit::class, inversedBy: 'composants')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Produit $menu = null;

    #[ORM\ManyToOne(targetEntity: Produit::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Produit $produit = null;

    /** Quantité du plat pour 1 menu, dans l'unité du plat (en parts pour un produit à peser) */
    #[ORM\Column(type: 'float', options: ['default' => 1])]
    private float $quantite = 1;

    /** Plat au choix : nom du choix (« Dessert au choix »), commun aux plats proposés. Null = toujours compris */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $choix = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $ordre = 0;

    public function getId(): ?int { return $this->id; }
    public function getMenu(): ?Produit { return $this->menu; }
    public function setMenu(?Produit $v): self { $this->menu = $v; return $this; }
    public function getProduit(): ?Produit { return $this->produit; }
    public function setProduit(Produit $v): self { $this->produit = $v; return $this; }
    public function getQuantite(): float { return $this->quantite; }
    public function setQuantite(float $v): self { $this->quantite = $v; return $this; }
    public function getChoix(): ?string { return $this->choix; }
    public function setChoix(?string $v): self { $this->choix = $v; return $this; }
    public function getOrdre(): int { return $this->ordre; }
    public function setOrdre(int $v): self { $this->ordre = $v; return $this; }
}
