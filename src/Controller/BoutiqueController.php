<?php

namespace App\Controller;

use App\Entity\Boutique;
use App\Repository\BoutiqueRepository;
use App\Service\BoutiqueCourante;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class BoutiqueController extends AbstractController
{
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/boutiques', name: 'app_boutique_index')]
    public function index(BoutiqueRepository $repo): Response
    {
        return $this->render('boutique/index.html.twig', [
            'boutiques' => $repo->findAllOrdered(),
            'nbCommandes' => $repo->countCommandesParBoutique(),
        ]);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/boutiques/enregistrer/{id}', name: 'app_boutique_save', methods: ['POST'], defaults: ['id' => 0])]
    public function save(int $id, Request $request, BoutiqueRepository $repo, EntityManagerInterface $em): Response
    {
        $boutique = $id ? ($repo->find($id) ?? throw $this->createNotFoundException()) : new Boutique();
        $f = $request->request;
        $nom = trim((string) $f->get('nom', ''));
        if ($nom === '') {
            $this->addFlash('danger', 'Nom de la boutique requis.');
            return $this->redirectToRoute('app_boutique_index');
        }

        $boutique->setNom($nom)
            ->setAdresse($f->get('adresse'))
            ->setCodePostal($f->get('code_postal'))
            ->setVille($f->get('ville'))
            ->setTelephone($f->get('telephone'))
            ->setEmail($f->get('email'));

        if ($id) {
            $actives = array_filter($repo->findActives(), fn (Boutique $b) => $b !== $boutique);
            if (!$f->has('actif') && $actives === []) {
                $this->addFlash('danger', 'Il faut au moins une boutique active.');
                return $this->redirectToRoute('app_boutique_index');
            }
            $boutique->setActif($f->has('actif'));
        } else {
            $boutique->setOrdre(count($repo->findAll()));
            $em->persist($boutique);
        }
        $em->flush();

        $this->addFlash('success', sprintf('Boutique « %s » %s.', $nom, $id ? 'modifiée' : 'créée'));
        return $this->redirectToRoute('app_boutique_index');
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/boutiques/supprimer/{id}', name: 'app_boutique_delete', methods: ['POST'])]
    public function delete(int $id, BoutiqueRepository $repo, EntityManagerInterface $em): Response
    {
        $boutique = $repo->find($id) ?? throw $this->createNotFoundException();
        if (($repo->countCommandesParBoutique()[$id] ?? 0) > 0) {
            $this->addFlash('danger', sprintf('« %s » a des commandes : désactivez-la plutôt que de la supprimer.', $boutique->getNom()));
            return $this->redirectToRoute('app_boutique_index');
        }
        if (count($repo->findAll()) <= 1) {
            $this->addFlash('danger', 'Impossible de supprimer la dernière boutique.');
            return $this->redirectToRoute('app_boutique_index');
        }
        $em->remove($boutique);
        $em->flush();
        $this->addFlash('success', sprintf('Boutique « %s » supprimée.', $boutique->getNom()));
        return $this->redirectToRoute('app_boutique_index');
    }

    /** Changer de boutique en cours (sélecteur de l'en-tête) ; « toutes » = toutes les boutiques accessibles */
    #[Route('/boutique/choisir/{id}', name: 'app_boutique_choisir', requirements: ['id' => '\d+|toutes'], methods: ['POST'])]
    public function choisir(string $id, Request $request, BoutiqueCourante $courante): Response
    {
        $valide = $id === BoutiqueCourante::TOUTES
            ? $courante->peutChoisirToutes()
            : in_array((int) $id, array_map(fn (Boutique $b) => $b->getId(), $courante->accessibles()), true);
        if (!$valide || !$this->isCsrfTokenValid('choisir_boutique', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        // Retour à la page d'où l'on vient (même site seulement)
        $retour = (string) $request->request->get('retour', '');
        $response = $this->redirect(str_starts_with($retour, '/') && !str_starts_with($retour, '//') ? $retour : $this->generateUrl('app_home'));
        $response->headers->setCookie(
            Cookie::create(BoutiqueCourante::COOKIE, $id)
                ->withExpires(new \DateTimeImmutable('+1 year'))
                ->withPath('/')
                ->withSecure($request->isSecure())
                ->withHttpOnly(true)
                ->withSameSite(Cookie::SAMESITE_LAX)
        );
        return $response;
    }
}
