<?php

namespace App\Command;

use App\Entity\Boutique;
use App\Entity\Carte;
use App\Entity\Commande;
use App\Entity\LieuRetrait;
use App\Entity\LigneCommande;
use App\Entity\User;
use App\Repository\CommandeRepository;
use App\Service\CarteService;
use App\Service\ClientService;
use App\Service\Etablissement;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Remplit une instance de démonstration : entreprise fictive, 2 boutiques, lieux de retrait,
 * utilisateurs, cartes (depuis un fichier JSON de carte) et commandes fictives.
 * Refuse de tourner sur une base qui a déjà des commandes : jamais sur une instance réelle.
 */
#[AsCommand(name: 'app:demo:initialiser', description: 'Données de démonstration (base sans commande uniquement)')]
class DemoInitialiserCommand extends Command
{
    private const NOMS = ['Martin', 'Bernard', 'Thomas', 'Petit', 'Robert', 'Richard', 'Durand', 'Dubois', 'Moreau', 'Laurent',
        'Simon', 'Michel', 'Lefebvre', 'Leroy', 'Roux', 'David', 'Bertrand', 'Morel', 'Fournier', 'Girard',
        'Bonnet', 'Dupont', 'Lambert', 'Fontaine', 'Rousseau', 'Vincent', 'Muller', 'Lefevre', 'Faure', 'Andre'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CarteService $cartes,
        private readonly ClientService $clients,
        private readonly CommandeRepository $commandes,
        private readonly Etablissement $etablissement,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('carte', InputArgument::REQUIRED, 'Fichier JSON de carte (format de « Importer une carte »)');
        $this->addArgument('mot-de-passe', InputArgument::REQUIRED, 'Mot de passe des comptes de démonstration');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $conn = $this->em->getConnection();
        if ((int) $conn->fetchOne('SELECT COUNT(*) FROM commandes') > 0) {
            $output->writeln('<error>La base contient déjà des commandes : abandon (commande réservée à une instance de démonstration vide).</error>');
            return Command::FAILURE;
        }
        $data = json_decode((string) @file_get_contents($input->getArgument('carte')), true);
        if (!is_array($data)) {
            $output->writeln('<error>Fichier de carte illisible.</error>');
            return Command::FAILURE;
        }
        $motDePasse = (string) $input->getArgument('mot-de-passe');
        mt_srand(2026);

        // --- Entreprise fictive ---
        $this->etablissement->parametres()
            ->setNomCommercial('Maison Exemple')->setActivite('Charcutier - Traiteur')
            ->setRaisonSociale('SARL Maison Exemple (démonstration)')
            ->setAdresse('12 rue des Halles')->setCodePostal('21000')->setVille('Dijon')
            ->setTelephone('03 00 00 00 00')->setEmail('contact@exemple.fr')->setSiteWeb('www.exemple.fr')
            ->setSiret('000 000 000 00000')->setTvaIntracom('FR00000000000')->setCodeNaf('1013B')
            ->setPiedEditions("Instance de démonstration : entreprise, clients et commandes fictifs.\nRetrait des commandes aux horaires d'ouverture de la boutique.");
        $this->etablissement->enregistrer();

        // --- Boutiques (la première existe peut-être déjà : créée au déploiement) ---
        $repoB = $this->em->getRepository(Boutique::class);
        $dijon = $repoB->findOneBy([], ['ordre' => 'ASC', 'id' => 'ASC']) ?? new Boutique();
        $dijon->setNom('Dijon centre')->setAdresse('12 rue des Halles')->setCodePostal('21000')->setVille('Dijon')->setTelephone('03 00 00 00 01')->setOrdre(0);
        $beaune = (new Boutique())->setNom('Beaune')->setAdresse('5 place du Marché')->setCodePostal('21200')->setVille('Beaune')->setTelephone('03 00 00 00 02')->setOrdre(1);
        $this->em->persist($dijon);
        $this->em->persist($beaune);

        // --- Lieux de retrait ---
        foreach ($this->em->getRepository(LieuRetrait::class)->findAll() as $l) {
            $this->em->remove($l);
        }
        $lieux = [
            [$dijon, (new LieuRetrait())->setNom('Boutique Dijon')->setBoutique($dijon)->setOrdre(0)->setParDefaut(true)],
            [$beaune, (new LieuRetrait())->setNom('Boutique Beaune')->setBoutique($beaune)->setOrdre(1)],
            [$beaune, (new LieuRetrait())->setNom('Marché du samedi')->setBoutique($beaune)->setOrdre(2)],
            [null, (new LieuRetrait())->setNom('Livraison')->setOrdre(3)],
        ];
        foreach ($lieux as [, $l]) {
            $this->em->persist($l);
        }
        $this->em->flush();

        // --- Utilisateurs ---
        $repoU = $this->em->getRepository(User::class);
        $comptes = [
            ['admin', 'admin', []],
            ['vendeur-dijon', 'user', [$dijon]],
            ['vendeur-beaune', 'user', [$beaune]],
            ['labo', 'user', []],
        ];
        foreach ($comptes as [$login, $role, $boutiques]) {
            $u = $repoU->findOneBy(['username' => $login]) ?? (new User())->setUsername($login);
            $u->setRole($role)->setIsActive(true)->setBoutiques($boutiques);
            $u->setPassword($this->hasher->hashPassword($u, $motDePasse));
            $this->em->persist($u);
        }
        $this->em->flush();

        // --- Cartes : la carte traiteur partout, une carte de fêtes à Dijon seulement ---
        foreach ($this->em->getRepository(Carte::class)->findAll() as $c) {
            $this->em->remove($c);
        }
        $this->em->flush();
        $traiteur = $this->cartes->importer($data, 'TRAITEUR-2026');
        $fetes = $this->cartes->dupliquer($traiteur, 'FETES-DIJON');
        $fetes->setBoutiques([$dijon]);
        $this->em->flush();

        // --- Commandes fictives sur les 10 prochains jours ---
        $nb = 0;
        foreach ([[$traiteur, 40], [$fetes, 12]] as [$carte, $combien]) {
            $this->em->refresh($carte);
            $produits = $carte->getProduits()->toArray();
            for ($i = 0; $i < $combien; $i++) {
                $boutique = $carte === $fetes ? $dijon : (mt_rand(0, 9) < 6 ? $dijon : $beaune);
                $lieuxBoutique = array_values(array_filter($lieux, fn ($l) => $l[0] === null || $l[0] === $boutique));
                $nom = self::NOMS[mt_rand(0, count(self::NOMS) - 1)] . ' ' . chr(mt_rand(65, 90)) . '.';

                $cmd = (new Commande())
                    ->setCarte($carte)->setBoutique($boutique)
                    ->setNumero($this->commandes->getProchainNumero($carte))
                    ->setNomClient($nom)->setTelephone(sprintf('06 00 00 %02d %02d', mt_rand(0, 99), mt_rand(0, 99)))
                    ->setDateRetrait(new \DateTime(sprintf('+%d days', mt_rand(1, 10))))
                    ->setCreneauRetrait(['8h-10h', '10h-12h', '14h-16h', '16h-19h'][mt_rand(0, 3)])
                    ->setLieuRetrait($lieuxBoutique[mt_rand(0, count($lieuxBoutique) - 1)][1]);

                $choisis = (array) array_rand($produits, mt_rand(2, 5));
                foreach ($choisis as $k) {
                    $p = $produits[$k];
                    $q = $p->getUnite() === 'pièce' && $p->getPrix() < 3 ? mt_rand(2, 6) * 6 : mt_rand(1, 8);
                    // Menu avec des plats au choix : réparti au hasard, parfois pas encore choisi
                    $options = [];
                    foreach ($p->getComposants() as $c) {
                        if ($c->getChoix() !== null) {
                            $options[$c->getChoix()][] = $c->getProduit()->getId();
                        }
                    }
                    $choix = [];
                    foreach ($options as $plats) {
                        for ($n = mt_rand(0, 4) === 0 ? 0 : $q; $n > 0; $n--) {
                            $plat = $plats[array_rand($plats)];
                            $choix[$plat] = ($choix[$plat] ?? 0) + 1;
                        }
                    }
                    $cmd->addLigne((new LigneCommande())
                        ->setProduitCode($p->getCode())->setProduitNom($p->getNom())
                        ->setPrixUnitaire($p->getPrix())->setUnite($p->getUnite())->setQuantite($q)->setChoixPlats($choix)
                        ->setProduitFait(mt_rand(0, 3) === 0 && array_sum($choix) === $q * count($options)));
                }
                $cmd->recalculerTotal();
                $cmd->setAcompte(mt_rand(0, 2) === 0 ? round($cmd->getTotal() * 0.3) : 0);

                $this->em->persist($cmd);
                $this->em->flush();   // numéro suivant calculé sur les commandes enregistrées
                $nb++;
            }
        }
        $r = $this->clients->rattacherCommandesOrphelines();

        $output->writeln(sprintf('<info>Démo prête : 2 boutiques, %d lieux, %d utilisateurs, 2 cartes, %d commandes, %d clients.</info>', count($lieux), count($comptes), $nb, $r['clientsCrees']));
        $output->writeln('Comptes : ' . implode(', ', array_column($comptes, 0)) . ' (mot de passe fourni).');

        return Command::SUCCESS;
    }
}
