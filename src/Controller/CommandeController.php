<?php

namespace App\Controller;

use App\Entity\Carte;
use App\Entity\Client;
use App\Entity\Commande;
use App\Entity\LigneCommande;
use App\Repository\CarteRepository;
use App\Repository\ClientRepository;
use App\Repository\CommandeRepository;
use App\Repository\ComposantRepository;
use App\Repository\LieuRetraitRepository;
use App\Repository\ProduitRepository;
use App\Service\BoutiqueCourante;
use App\Service\CarteCourante;
use App\Service\TableauDeBord;
use App\Service\ClientService;
use App\Service\EtiquettesService;
use Doctrine\ORM\EntityManagerInterface;
use Sensiolabs\GotenbergBundle\GotenbergPdfInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class CommandeController extends AbstractController
{
    public function __construct(
        private readonly BoutiqueCourante $boutiques,
        private readonly ComposantRepository $composants,
    ) {
    }

    /** Commande introuvable, ou d'une boutique à laquelle l'utilisateur n'a pas accès : 404 */
    private function visible(?Commande $commande): ?Commande
    {
        return $commande && $this->boutiques->peutVoir($commande) ? $commande : null;
    }

    /** Page d'accueil : tableau de bord du jour (toutes les cartes proposées dans la boutique en cours) */
    #[Route('/', name: 'app_home')]
    public function home(CarteCourante $carteCourante, TableauDeBord $tableau): Response
    {
        // Dernière carte consultée, sinon celle de la dernière commande : cible de « Nouvelle commande »
        $carte = $carteCourante->get();
        if (!$carte) {
            return $this->redirectToRoute('app_carte_index');
        }
        $cartes = $carteCourante->proposees();

        return $this->render('tableau_de_bord/index.html.twig', [
            'carteNouvelle' => $carte,
            'tb' => $tableau->calculer($cartes),
        ]);
    }

    /** Liste des commandes d'une carte */
    #[Route('/commandes/{carteId}', name: 'app_commande_index', requirements: ['carteId' => '\d+'])]
    public function index(
        int $carteId,
        CarteRepository $carteRepo,
        CommandeRepository $cmdRepo,
        EntityManagerInterface $em
    ): Response {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException('Carte non trouvée');
        }

        return $this->render('commande/index.html.twig', [
            'carte' => $carte,
            'cartes' => $carteRepo->findAllOrdered(),
            'commandes' => $cmdRepo->findByCarte($carte),
            'prochainNumero' => $cmdRepo->getProchainNumero($carte),
        ]);
    }

    /** Formulaire nouvelle commande */
    #[Route('/commandes/{carteId}/nouvelle', name: 'app_commande_new')]
    public function new(
        int $carteId,
        CarteRepository $carteRepo,
        CommandeRepository $cmdRepo,
        LieuRetraitRepository $lieuRepo,
        ProduitRepository $produitRepo,
        ClientRepository $clientRepo,
        ClientService $clientService,
        Request $request,
        EntityManagerInterface $em
    ): Response {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException();
        }

        if ($request->isMethod('POST')) {
            return $this->handleSave($carte, null, $request, $cmdRepo, $lieuRepo, $clientService, $em);
        }

        return $this->render('commande/form.html.twig', [
            'carte' => $carte,
            'cartes' => $carteRepo->findAllOrdered(),
            'commande' => null,
            'boutiquesSaisie' => $this->boutiques->pourSaisie($carte),
            'boutiqueParDefaut' => $this->boutiques->parDefautPourSaisie($carte),
            'prochainNumero' => $cmdRepo->getProchainNumero($carte),
            'lieuxRetrait' => $lieuRepo->findActifs(),
            'catalogue' => $produitRepo->catalogue($carte),
            'choixMenus' => $this->composants->choixParCode($carte->getId()),
            'datesRetrait' => array_keys($cmdRepo->getOptionsFiltres($carte)['dates']),
            'clients' => $clientRepo->listeAvecCommandes(),
            // « Nouvelle commande » depuis la fiche d'un client
            'clientPrerempli' => (int) $request->query->get('client', '') ? $clientRepo->find((int) $request->query->get('client')) : null,
        ]);
    }

    /** Modification d'une commande */
    #[Route('/commandes/{carteId}/modifier/{id}', name: 'app_commande_edit')]
    public function edit(
        int $carteId,
        int $id,
        CarteRepository $carteRepo,
        CommandeRepository $cmdRepo,
        LieuRetraitRepository $lieuRepo,
        ProduitRepository $produitRepo,
        ClientRepository $clientRepo,
        ClientService $clientService,
        Request $request,
        EntityManagerInterface $em
    ): Response {
        $carte = $carteRepo->find($carteId);
        $commande = $this->visible($cmdRepo->find($id));
        if (!$carte || !$commande) {
            throw $this->createNotFoundException();
        }

        if ($request->isMethod('POST')) {
            return $this->handleSave($carte, $commande, $request, $cmdRepo, $lieuRepo, $clientService, $em);
        }

        return $this->render('commande/form.html.twig', [
            'carte' => $carte,
            'cartes' => $carteRepo->findAllOrdered(),
            'commande' => $commande,
            'boutiquesSaisie' => $this->boutiques->pourSaisie($carte, $commande),
            'boutiqueParDefaut' => $this->boutiques->parDefautPourSaisie($carte, $commande),
            'prochainNumero' => $commande->getNumero(),
            'lieuxRetrait' => $this->lieuxProposes($lieuRepo, $commande),
            'catalogue' => $produitRepo->catalogue($carte),
            'choixMenus' => $this->composants->choixParCode($carte->getId()),
            'datesRetrait' => array_keys($cmdRepo->getOptionsFiltres($carte)['dates']),
            'clients' => $clientRepo->listeAvecCommandes(),
            'clientPrerempli' => null,
        ]);
    }

    /**
     * Lieux proposés dans le formulaire : les lieux actifs, plus le lieu actuel
     * de la commande s'il a été désactivé depuis (pour ne pas le perdre en modifiant).
     *
     * @return \App\Entity\LieuRetrait[]
     */
    private function lieuxProposes(LieuRetraitRepository $lieuRepo, Commande $commande): array
    {
        $lieux = $lieuRepo->findActifs();
        $actuel = $commande->getLieuRetrait();
        if ($actuel && !in_array($actuel, $lieux, true)) {
            $lieux[] = $actuel;
        }
        return $lieux;
    }

    /** Traitement sauvegarde commande (create ou update) */
    private function handleSave(
        Carte $carte,
        ?Commande $commande,
        Request $request,
        CommandeRepository $cmdRepo,
        LieuRetraitRepository $lieuRepo,
        ClientService $clientService,
        EntityManagerInterface $em
    ): Response {
        $isNew = $commande === null;

        // Boutique : celle choisie dans le formulaire, parmi celles proposées ; sinon la seule possible
        $proposees = $this->boutiques->pourSaisie($carte, $commande);
        $boutiqueId = (int) $request->request->get('boutique_id', '');
        $boutique = null;
        foreach ($proposees as $b) {
            if ($b->getId() === $boutiqueId) {
                $boutique = $b;
            }
        }
        $boutique ??= count($proposees) === 1 ? $proposees[0] : null;
        if ($boutique === null && $this->boutiques->multi()) {
            $this->addFlash('danger', 'Choisissez la boutique de la commande.');
            return $isNew
                ? $this->redirectToRoute('app_commande_new', ['carteId' => $carte->getId()])
                : $this->redirectToRoute('app_commande_edit', ['carteId' => $carte->getId(), 'id' => $commande->getId()]);
        }

        if ($isNew) {
            $commande = new Commande();
            $commande->setCarte($carte);
            $commande->setNumero($cmdRepo->getProchainNumero($carte));
        }
        if ($boutique !== null) {
            $commande->setBoutique($boutique);
        }

        $nomClient = trim((string) $request->request->get('nom_client', ''));
        $telephone = trim((string) $request->request->get('telephone', ''));
        $commande->setNomClient($nomClient);
        $commande->setTelephone($telephone);

        // Fiche client : celle choisie dans la liste, sinon retrouvée (même nom et téléphone) ou créée
        $email = $request->request->has('email') ? trim((string) $request->request->get('email')) : null;
        if ($email !== null && !Client::emailValide($email)) {
            $this->addFlash('warning', sprintf('Adresse email « %s » invalide : elle n\'a pas été enregistrée.', $email));
            $email = null;
        }
        // (int) plutôt que getInt() : getInt() rejette (400) le champ vide d'un nouveau client
        $clientService->rattacher($commande, (int) $request->request->get('client_id', '') ?: null, $nomClient, $telephone, $email);
        $commande->setAcompte((float) $request->request->get('acompte', 0));
        $commande->setCommentaire($request->request->get('commentaire'));
        $commande->setCreneauRetrait($request->request->get('creneau_retrait'));
        // (int) plutôt que getInt() : getInt() rejette (400) la valeur vide de l'option « — »
        $lieuId = (int) $request->request->get('lieu_retrait_id', '');
        $commande->setLieuRetrait($lieuId ? $lieuRepo->find($lieuId) : null);

        // Date vide = pas de date (on peut effacer une date déjà saisie)
        $dateRetrait = trim((string) $request->request->get('date_retrait', ''));
        $date = $dateRetrait !== '' ? \DateTime::createFromFormat('!Y-m-d', $dateRetrait) : null;
        $commande->setDateRetrait($date ?: null);

        // Lignes : on met à jour les lignes existantes (même id) au lieu de tout recréer,
        // pour conserver l'état « Fait » du labo et les pesées faites depuis un autre écran.
        $existantes = [];
        foreach ($commande->getLignes() as $l) {
            $existantes[$l->getId()] = $l;
        }
        $conservees = [];

        $lignesData = json_decode((string) $request->request->get('lignes_json', '[]'), true) ?: [];

        foreach ($lignesData as $ld) {
            $id = (int) ($ld['id'] ?? 0);
            $ligne = $existantes[$id] ?? null;
            if ($ligne !== null && !isset($conservees[$id])) {
                $conservees[$id] = true;
            } else {
                $ligne = new LigneCommande();
                $commande->addLigne($ligne);
            }

            $platsAvant = $ligne->getId() ? array_column($this->composants->pourLigne($ligne), 'id') : [];
            $ligne->setProduitCode($ld['produitCode'] ?? '');
            $ligne->setProduitNom($ld['produitNom'] ?? '');
            $ligne->setPrixUnitaire((float) ($ld['prixUnitaire'] ?? 0));
            $ligne->setUnite($ld['unite'] ?? 'pièce');
            $ligne->setAPeser(!empty($ld['aPeser']));
            $ligne->setNombreParts((float) ($ld['nombreParts'] ?? 0));
            $ligne->setCommandeAuPoids(!empty($ld['aPeser']) && !empty($ld['commandeAuPoids']));
            $ligne->setPoidsCommande((float) ($ld['poidsCommande'] ?? 0));
            $ligne->setCommentaire($ld['commentaire'] ?? null);

            $quantite = (float) ($ld['quantite'] ?? 1);
            $poidsModifie = !isset($ld['quantiteInitiale']) || abs($quantite - (float) $ld['quantiteInitiale']) > 0.0001;
            if (!$ligne->isAPeser() || $ligne->getId() === null || $poidsModifie) {
                $ligne->setQuantite($quantite);
                $ligne->setMontantPese((float) ($ld['montantPese'] ?? 0));
            }
            // Sinon (produit à peser dont le poids n'a pas été touché dans le formulaire) :
            // on garde le poids et le montant en base, éventuellement pesés entre-temps.

            // Menu avec des plats au choix : répartition du client
            if (is_array($ld['choixPlats'] ?? null)) {
                $ligne->setChoixPlats($ld['choixPlats']);
            }
            if ($platsAvant && !$commande->isRetiree()) {
                $ligne->actualiserPlats($platsAvant, array_column($this->composants->pourLigne($ligne), 'id'));
            }
        }

        foreach ($existantes as $id => $l) {
            if (!isset($conservees[$id])) {
                $commande->removeLigne($l);
            }
        }

        $commande->recalculerTotal();

        if ($isNew) {
            $em->persist($commande);
        }
        $em->flush();

        $this->addFlash('success', $isNew
            ? sprintf('Commande %s créée.', $commande->getNumero())
            : sprintf('Commande %s modifiée.', $commande->getNumero())
        );

        return $this->redirectToRoute('app_commande_index', ['carteId' => $carte->getId()]);
    }

    /** Supprimer une commande */
    #[Route('/commandes/{carteId}/supprimer/{id}', name: 'app_commande_delete', methods: ['POST'])]
    public function delete(int $carteId, int $id, CommandeRepository $repo, EntityManagerInterface $em): Response
    {
        $commande = $this->visible($repo->find($id));
        if ($commande) {
            $em->remove($commande);
            $em->flush();
            $this->addFlash('success', sprintf('Commande %s supprimée.', $commande->getNumero()));
        }
        return $this->redirectToRoute('app_commande_index', ['carteId' => $carteId]);
    }

    /** PDF fiche client */
    #[Route('/commandes/{carteId}/pdf/{id}', name: 'app_commande_pdf')]
    public function pdf(int $carteId, int $id, CommandeRepository $repo, GotenbergPdfInterface $gotenberg): Response
    {
        $commande = $this->visible($repo->find($id));
        if (!$commande) {
            throw $this->createNotFoundException();
        }

        return $gotenberg->html()
            ->content('commande/print.html.twig', [
                'commandes' => [$commande],
            ])
            ->paperSize(8.27, 11.69)          // A4 en pouces
            ->margins(0.59, 0.59, 0.59, 0.59) // ~15mm
            ->printBackground(true)
            ->preferCssPageSize(false)
            ->fileName('commande-' . $commande->getNumero())
            ->generate()
            ->stream();
    }

    /** PDF fiches client de toutes les commandes de la carte (une par page) */
    #[Route('/commandes/{carteId}/pdf', name: 'app_commande_pdf_all')]
    public function pdfAll(int $carteId, CarteRepository $carteRepo, CommandeRepository $cmdRepo, GotenbergPdfInterface $gotenberg): Response
    {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException();
        }

        $commandes = $cmdRepo->findByCarte($carte);
        if (count($commandes) === 0) {
            $this->addFlash('warning', 'Aucune commande à imprimer pour cette carte.');
            return $this->redirectToRoute('app_commande_index', ['carteId' => $carte->getId()]);
        }

        return $gotenberg->html()
            ->content('commande/print.html.twig', [
                'commandes' => $commandes,
            ])
            ->paperSize(8.27, 11.69)          // A4 en pouces
            ->margins(0.59, 0.59, 0.59, 0.59) // ~15mm
            ->printBackground(true)
            ->preferCssPageSize(false)
            ->fileName('commandes-' . $carte->getNom())
            ->generate()
            ->stream();
    }

    /** Choix des étiquettes à imprimer : filtres facultatifs par produit, date et lieu de retrait, et tri */
    #[Route('/commandes/{carteId}/etiquettes', name: 'app_commande_etiquettes')]
    public function etiquettes(int $carteId, Request $request, CarteRepository $carteRepo, CommandeRepository $cmdRepo, EtiquettesService $etiquettes): Response
    {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException();
        }

        $commandes = $cmdRepo->findByCarte($carte);
        $criteres = $etiquettes->criteres($request);

        return $this->render('commande/etiquettes_choix.html.twig', [
            'carte' => $carte,
            'cartes' => $carteRepo->findAllOrdered(),
            'criteres' => $criteres,
            'options' => $etiquettes->options($commandes),
            'nbEtiquettes' => count($etiquettes->filtrer($commandes, $criteres)),
            'aucun' => EtiquettesService::AUCUN,
            'tris' => EtiquettesService::TRIS,
            'triDefaut' => array_key_first(EtiquettesService::TRIS),
        ]);
    }

    /** PDF étiquettes 105x37mm, selon les filtres choisis */
    #[Route('/commandes/{carteId}/etiquettes/pdf', name: 'app_commande_etiquettes_pdf')]
    public function etiquettesPdf(int $carteId, Request $request, CarteRepository $carteRepo, CommandeRepository $cmdRepo, EtiquettesService $etiquettes, GotenbergPdfInterface $gotenberg): Response
    {
        $carte = $carteRepo->find($carteId);
        if (!$carte) {
            throw $this->createNotFoundException();
        }

        $criteres = $etiquettes->criteres($request);
        $selection = $etiquettes->filtrer($cmdRepo->findByCarte($carte), $criteres);
        if (count($selection) === 0) {
            $this->addFlash('warning', 'Aucune étiquette ne correspond à ces critères.');
            return $this->redirectToRoute('app_commande_etiquettes', ['carteId' => $carte->getId()] + array_filter($criteres));
        }

        return $gotenberg->html()
            ->content('commande/etiquettes.html.twig', [
                'carte' => $carte,
                'etiquettes' => $selection,
            ])
            ->paperSize(8.27, 11.69)    // A4
            ->margins(0, 0, 0, 0)       // Pas de marge — la grille couvre toute la page
            ->printBackground(true)
            ->preferCssPageSize(true)    // Respecter le @page CSS
            ->fileName('etiquettes-' . $carte->getNom())
            ->generate()
            ->stream();
    }

    /** Générer numéro de devis */
    #[Route('/commandes/{carteId}/devis/{id}', name: 'app_commande_devis', methods: ['POST'])]
    public function devis(int $carteId, int $id, CommandeRepository $repo, EntityManagerInterface $em): JsonResponse
    {
        $commande = $this->visible($repo->find($id));
        if (!$commande) {
            return new JsonResponse(['error' => 'Commande non trouvée'], 404);
        }

        if (!$commande->getNumeroDevis()) {
            $seq = $repo->getProchainNumeroDevis();
            $commande->genererNumeroDevis($seq);
            $em->flush();
        }

        return new JsonResponse(['numeroDevis' => $commande->getNumeroDevis()]);
    }

    /** Valider (ou annuler) le retrait d'une commande entière (AJAX) */
    #[Route('/api/commandes/{id}/retrait', name: 'app_commande_retrait', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function retrait(int $id, Request $request, CommandeRepository $repo, EntityManagerInterface $em): JsonResponse
    {
        $commande = $this->visible($repo->find($id));
        if (!$commande) {
            return new JsonResponse(['error' => 'Commande non trouvée'], 404);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_bool($data['retiree'] ?? null)) {
            return new JsonResponse(['error' => 'Paramètre « retiree » manquant'], 400);
        }

        $data['retiree'] ? $commande->validerRetrait() : $commande->annulerRetrait();
        $em->flush();

        return new JsonResponse([
            'ok' => true,
            'retiree' => $commande->isRetiree(),
            'retireeLe' => $commande->getRetireeLeTexte(),
            'reste' => $commande->getReste(),
            'nbAPeser' => $commande->getNbAPeser(),
        ]);
    }

    /** Toggle production (AJAX) */
    #[Route('/api/production/{id}', name: 'app_production_toggle', methods: ['POST'])]
    public function toggleProduction(int $id, Request $request, EntityManagerInterface $em): JsonResponse
    {
        $ligne = $em->getRepository(LigneCommande::class)->find($id);
        if (!$ligne || !$this->visible($ligne->getCommande())) {
            return new JsonResponse(['error' => 'Ligne non trouvée'], 404);
        }

        $data = json_decode($request->getContent(), true);
        $ligne->setProduitFait(!empty($data['produitFait']));
        $em->flush();

        return new JsonResponse(['ok' => true, 'produitFait' => $ligne->isProduitFait()]);
    }

    /** Mise à jour du poids d'un produit à peser (AJAX) */
    #[Route('/api/ligne/{id}/poids', name: 'app_ligne_poids', methods: ['POST'])]
    public function updatePoids(int $id, Request $request, EntityManagerInterface $em): JsonResponse
    {
        $ligne = $em->getRepository(LigneCommande::class)->find($id);
        if (!$ligne || !$this->visible($ligne->getCommande())) {
            return new JsonResponse(['error' => 'Ligne non trouvée'], 404);
        }

        $data = json_decode($request->getContent(), true);
        $poids = (float) ($data['poids'] ?? 0);

        if ($poids > 0) {
            $ligne->setQuantite($poids);
            $ligne->setMontantPese(round($poids * $ligne->getPrixUnitaire(), 2));
        } else {
            $ligne->setQuantite(0);
            $ligne->setMontantPese(0);
        }

        // Recalculer le total de la commande
        $commande = $ligne->getCommande();
        $commande->recalculerTotal();
        $em->flush();

        return new JsonResponse([
            'ok' => true,
            'poids' => $poids,
            'montant' => $ligne->getMontantPese(),
            'total' => $commande->getTotal(),
            'reste' => $commande->getReste(),
            'nbAPeser' => $commande->getNbAPeser(),
        ]);
    }
}
