<?php

namespace App\Controller;

use App\Entity\Client;
use App\Repository\ClientRepository;
use App\Service\CarteCourante;
use App\Service\ClientService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Fichier clients, commun à toutes les cartes. Consultation et modification : tous les comptes ; suppression et fusion : admin. */
#[Route('/clients')]
class ClientController extends AbstractController
{
    #[Route('', name: 'app_client_index')]
    public function index(ClientRepository $repo): Response
    {
        return $this->render('client/index.html.twig', [
            'clients' => $repo->listeAvecCommandes(),
        ]);
    }

    #[Route('/ajouter', name: 'app_client_add', methods: ['POST'])]
    public function add(Request $request, ClientRepository $repo, EntityManagerInterface $em): Response
    {
        $client = new Client();
        if (!$this->remplir($client, $request)) {
            return $this->redirectToRoute('app_client_index');
        }
        $existant = $repo->trouverPourCommande($client->getNom(), $client->getTelephone());
        if ($existant) {
            $this->addFlash('warning', sprintf('Le client « %s » existe déjà avec ce téléphone.', $existant->getNom()));
            return $this->redirectToRoute('app_client_show', ['id' => $existant->getId()]);
        }
        $em->persist($client);
        $em->flush();
        $this->addFlash('success', sprintf('Client « %s » ajouté.', $client->getNom()));

        return $this->redirectToRoute('app_client_show', ['id' => $client->getId()]);
    }

    #[Route('/{id}', name: 'app_client_show', requirements: ['id' => '\d+'])]
    public function show(int $id, ClientRepository $repo, CarteCourante $carteCourante): Response
    {
        $client = $repo->find($id) ?? throw $this->createNotFoundException('Client non trouvé');
        $commandes = $client->getCommandes()->toArray();

        return $this->render('client/show.html.twig', [
            'client' => $client,
            'commandes' => $commandes,
            'totalCommandes' => array_sum(array_map(fn ($c) => $c->getTotal(), $commandes)),
            'carteSaisie' => $carteCourante->get(),
            // Pour « fusionner avec » : les autres fiches, celles au nom proche d'abord
            'autresClients' => $this->isGranted('ROLE_ADMIN') ? $this->autresClients($repo, $client) : [],
        ]);
    }

    #[Route('/{id}/modifier', name: 'app_client_edit', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function edit(int $id, Request $request, ClientRepository $repo, EntityManagerInterface $em): Response
    {
        $client = $repo->find($id) ?? throw $this->createNotFoundException('Client non trouvé');
        if ($this->remplir($client, $request)) {
            $em->flush();
            $this->addFlash('success', 'Fiche client enregistrée.');
        }
        return $this->redirectToRoute('app_client_show', ['id' => $id]);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/{id}/fusionner', name: 'app_client_merge', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function merge(int $id, Request $request, ClientRepository $repo, ClientService $service): Response
    {
        $client = $repo->find($id) ?? throw $this->createNotFoundException('Client non trouvé');
        $doublonId = (int) $request->request->get('doublon_id', '');   // (int) : getInt() rejette (400) le choix vide
        $doublon = $doublonId ? $repo->find($doublonId) : null;
        if (!$doublon || $doublon === $client) {
            $this->addFlash('danger', 'Choisissez la fiche à fusionner.');
            return $this->redirectToRoute('app_client_show', ['id' => $id]);
        }
        $nomDoublon = $doublon->getNom();
        $n = $service->fusionner($client, $doublon);
        $this->addFlash('success', sprintf('Fiche « %s » fusionnée : %d commande%s rattachée%s à %s.', $nomDoublon, $n, $n > 1 ? 's' : '', $n > 1 ? 's' : '', $client->getNom()));

        return $this->redirectToRoute('app_client_show', ['id' => $id]);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/{id}/supprimer', name: 'app_client_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(int $id, ClientRepository $repo, EntityManagerInterface $em): Response
    {
        $client = $repo->find($id) ?? throw $this->createNotFoundException('Client non trouvé');
        $nb = $client->getCommandes()->count();
        foreach ($client->getCommandes() as $commande) {
            $commande->setClient(null);   // les commandes restent, avec leur copie du nom et du téléphone
        }
        $em->remove($client);
        $em->flush();
        $this->addFlash('success', sprintf('Client « %s » supprimé%s.', $client->getNom(), $nb ? sprintf(' (ses %d commande%s sont conservées)', $nb, $nb > 1 ? 's' : '') : ''));

        return $this->redirectToRoute('app_client_index');
    }

    /** Remplit la fiche depuis le formulaire ; false (avec un message) si la saisie est invalide */
    private function remplir(Client $client, Request $request): bool
    {
        $nom = trim((string) $request->request->get('nom', ''));
        $email = trim((string) $request->request->get('email', ''));
        if ($nom === '') {
            $this->addFlash('danger', 'Le nom du client est obligatoire.');
            return false;
        }
        if (!Client::emailValide($email)) {
            $this->addFlash('danger', sprintf('Adresse email « %s » invalide.', $email));
            return false;
        }
        $client->setNom($nom)
            ->setTelephone((string) $request->request->get('telephone', ''))
            ->setEmail($email)
            ->setCommentaire((string) $request->request->get('commentaire', ''));
        return true;
    }

    /** @return list<array{id: int, nom: string, telephone: ?string, nbCommandes: int}> */
    private function autresClients(ClientRepository $repo, Client $client): array
    {
        $cle = Client::normaliserNom($client->getNom());
        $premierMot = explode(' ', $cle)[0];
        $autres = array_values(array_filter($repo->listeAvecCommandes(), fn ($c) => $c['id'] !== $client->getId()));
        usort($autres, function ($a, $b) use ($premierMot, $client) {
            $score = fn ($c) => (str_contains(Client::normaliserNom($c['nom']), $premierMot) ? 0 : 2)
                - (($client->getTelephone() !== null && $c['telephone'] === $client->getTelephone()) ? 1 : 0);
            return [$score($a), $a['nom']] <=> [$score($b), $b['nom']];
        });
        return $autres;
    }
}
