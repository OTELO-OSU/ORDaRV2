<?php

namespace App\Command;

use App\Service\DataSetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:update-dense-vector',
    description: 'Update metadata vectors for all datasets by generating embeddings',
)]
class UpdateDenseVectorCommand extends Command
{
    public function __construct(
        private DataSetService $dataSetService
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        
        $io->title('Updating Dense Vectors for All Datasets');
        $io->text('This will regenerate embeddings for all datasets...');
        
        try {
            $result = $this->dataSetService->updateDenseVector();
            
            $io->success('Vector update completed!');
            $io->table(
                ['Metric', 'Count'],
                [
                    ['Total datasets', $result['total']],
                    ['Successfully updated', $result['updated']],
                    ['Failed', $result['failed']],
                    ['Skipped (empty metadata)', $result['skipped']],
                ]
            );
            
            return Command::SUCCESS;
            
        } catch (\Exception $e) {
            $io->error('Failed to update vectors: ' . $e->getMessage());
            return Command::FAILURE;
        }
    }
}
