<?php

namespace App\Controller;

use App\Entity\LieuRetrait;
use App\Repository\BoutiqueRepository;
use App\Repository\LieuRetraitRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Paramétrage de la liste des lieux de retrait (commune à toutes les cartes) */
#[IsGranted('ROLE_ADMIN')]
#[Route('/lieux-retrait')]
class LieuRetraitController extends AbstractController
{
    #[Route('', name: 'app_lieu_retrait_index')]
    public function index(LieuRetraitRepository $repo, BoutiqueRepository $boutiqueRepo): Response
    {
        return $this->render('lieu_retrait/index.html.twig', [
            'lieux' => $repo->findAllOrdered(),
            'nbCommandes' => $repo->countCommandesParLieu(),
            'boutiques' => $boutiqueRepo->findAllOrdered(),
        ]);
    }

    #[Route('/ajouter', name: 'app_lieu_retrait_add', methods: ['POST'])]
    public function add(Request $request, LieuRetraitRepository $repo, BoutiqueRepository $boutiqueRepo, EntityManagerInterface $em): Response
    {
        $nom = trim((string) $request->request->get('nom', ''));
        if ($nom === '') {
            $this->addFlash('danger', 'Le nom du lieu est obligatoire.');
            return $this->redirectToRoute('app_lieu_retrait_index');
        }

        $lieu = (new LieuRetrait())
            ->setNom($nom)
            ->setBoutique($boutiqueRepo->find((int) $request->request->get('boutique_id', '')))
            ->setOrdre(count($repo->findAll()));
        $em->persist($lieu);
        $em->flush();

        $this->addFlash('success', sprintf('Lieu "%s" ajouté.', $lieu->getNom()));

        return $this->redirectToRoute('app_lieu_retrait_index');
    }

    #[Route('/modifier/{id}', name: 'app_lieu_retrait_edit', methods: ['POST'])]
    public function edit(int $id, Request $request, LieuRetraitRepository $repo, BoutiqueRepository $boutiqueRepo, EntityManagerInterface $em): Response
    {
        $lieu = $repo->find($id);
        if (!$lieu) {
            throw $this->createNotFoundException();
        }

        $nom = trim((string) $request->request->get('nom', ''));
        if ($nom !== '') {
            $lieu->setNom($nom);
        }
        $lieu->setActif($request->request->getBoolean('actif'));
        if ($request->request->has('boutique_id')) {
            $lieu->setBoutique($boutiqueRepo->find((int) $request->request->get('boutique_id', '')));
        }

        // Un seul lieu par défaut, et forcément actif
        $parDefaut = $lieu->isActif() && $request->request->getBoolean('par_defaut');
        if ($parDefaut) {
            foreach ($repo->findAll() as $autre) {
                $autre->setParDefaut(false);
            }
        }
        $lieu->setParDefaut($parDefaut);
        $em->flush();

        $this->addFlash('success', sprintf('Lieu "%s" modifié.', $lieu->getNom()));

        return $this->redirectToRoute('app_lieu_retrait_index');
    }

    #[Route('/supprimer/{id}', name: 'app_lieu_retrait_delete', methods: ['POST'])]
    public function delete(int $id, LieuRetraitRepository $repo, EntityManagerInterface $em): Response
    {
        $lieu = $repo->find($id);
        if ($lieu) {
            // Un lieu déjà utilisé ne se supprime pas : on perdrait l'information sur les commandes.
            $nb = $repo->countCommandesParLieu()[$lieu->getId()] ?? 0;
            if ($nb > 0) {
                $this->addFlash('warning', sprintf(
                    'Le lieu "%s" est utilisé par %d commande(s) : désactivez-le plutôt que de le supprimer.',
                    $lieu->getNom(), $nb
                ));
                return $this->redirectToRoute('app_lieu_retrait_index');
            }

            $em->remove($lieu);
            $em->flush();
            $this->addFlash('success', sprintf('Lieu "%s" supprimé.', $lieu->getNom()));
        }

        return $this->redirectToRoute('app_lieu_retrait_index');
    }

    /** Réordonner (AJAX drag & drop) */
    #[Route('/reorder', name: 'app_lieu_retrait_reorder', methods: ['POST'])]
    public function reorder(Request $request, LieuRetraitRepository $repo, EntityManagerInterface $em): JsonResponse
    {
        $data = json_decode($request->getContent(), true);

        foreach ($data['ordres'] ?? [] as $item) {
            $lieu = $repo->find($item['id'] ?? 0);
            if ($lieu) {
                $lieu->setOrdre((int) $item['ordre']);
            }
        }
        $em->flush();

        return new JsonResponse(['ok' => true]);
    }
}
