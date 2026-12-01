<?php
namespace App\Command;

use App\Service\DataSetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:add-dataset',
    description: 'Adds a dataset from a JSON file',
)]
class AddDatasetCommand extends Command
{
    protected static $defaultName = 'app:add-dataset';
    private $datasetService;

    public function __construct(DataSetService $datasetService)
    {
        parent::__construct();
        $this->datasetService = $datasetService;
    }

    protected function configure()
    {
        $this
            ->setDescription('Adds a dataset from a JSON file and optional file upload')
            ->addArgument('json', InputArgument::REQUIRED, 'Path to the JSON file')
            ->addArgument('file', InputArgument::OPTIONAL, 'Path to the file to upload')
            ->addArgument('filename', InputArgument::OPTIONAL, 'Original filename for the upload');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $jsonPath = $input->getArgument('json');
        if (!file_exists($jsonPath)) {
            $output->writeln('<error>File not found: ' . $jsonPath . '</error>');
            return Command::FAILURE;
        }
        $data = json_decode(file_get_contents($jsonPath), true);
        if ($data === null) {
            $output->writeln('<error>Invalid JSON</error>');
            return Command::FAILURE;
        }

        // Handle file upload if provided
        $filePath = $input->getArgument('file');
        $origName = $input->getArgument('filename');
        if ($filePath && $origName) {
            if (!file_exists($filePath)) {
                $output->writeln('<error>File to upload not found: ' . $filePath . '</error>');
                return Command::FAILURE;
            }
            // Create UploadedFile instance
            $uploadedFile = new \Symfony\Component\HttpFoundation\File\UploadedFile(
                $filePath,
                $origName,
                null,
                null,
                true // test mode
            );
            // Attach to data as datasetFile[0]
            $data['datasetFile'] = [$uploadedFile];
        }

        try {
            $result = $this->datasetService->createDatasetFromData($data, 1);
            $output->writeln(json_encode(['success' => true, 'result' => $result->getId()]));
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln(json_encode(['success' => false, 'error' => $e->getMessage()]));
            return Command::FAILURE;
        }
    }
}
