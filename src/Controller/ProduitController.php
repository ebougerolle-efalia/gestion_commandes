<?php

namespace App\Controller;

use App\Entity\Carte;
use App\Entity\Produit;
use App\Repository\CarteRepository;
use App\Repository\CategorieRepository;
use App\Repository\ComposantRepository;
use App\Repository\LigneCommandeRepository;
use App\Repository\ProduitRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class ProduitController extends AbstractController
{
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/produits/{carteId}', name: 'app_produit_index')]
    public function index(
        int $carteId,
        CarteRepository $carteRepo,
        ProduitRepository $produitRepo,
        CategorieRepository $catRepo,
        ComposantRepository $composants
    ): Response {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException();
        }

        return $this->render('produit/index.html.twig', [
            'carte' => $carte,
            'cartes' => $carteRepo->findAllOrdered(),
            'categories' => $catRepo->findByCarte($carte),
            'produits' => $produitRepo->findByCarte($carte),
            'menus' => $composants->parCode($carte->getId()),
        ]);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/produits/{carteId}/ajouter', name: 'app_produit_add', methods: ['POST'])]
    public function add(int $carteId, Request $request, CarteRepository $carteRepo, CategorieRepository $catRepo, ProduitRepository $repo, ComposantRepository $composants, EntityManagerInterface $em): Response
    {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException();
        }

        $produit = new Produit();
        $produit->setNom($request->request->get('nom', ''));
        $produit->setPrix((float) $request->request->get('prix', 0));
        $produit->setUnite($request->request->get('unite', 'pièce'));
        $produit->setAPeser($request->request->getBoolean('a_peser'));
        $produit->setCommandeAuPoids($produit->isAPeser() && $request->request->getBoolean('commande_au_poids'));
        $produit->setCarte($carte);
        $produit->generateCode();

        $catId = $request->request->get('categorie_id');
        if ($catId) {
            $cat = $catRepo->find($catId);
            if ($cat) {
                $produit->setCategorie($cat);
            }
        }

        $this->definirComposition($produit, $request, $repo, $composants);

        $em->persist($produit);
        $em->flush();

        $this->addFlash('success', sprintf('Produit "%s" ajouté.', $produit->getNom()));

        return $this->redirectToRoute('app_produit_index', ['carteId' => $carteId]);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/produits/{carteId}/modifier/{id}', name: 'app_produit_edit', methods: ['POST'])]
    public function edit(int $carteId, int $id, Request $request, ProduitRepository $repo, CategorieRepository $catRepo, LigneCommandeRepository $ligneRepo, ComposantRepository $composants, EntityManagerInterface $em): Response
    {
        $produit = $repo->find($id);
        if (!$produit) {
            throw $this->createNotFoundException();
        }

        $nouveauNom = trim((string) $request->request->get('nom', '')) ?: $produit->getNom();
        $produit->setNom($nouveauNom);
        $produit->setPrix((float) $request->request->get('prix', $produit->getPrix()));
        $produit->setUnite($request->request->get('unite', $produit->getUnite()));
        $produit->setAPeser($request->request->getBoolean('a_peser'));
        $produit->setCommandeAuPoids($produit->isAPeser() && $request->request->getBoolean('commande_au_poids'));
        $produit->setActif($request->request->getBoolean('actif', true));

        $catId = $request->request->get('categorie_id');
        $produit->setCategorie($catId ? $catRepo->find($catId) : null);
        $this->definirComposition($produit, $request, $repo, $composants);

        $em->flush();
        $ligneRepo->resynchroniserMenu($produit->getCode(), $produit->getCarte()->getId());

        // Les commandes déjà saisies sur cette carte prennent aussi le nouveau nom
        $nbLignes = $ligneRepo->renommerProduit($produit->getCode(), $produit->getCarte()->getId(), $produit->getNom());

        $this->addFlash('success', sprintf('Produit "%s" modifié.', $produit->getNom())
            . ($nbLignes > 0 ? sprintf(' Nom mis à jour sur %d ligne(s) de commande.', $nbLignes) : ''));

        return $this->redirectToRoute('app_produit_index', ['carteId' => $carteId]);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/produits/{carteId}/supprimer/{id}', name: 'app_produit_delete', methods: ['POST'])]
    public function delete(int $carteId, int $id, ProduitRepository $repo, ComposantRepository $composants, LigneCommandeRepository $ligneRepo, EntityManagerInterface $em): Response
    {
        $produit = $repo->find($id);
        if ($produit) {
            $menus = array_map(fn ($c) => $c->getMenu(), $composants->findBy(['produit' => $produit]));
            $composants->retirerDesMenus($produit);
            $em->remove($produit);
            $em->flush();
            foreach ($menus as $menu) {
                $em->refresh($menu);
                $ligneRepo->resynchroniserMenu($menu->getCode(), $menu->getCarte()->getId());
            }
            $this->addFlash('success', sprintf('Produit "%s" supprimé.', $produit->getNom())
                . ($menus ? sprintf(' Il a été retiré de %d menu(s).', count($menus)) : ''));
        }
        return $this->redirectToRoute('app_produit_index', ['carteId' => $carteId]);
    }

    /**
     * Composition d'un menu, envoyée par le formulaire : composants[id du plat] = quantité pour 1 menu,
     * et choix[id du plat] = nom du choix pour un plat au choix.
     * Un menu ne contient que des plats de sa carte, qui ne sont pas eux-mêmes des menus.
     */
    private function definirComposition(Produit $produit, Request $request, ProduitRepository $repo, ComposantRepository $composants): void
    {
        if (!$produit->isAPeser() && !$request->request->has('avec_composition')) {
            return;
        }
        $plats = [];
        $choix = $request->request->all('choix');
        foreach ($produit->isAPeser() ? [] : $request->request->all('composants') as $id => $quantite) {
            $plat = $repo->find((int) $id);
            $quantite = round((float) str_replace(',', '.', (string) $quantite), 3);
            if ($plat && $plat !== $produit && $plat->getCarte() === $produit->getCarte() && !$plat->isMenu() && $quantite > 0) {
                $plats[] = [$plat, $quantite, isset($choix[$id]) ? mb_substr(trim((string) $choix[$id]), 0, 100) ?: 'Au choix' : null];
            }
        }
        if ($plats && $produit->getId() && $composants->nbMenusAvec($produit) > 0) {
            $this->addFlash('warning', sprintf('"%s" fait déjà partie d\'un menu : il ne peut pas être lui-même un menu.', $produit->getNom()));
            $plats = [];
        }
        $produit->definirComposition($plats);
    }

    /** API recherche produits (autocomplétion) */
    #[Route('/api/produits/recherche', name: 'app_api_produit_search', methods: ['GET'])]
    public function search(Request $request, CarteRepository $carteRepo, ProduitRepository $produitRepo): JsonResponse
    {
        $q = $request->query->get('q', '');
        $carteId = $request->query->getInt('carteId');

        if (strlen($q) < 1 || !$carteId) {
            return new JsonResponse([]);
        }

        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            return new JsonResponse([]);
        }

        $results = $produitRepo->search($carte, $q);

        return new JsonResponse($results);
    }
}
