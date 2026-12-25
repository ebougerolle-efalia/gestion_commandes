<?php

namespace App\Command;

use App\Service\ClientService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Lancée à chaque déploiement : rattache à un client les commandes qui n'en ont pas (sans effet sinon) */
#[AsCommand(name: 'app:clients:rattacher', description: 'Crée les fiches clients des commandes qui n\'en ont pas encore')]
class RattacherClientsCommand extends Command
{
    public function __construct(private ClientService $clients)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $r = $this->clients->rattacherCommandesOrphelines();
        $output->writeln(sprintf('%d commande(s) rattachée(s), %d client(s) créé(s).', $r['commandes'], $r['clientsCrees']));
        return Command::SUCCESS;
    }
}
