<?php

namespace App\Controller;

use App\Service\Etablissement;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class ParametresController extends AbstractController
{
    private const TAILLE_MAX_LOGO = 2 * 1024 * 1024;

    /** Informations de l'entreprise : nom, coordonnées, mentions légales, logo */
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/admin/parametres', name: 'app_parametres')]
    public function index(Request $request, Etablissement $etablissement): Response
    {
        $p = $etablissement->parametres();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('parametres', (string) $request->request->get('_token'))) {
                $this->addFlash('danger', 'Formulaire expiré, recommencez.');
                return $this->redirectToRoute('app_parametres');
            }
            $f = $request->request;
            $p->setNomCommercial($f->get('nom_commercial'))
                ->setActivite($f->get('activite'))
                ->setRaisonSociale($f->get('raison_sociale'))
                ->setAdresse($f->get('adresse'))
                ->setCodePostal($f->get('code_postal'))
                ->setVille($f->get('ville'))
                ->setTelephone($f->get('telephone'))
                ->setEmail($f->get('email'))
                ->setSiteWeb($f->get('site_web'))
                ->setSiret($f->get('siret'))
                ->setTvaIntracom($f->get('tva_intracom'))
                ->setCodeNaf($f->get('code_naf'))
                ->setPiedEditions($f->get('pied_editions'));

            if ($f->getBoolean('supprimer_logo')) {
                $etablissement->supprimerLogo();
            }
            $logo = $request->files->get('logo');
            if ($logo) {
                $mime = $logo->isValid() ? (string) $logo->getMimeType() : '';
                if (!isset(Etablissement::FORMATS_LOGO[$mime])) {
                    $this->addFlash('danger', 'Logo refusé : image PNG, JPEG, WebP ou SVG attendue.');
                } elseif ($logo->getSize() > self::TAILLE_MAX_LOGO) {
                    $this->addFlash('danger', 'Logo refusé : 2 Mo maximum.');
                } else {
                    $etablissement->changerLogo($logo->getPathname(), $mime);
                }
            }

            $etablissement->enregistrer();
            $this->addFlash('success', 'Paramètres enregistrés.');
            return $this->redirectToRoute('app_parametres');
        }

        return $this->render('parametres/index.html.twig', ['p' => $p]);
    }

    /** Logo de l'entreprise (aussi affiché sur la page de connexion) */
    #[Route('/logo', name: 'app_logo')]
    public function logo(Etablissement $etablissement): Response
    {
        $chemin = $etablissement->cheminLogo() ?? throw $this->createNotFoundException();
        $response = new BinaryFileResponse($chemin);
        $response->headers->set('Content-Type', array_search(pathinfo($chemin, PATHINFO_EXTENSION), Etablissement::FORMATS_LOGO, true) ?: 'image/png');
        // SVG : pas de script exécuté depuis le logo
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'");
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setPublic();
        $response->setMaxAge(86400);
        return $response;
    }
}
