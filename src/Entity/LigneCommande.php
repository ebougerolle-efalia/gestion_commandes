<?php

namespace App\Entity;

use App\Repository\LigneCommandeRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: LigneCommandeRepository::class)]
#[ORM\Table(name: 'lignes_commande')]
class LigneCommande
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Commande::class, inversedBy: 'lignes')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Commande $commande = null;

    #[ORM\Column(length: 100)]
    private string $produitCode;

    #[ORM\Column(length: 255)]
    private string $produitNom;

    #[ORM\Column(type: 'float')]
    private float $quantite;

    #[ORM\Column(type: 'float')]
    private float $prixUnitaire;

    #[ORM\Column(length: 20, options: ['default' => 'pièce'])]
    private string $unite = 'pièce';

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $aPeser = false;

    #[ORM\Column(type: 'float', options: ['default' => 0])]
    private float $montantPese = 0;

    /** Nombre de parts commandées (produits à peser) — informatif, n'entre pas dans le prix */
    #[ORM\Column(type: 'float', options: ['default' => 0])]
    private float $nombreParts = 0;

    /** Produit à peser commandé au poids (copie du réglage produit à la saisie) */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $commandeAuPoids = false;

    /** Poids demandé par le client, en grammes (produits commandés au poids) — informatif, n'entre pas dans le prix */
    #[ORM\Column(type: 'float', options: ['default' => 0])]
    private float $poidsCommande = 0;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $commentaire = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $produitFait = false;

    /**
     * Menu en cours de production : identifiants des plats déjà faits.
     * Null si rien n'est commencé, ou si tout est fait (produitFait).
     * @var int[]|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $platsFaits = null;

    /**
     * Menu avec des plats au choix : nombre de menus par plat choisi, ex. {12: 8, 13: 6}.
     * @var array<int, float>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $choixPlats = null;

    public function getId(): ?int { return $this->id; }

    public function getCommande(): ?Commande { return $this->commande; }
    public function setCommande(?Commande $c): self { $this->commande = $c; return $this; }

    public function getProduitCode(): string { return $this->produitCode; }
    public function setProduitCode(string $v): self { $this->produitCode = $v; return $this; }

    public function getProduitNom(): string { return $this->produitNom; }
    public function setProduitNom(string $v): self { $this->produitNom = $v; return $this; }

    public function getQuantite(): float { return $this->quantite; }
    public function setQuantite(float $v): self { $this->quantite = $v; return $this; }

    public function getPrixUnitaire(): float { return $this->prixUnitaire; }
    public function setPrixUnitaire(float $v): self { $this->prixUnitaire = $v; return $this; }

    public function getUnite(): string { return $this->unite; }
    public function setUnite(string $v): self { $this->unite = $v; return $this; }

    public function isAPeser(): bool { return $this->aPeser; }
    public function setAPeser(bool $v): self { $this->aPeser = $v; return $this; }

    public function getMontantPese(): float { return $this->montantPese; }
    public function setMontantPese(float $v): self { $this->montantPese = $v; return $this; }

    public function getNombreParts(): float { return $this->nombreParts; }
    public function setNombreParts(float $v): self { $this->nombreParts = $v; return $this; }

    public function isCommandeAuPoids(): bool { return $this->commandeAuPoids; }
    public function setCommandeAuPoids(bool $v): self { $this->commandeAuPoids = $v; return $this; }

    public function getPoidsCommande(): float { return $this->poidsCommande; }
    public function setPoidsCommande(float $v): self { $this->poidsCommande = $v; return $this; }

    public function getCommentaire(): ?string { return $this->commentaire; }
    public function setCommentaire(?string $v): self { $this->commentaire = $v; return $this; }

    public function isProduitFait(): bool { return $this->produitFait; }

    /**
     * Quantité à produire et son unité, comme la page Production (CommandeRepository::getStats) :
     * produits commandés au poids en kg demandés, produits à peser en parts, sinon quantité/unité.
     *
     * @return array{0: float, 1: string}
     */
    public function getQuantiteProduction(): array
    {
        if ($this->aPeser && $this->commandeAuPoids && $this->poidsCommande > 0) {
            return [$this->poidsCommande / 1000, 'kg'];
        }
        if ($this->aPeser && !$this->commandeAuPoids && $this->nombreParts > 0) {
            return [$this->nombreParts, 'parts'];
        }
        return [$this->quantite, $this->aPeser ? 'kg' : $this->unite];
    }
    /** Toute la ligne « Fait » ou « À faire » (pour un menu : tous ses plats) */
    public function setProduitFait(bool $v): self { $this->produitFait = $v; $this->platsFaits = null; return $this; }

    /** @return array<int, float> */
    public function getChoixPlats(): array { return $this->choixPlats ?? []; }
    /** @param array<int|string, mixed> $v identifiant du plat => nombre de menus */
    public function setChoixPlats(array $v): self
    {
        $choix = [];
        foreach ($v as $id => $nb) {
            if ((int) $id > 0 && is_numeric($nb) && $nb > 0) {
                $choix[(int) $id] = (float) $nb;
            }
        }
        $this->choixPlats = $choix ?: null;
        return $this;
    }

    /**
     * Après une modification du menu (quantité, choix) : un plat qui n'y était pas est à faire,
     * les plats déjà faits le restent.
     *
     * @param int[] $avant plats de la ligne avant la modification
     * @param int[] $apres plats de la ligne maintenant
     */
    public function actualiserPlats(array $avant, array $apres): void
    {
        $faits = array_values(array_intersect($this->produitFait ? $avant : $this->platsFaits ?? [], $apres));
        if ($apres && $faits) {
            $this->produitFait = !array_diff($apres, $faits);
            $this->platsFaits = $this->produitFait ? null : $faits;
        } elseif ($apres) {
            $this->setProduitFait(false);
        }
    }

    /** Plat d'un menu déjà fait */
    public function isPlatFait(int $produitId): bool { return $this->produitFait || in_array($produitId, $this->platsFaits ?? [], true); }

    /** Montant total de la ligne */
    public function getMontant(): float
    {
        if ($this->aPeser && $this->montantPese > 0) {
            return $this->montantPese;
        }
        return round($this->quantite * $this->prixUnitaire, 2);
    }

    /** Libellé du montant pour affichage */
    public function getMontantLabel(): string
    {
        if ($this->aPeser && $this->montantPese == 0) {
            return 'À peser';
        }
        return number_format($this->getMontant(), 2, ',', ' ') . ' €';
    }
}
