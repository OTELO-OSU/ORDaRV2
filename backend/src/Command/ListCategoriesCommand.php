<?php
namespace App\Command;

use App\Repository\CategoryRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;


#[AsCommand(
    name: 'app:list-categories',
    description: 'Lists all categories as JSON',
)]
class ListCategoriesCommand extends Command
{
    protected static $defaultName = 'app:list-categories';
    private $categoryRepository;

    public function __construct(CategoryRepository $categoryRepository)
    {
        parent::__construct();
        $this->categoryRepository = $categoryRepository;
    }

    protected function configure()
    {
        $this->setDescription('Lists all categories as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $categories = $this->categoryRepository->findAll();
        $data = array_map(function($cat) {
            return [
                'id' => $cat->getId(),
                'name' => $cat->getName(),
            ];
        }, $categories);
        $output->writeln(json_encode($data));
        return Command::SUCCESS;
    }
}
