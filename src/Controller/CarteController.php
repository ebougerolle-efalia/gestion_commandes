<?php

namespace App\Controller;

use App\Entity\Carte;
use App\Entity\Categorie;
use App\Repository\BoutiqueRepository;
use App\Repository\CarteRepository;
use App\Service\CarteService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/carte')]
class CarteController extends AbstractController
{
    #[Route('/', name: 'app_carte_index')]
    public function index(CarteRepository $repo, BoutiqueRepository $boutiqueRepo): Response
    {
        return $this->render('carte/index.html.twig', [
            'cartes' => $repo->findAllOrdered(),
            'boutiques' => $boutiqueRepo->findAllOrdered(),
        ]);
    }

    #[Route('/creer', name: 'app_carte_creer', methods: ['POST'])]
    public function creer(Request $request, EntityManagerInterface $em): Response
    {
        $nom = trim($request->request->get('nom', ''));
        if ($nom === '') {
            $this->addFlash('danger', 'Nom requis.');
            return $this->redirectToRoute('app_carte_index');
        }

        $carte = new Carte();
        $carte->setNom($nom);

        // Créer une catégorie par défaut
        $cat = new Categorie();
        $cat->setNom('Divers');
        $cat->setOrdre(0);
        $cat->setCarte($carte);

        $em->persist($carte);
        $em->persist($cat);
        $em->flush();

        $this->addFlash('success', sprintf('Carte "%s" créée.', $nom));

        return $this->redirectToRoute('app_commande_index', ['carteId' => $carte->getId()]);
    }

    #[Route('/importer', name: 'app_carte_importer', methods: ['POST'])]
    public function importer(Request $request, CarteService $service): Response
    {
        $file = $request->files->get('fichier');
        if (!$file || !$file->isValid()) {
            $this->addFlash('danger', 'Fichier manquant ou invalide.');
            return $this->redirectToRoute('app_carte_index');
        }

        $data = json_decode((string) file_get_contents($file->getPathname()), true);
        if (!is_array($data)) {
            $this->addFlash('danger', 'Le fichier n\'est pas un JSON valide.');
            return $this->redirectToRoute('app_carte_index');
        }

        try {
            $carte = $service->importer($data, trim($request->request->get('nom', '')) ?: null);
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Import impossible : ' . $e->getMessage());
            return $this->redirectToRoute('app_carte_index');
        }

        $this->addFlash('success', sprintf(
            'Carte "%s" importée (%d catégories, %d produits).',
            $carte->getNom(), $carte->getCategories()->count(), $carte->getProduits()->count()
        ));

        return $this->redirectToRoute('app_produit_index', ['carteId' => $carte->getId()]);
    }

    /** Boutiques où la carte est proposée (aucune cochée = toutes) */
    #[Route('/{id}/boutiques', name: 'app_carte_boutiques', methods: ['POST'])]
    public function boutiques(Carte $carte, Request $request, BoutiqueRepository $boutiqueRepo, EntityManagerInterface $em): Response
    {
        $ids = array_map('intval', $request->request->all('boutiques'));
        $carte->setBoutiques($ids ? $boutiqueRepo->findBy(['id' => $ids]) : []);
        $em->flush();

        $this->addFlash('success', $carte->getBoutiques()->isEmpty()
            ? sprintf('Carte "%s" proposée dans toutes les boutiques.', $carte->getNom())
            : sprintf('Carte "%s" proposée à : %s.', $carte->getNom(), implode(', ', $carte->getBoutiques()->map(fn ($b) => $b->getNom())->toArray())));

        return $this->redirectToRoute('app_carte_index');
    }

    #[Route('/{id}/renommer', name: 'app_carte_renommer', methods: ['POST'])]
    public function renommer(Carte $carte, Request $request, EntityManagerInterface $em): Response
    {
        $nom = trim($request->request->get('nom', ''));
        if ($nom === '') {
            $this->addFlash('danger', 'Nom requis.');
            return $this->redirectToRoute('app_carte_index');
        }

        $carte->setNom($nom);

        // Les commandes gardent leur numéro (déjà imprimé sur les fiches et étiquettes,
        // communiqué aux clients). Les nouvelles prendront le nouveau préfixe.
        $em->flush();
        $this->addFlash('success', sprintf('Carte renommée en "%s". Les numéros des commandes existantes sont conservés.', $nom));

        return $this->redirectToRoute('app_carte_index');
    }

    #[Route('/{id}/dupliquer', name: 'app_carte_dupliquer', methods: ['POST'])]
    public function dupliquer(Carte $carte, Request $request, CarteService $service): Response
    {
        $nom = trim($request->request->get('nom', ''));
        if ($nom === '') {
            $this->addFlash('danger', 'Nom requis.');
            return $this->redirectToRoute('app_carte_index');
        }

        try {
            $nouvelle = $service->dupliquer($carte, $nom);
            $this->addFlash('success', sprintf(
                'Carte "%s" dupliquée vers "%s" (%d catégories, %d produits).',
                $carte->getNom(), $nom,
                $nouvelle->getCategories()->count(),
                $nouvelle->getProduits()->count()
            ));
        } catch (\Throwable $e) {
            $this->addFlash('danger', 'Erreur : ' . $e->getMessage());
        }

        return $this->redirectToRoute('app_carte_index');
    }

    #[Route('/{id}/supprimer', name: 'app_carte_supprimer', methods: ['POST'])]
    public function supprimer(Carte $carte, EntityManagerInterface $em, CarteRepository $repo): Response
    {
        if (count($repo->findAll()) <= 1) {
            $this->addFlash('danger', 'Impossible de supprimer la dernière carte.');
            return $this->redirectToRoute('app_carte_index');
        }

        $nom = $carte->getNom();
        $em->remove($carte);
        $em->flush();

        $this->addFlash('success', sprintf('Carte "%s" supprimée.', $nom));

        return $this->redirectToRoute('app_carte_index');
    }
}
