<?php
namespace App\Command;

use App\Service\SearchService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Request;

#[AsCommand(
    name: 'app:check-duplicate-title',
    description: 'Prints the datasets (drafts included) already using a title, as JSON',
)]
class CheckDuplicateTitleCommand extends Command
{
    public function __construct(private SearchService $searchService)
    {
        parent::__construct();
    }

    protected function configure()
    {
        $this->addArgument('title', InputArgument::REQUIRED, 'Title to look for');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $request = new Request(['title' => $input->getArgument('title'), 'includeDrafts' => 1]);
        $output->writeln(json_encode($this->searchService->searchDuplicate($request), JSON_UNESCAPED_UNICODE));
        return Command::SUCCESS;
    }
}
