<?php

namespace App\Command;

use App\Entity\Boutique;
use App\Repository\BoutiqueRepository;
use App\Service\Etablissement;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lancée à chaque déploiement (sans effet si tout est en place) :
 * - crée une première boutique s'il n'y en a aucune ;
 * - rattache à la première boutique les commandes qui n'en ont pas (commandes d'avant le multi-boutique).
 */
#[AsCommand(name: 'app:boutiques:initialiser', description: 'Crée la boutique principale et y rattache les commandes sans boutique')]
class InitialiserBoutiquesCommand extends Command
{
    public function __construct(
        private readonly BoutiqueRepository $repo,
        private readonly Etablissement $etablissement,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $boutiques = $this->repo->findAllOrdered();
        if ($boutiques === []) {
            $p = $this->etablissement->parametres();
            $principale = (new Boutique())->setNom($p->getVille() ?? 'Boutique principale')->setOrdre(0);
            $this->em->persist($principale);
            $this->em->flush();
            $output->writeln(sprintf('Boutique « %s » créée.', $principale->getNom()));
        } else {
            $principale = $boutiques[0];
        }

        $nb = $this->em->getConnection()->executeStatement(
            'UPDATE commandes SET boutique_id = ? WHERE boutique_id IS NULL',
            [$principale->getId()]
        );
        $output->writeln(sprintf('%d commande(s) rattachée(s) à « %s ».', $nb, $principale->getNom()));

        return Command::SUCCESS;
    }
}
