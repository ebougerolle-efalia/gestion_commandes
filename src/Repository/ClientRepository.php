<?php

namespace App\Repository;

use App\Entity\Client;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Client>
 */
class ClientRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Client::class);
    }

    /**
     * Liste des clients avec le nombre de commandes et la dernière commande (liste et recherche à la saisie).
     *
     * @return list<array{id: int, nom: string, telephone: ?string, email: ?string, commentaire: ?string, nbCommandes: int, derniere: ?string, derniereCarte: ?string}>
     */
    public function listeAvecCommandes(): array
    {
        $rows = $this->getEntityManager()->getConnection()->executeQuery(
            "SELECT cl.id, cl.nom, cl.telephone, cl.email, cl.commentaire,
                    COUNT(c.id) AS nb_commandes,
                    MAX(COALESCE(c.date_retrait, substr(c.date_creation, 1, 10))) AS derniere,
                    (SELECT ca.nom FROM commandes c2 JOIN cartes ca ON ca.id = c2.carte_id
                      WHERE c2.client_id = cl.id ORDER BY c2.date_creation DESC LIMIT 1) AS derniere_carte
             FROM clients cl
             LEFT JOIN commandes c ON c.client_id = cl.id
             GROUP BY cl.id
             ORDER BY cl.nom COLLATE NOCASE"
        )->fetchAllAssociative();

        return array_map(fn ($r) => [
            'id' => (int) $r['id'],
            'nom' => $r['nom'],
            'telephone' => $r['telephone'],
            'email' => $r['email'],
            'commentaire' => $r['commentaire'],
            'nbCommandes' => (int) $r['nb_commandes'],
            'derniere' => $r['derniere'],
            'derniereCarte' => $r['derniere_carte'],
        ], $rows);
    }

    /**
     * Client existant pour ce nom et ce téléphone : même téléphone et même nom,
     * ou, sans téléphone exploitable, même nom et pas de téléphone.
     */
    public function trouverPourCommande(string $nom, ?string $telephone): ?Client
    {
        $cle = Client::normaliserNom($nom);
        if ($cle === '') {
            return null;
        }
        $tel = Client::normaliserTelephone($telephone);
        $candidats = $tel !== null
            ? $this->findBy(['telephone' => $tel], ['id' => 'ASC'])
            : $this->createQueryBuilder('c')->where('c.telephone IS NULL')->orderBy('c.id')->getQuery()->getResult();

        foreach ($candidats as $c) {
            if (Client::normaliserNom($c->getNom()) === $cle) {
                return $c;
            }
        }
        return null;
    }
}
