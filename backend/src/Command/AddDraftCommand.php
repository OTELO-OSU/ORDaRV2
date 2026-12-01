<?php
namespace App\Command;

use App\Service\DataSetService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:add-draft',
    description: 'Adds a draft dataset from a JSON file',
)]
class AddDraftCommand extends Command
{
    protected static $defaultName = 'app:add-draft';
    private $datasetService;

    public function __construct(DataSetService $datasetService)
    {
        parent::__construct();
        $this->datasetService = $datasetService;
    }

    protected function configure()
    {
        $this
            ->setDescription('Adds a draft dataset from a JSON file and optional file uploads')
            ->addArgument('json', InputArgument::REQUIRED, 'Path to the JSON file')
            ->addOption('file', null, InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Path(s) to file(s) to upload')
            ->addOption('filename', null, InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Original filename(s) for the upload');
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

        // Decode JSON fields as in controller
        $jsonFields = [
            'methodologyKeywords',
            'methodologyAcronyms',
            'authors',
            'scientificDomains',
            'institutions',
            'fundings',
            'keywords',
            'measurements',
            'samplingPoints',
            'additionalFields',
            'citationDoi'
        ];
        foreach ($jsonFields as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $decoded = json_decode($data[$field], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $data[$field] = $decoded;
                }
            }
        }

        // Handle multiple file uploads
        $filePaths = $input->getOption('file') ?? [];
        $origNames = $input->getOption('filename') ?? [];
        $allFiles = [];
        $filesMeta = [];
        foreach ($filePaths as $idx => $filePath) {
            $origName = $origNames[$idx] ?? basename($filePath);
            if (!file_exists($filePath)) {
                $output->writeln('<error>File to upload not found: ' . $filePath . '</error>');
                return Command::FAILURE;
            }
            $uploadedFile = new \Symfony\Component\HttpFoundation\File\UploadedFile(
                $filePath,
                $origName,
                null,
                null,
                true
            );
            $allFiles[] = $uploadedFile;
            $filesMeta[] = [
                'originalName' => $uploadedFile->getClientOriginalName(),
                'mime' => $uploadedFile->getClientMimeType(),
                'size' => $uploadedFile->getSize(),
                'tmpPath' => $uploadedFile->getPathname(),
            ];
        }
        $data['datasetFiles'] = $allFiles;
        $data['datasetFilesMeta'] = $filesMeta;

        try {
            $dataset = $this->datasetService->CreateDraft($data);
            $output->writeln('<info>Draft dataset added successfully!</info>');
            $output->writeln(json_encode([
                'doi' => $dataset->getDoi(),
                'createdAt' => $dataset->getCreatedAt(),
                'id' => $dataset->getId()
            ]));
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
    }
}
