<?php
namespace App\Command;

use App\Repository\EntityRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;


#[AsCommand(
    name: 'app:list-entities',
    description: 'Lists all entities as JSON',
)]
class ListEntitiesCommand extends Command
{
    protected static $defaultName = 'app:list-entities';
    private $entityRepository;

    public function __construct(EntityRepository $entityRepository)
    {
        parent::__construct();
        $this->entityRepository = $entityRepository;
    }

    protected function configure()
    {
        $this->setDescription('Lists all entities as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $entities = $this->entityRepository->findAll();
        $data = array_map(function($entity) {
            return [
                'id' => $entity->getId(),
                'name' => $entity->getName(),
            ];
        }, $entities);
        $output->writeln(json_encode($data));
        return Command::SUCCESS;
    }
}
