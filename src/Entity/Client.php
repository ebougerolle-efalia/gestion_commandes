<?php

namespace App\Entity;

use App\Repository\ClientRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Client du magasin, commun à toutes les cartes.
 * Chaque commande garde sa propre copie du nom et du téléphone (étiquettes, bons, historique) ;
 * la fiche client est la référence pour les commandes suivantes.
 */
#[ORM\Entity(repositoryClass: ClientRepository::class)]
#[ORM\Table(name: 'clients')]
#[ORM\Index(name: 'idx_client_telephone', columns: ['telephone'])]
class Client
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $nom = '';

    /** Chiffres seuls, ou null si inconnu (les « 0000000000 » saisis faute de numéro ne sont pas gardés) */
    #[ORM\Column(length: 50, nullable: true)]
    private ?string $telephone = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email = null;

    /** Note interne : allergies, habitudes… */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $commentaire = null;

    #[ORM\Column(type: 'datetime')]
    private \DateTimeInterface $createdAt;

    /** @var Collection<int, Commande> */
    #[ORM\OneToMany(targetEntity: Commande::class, mappedBy: 'client')]
    #[ORM\OrderBy(['dateCreation' => 'DESC'])]
    private Collection $commandes;

    public function __construct()
    {
        $this->createdAt = new \DateTime();
        $this->commandes = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }

    public function getNom(): string { return $this->nom; }
    public function setNom(string $v): self { $this->nom = trim($v); return $this; }

    public function getTelephone(): ?string { return $this->telephone; }
    public function setTelephone(?string $v): self { $this->telephone = self::normaliserTelephone($v); return $this; }

    /** Téléphone affichable : 06 12 34 56 78 */
    public function getTelephoneAffiche(): ?string
    {
        if ($this->telephone === null) {
            return null;
        }
        return strlen($this->telephone) === 10 ? trim(chunk_split($this->telephone, 2, ' ')) : $this->telephone;
    }

    public function getEmail(): ?string { return $this->email; }
    public function setEmail(?string $v): self
    {
        $v = $v !== null ? mb_strtolower(trim($v)) : null;
        $this->email = $v !== '' ? $v : null;
        return $this;
    }

    public function getCommentaire(): ?string { return $this->commentaire; }
    public function setCommentaire(?string $v): self
    {
        $v = $v !== null ? trim($v) : null;
        $this->commentaire = $v !== '' ? $v : null;
        return $this;
    }

    public function getCreatedAt(): \DateTimeInterface { return $this->createdAt; }
    public function setCreatedAt(\DateTimeInterface $v): self { $this->createdAt = $v; return $this; }

    /** @return Collection<int, Commande> */
    public function getCommandes(): Collection { return $this->commandes; }

    /**
     * Chiffres du téléphone, ou null s'il n'est pas exploitable : trop court,
     * ou un même chiffre répété (« 0000000000 » saisi faute de numéro).
     */
    public static function normaliserTelephone(?string $tel): ?string
    {
        $chiffres = preg_replace('/\D/', '', (string) $tel);
        if (str_starts_with($chiffres, '33') && strlen($chiffres) === 11) {
            $chiffres = '0' . substr($chiffres, 2);   // +33 6 12… → 06 12…
        }
        if (strlen($chiffres) < 6 || count(array_unique(str_split($chiffres))) === 1) {
            return null;
        }
        return $chiffres;
    }

    /** Nom comparable : minuscules, sans accents ni espaces multiples (« Dupont  Hélène » = « dupont helene ») */
    public static function normaliserNom(?string $nom): string
    {
        $nom = mb_strtolower(trim((string) $nom));
        $nom = \Normalizer::normalize($nom, \Normalizer::FORM_D) ?: $nom;
        $nom = preg_replace('/\p{Mn}/u', '', $nom);
        return preg_replace('/\s+/', ' ', $nom);
    }

    public static function emailValide(?string $email): bool
    {
        $email = trim((string) $email);
        return $email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
