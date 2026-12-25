<?php

namespace App\Service;

use App\Entity\Client;
use App\Entity\Commande;
use App\Repository\ClientRepository;
use Doctrine\ORM\EntityManagerInterface;

/** Rattachement des commandes à leur fiche client */
class ClientService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClientRepository $repo,
    ) {
    }

    /**
     * Client de la commande saisie :
     *  - choisi dans la liste : sa fiche prend ce qui a été saisi (le formulaire était prérempli avec elle,
     *    on peut donc y corriger le nom, changer le téléphone ou effacer l'email) ;
     *  - sinon, un client existant de même nom et même téléphone : sa fiche n'est pas modifiée,
     *    sauf l'email s'il a été saisi (les champs n'étaient pas préremplis : vides ≠ « à effacer ») ;
     *  - sinon un nouveau client.
     * Ne fait pas le flush.
     */
    public function rattacher(Commande $commande, ?int $clientId, string $nom, string $telephone, ?string $email): Client
    {
        $choisi = $clientId ? $this->repo->find($clientId) : null;
        $client = $choisi ?? $this->repo->trouverPourCommande($nom, $telephone);
        $nouveau = $client === null;
        if ($nouveau) {
            $client = new Client();
            $this->em->persist($client);
        }
        $emailOk = $email !== null && Client::emailValide($email);

        if ($choisi || $nouveau) {
            $client->setNom($nom);
            // « 0000000000 » (pas de numéro) n'efface pas le numéro connu du client
            if (Client::normaliserTelephone($telephone) !== null || $nouveau) {
                $client->setTelephone($telephone);
            }
            if ($emailOk) {
                $client->setEmail($email);
            }
        } elseif ($emailOk && trim($email) !== '') {
            $client->setEmail($email);
        }

        $commande->setClient($client);
        return $client;
    }

    /**
     * Crée ou retrouve le client de chaque commande qui n'en a pas encore (commandes saisies avant
     * la gestion des clients, ou restaurées d'une ancienne sauvegarde). Sans effet si tout est rattaché.
     *
     * @return array{commandes: int, clientsCrees: int}
     */
    public function rattacherCommandesOrphelines(): array
    {
        $commandes = $this->em->getRepository(Commande::class)->createQueryBuilder('c')
            ->where('c.client IS NULL')
            ->orderBy('c.dateCreation', 'ASC')->addOrderBy('c.id', 'ASC')
            ->getQuery()->getResult();

        // Clients déjà connus, indexés comme trouverPourCommande : téléphone + nom, ou nom seul sans téléphone
        $index = [];
        foreach ($this->repo->findAll() as $c) {
            $index[($c->getTelephone() ?? '') . '|' . Client::normaliserNom($c->getNom())] ??= $c;
        }

        $crees = 0;
        foreach ($commandes as $commande) {
            $nom = trim($commande->getNomClient());
            if ($nom === '') {
                continue;
            }
            $cle = (Client::normaliserTelephone($commande->getTelephone()) ?? '') . '|' . Client::normaliserNom($nom);
            $client = $index[$cle] ?? null;
            if ($client === null) {
                $client = (new Client())
                    ->setNom($nom)
                    ->setTelephone($commande->getTelephone())
                    ->setCreatedAt($commande->getDateCreation());
                $this->em->persist($client);
                $index[$cle] = $client;
                $crees++;
            } else {
                $client->setNom($nom);   // orthographe de la commande la plus récente
            }
            $commande->setClient($client);
        }
        $this->em->flush();

        return ['commandes' => count($commandes), 'clientsCrees' => $crees];
    }

    /**
     * Fusionne deux fiches du même client : les commandes de $doublon passent sur $client,
     * qui récupère aussi le téléphone, l'email et la note qui lui manquent ; $doublon est supprimé.
     */
    public function fusionner(Client $client, Client $doublon): int
    {
        if ($client === $doublon) {
            return 0;
        }
        $n = 0;
        foreach ($doublon->getCommandes()->toArray() as $commande) {
            $commande->setClient($client);
            $n++;
        }
        if ($client->getTelephone() === null) {
            $client->setTelephone($doublon->getTelephone());
        }
        if ($client->getEmail() === null) {
            $client->setEmail($doublon->getEmail());
        }
        if ($doublon->getCommentaire() !== null) {
            $client->setCommentaire(trim(($client->getCommentaire() ?? '') . "\n" . $doublon->getCommentaire()));
        }
        if ($doublon->getCreatedAt() < $client->getCreatedAt()) {
            $client->setCreatedAt($doublon->getCreatedAt());
        }
        $this->em->remove($doublon);
        $this->em->flush();
        return $n;
    }
}
