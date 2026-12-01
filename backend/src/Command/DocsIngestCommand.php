<?php

namespace App\Command;

use App\Entity\DocChunk;
use App\Repository\DocChunkRepository;
use App\Service\EmbeddingTokenService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Finder\Finder;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'app:docs:ingest',
    description: 'Chunk, embed, and ingest documentation files into the chatbot knowledge base',
)]
class DocsIngestCommand extends Command
{
    private const EXTENSIONS = ['md', 'txt'];
    private const FLUSH_EVERY = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DocChunkRepository $docChunkRepository,
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%app.rag_url%')] private readonly string $ragUrl,
        private readonly EmbeddingTokenService $embeddingTokenService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::REQUIRED, 'Path to a doc file or a directory of docs')
            ->addOption('flush-all', null, InputOption::VALUE_NONE, 'Delete ALL existing chunks before ingesting (fresh rebuild)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $path = $input->getArgument('path');

        if (!file_exists($path)) {
            $io->error("Path not found: {$path}");
            return Command::FAILURE;
        }

        if ($input->getOption('flush-all')) {
            $io->note('Removing all existing doc chunks...');
            $this->docChunkRepository->createQueryBuilder('c')
                ->delete()
                ->getQuery()
                ->execute();
            $this->em->flush();
        }

        $files = is_dir($path) ? $this->findDocFiles($path) : [$path];
        if (empty($files)) {
            $io->warning('No matching files found.');
            return Command::SUCCESS;
        }

        // Count total chunks up front so the progress bar reflects chunks, not files
        $allChunksByFile = [];
        $totalChunkCount = 0;
        foreach ($files as $filePath) {
            $content = file_get_contents($filePath);
            $chunks = $this->chunkText($content);
            $allChunksByFile[$filePath] = $chunks;
            $totalChunkCount += count($chunks);
        }

        $io->progressStart($totalChunkCount);
        $processed = 0;
        $skipped = 0;

        foreach ($allChunksByFile as $filePath => $chunks) {
            $source = str_replace($path . '/', '', $filePath);

            // Remove old chunks for this specific source so re-running doesn't duplicate
            $this->docChunkRepository->createQueryBuilder('c')
                ->delete()
                ->where('c.source LIKE :source')
                ->setParameter('source', $source . '%')
                ->getQuery()
                ->execute();

            foreach ($chunks as $i => $text) {
                $embedding = $this->embed($text);
                if (empty($embedding)) {
                    $skipped++;
                    $io->progressAdvance();
                    continue; // don't persist a chunk with no vector — it'd be unsearchable
                }

                $chunk = (new DocChunk())
                    ->setText($text)
                    ->setSource($source . '#chunk-' . $i)
                    ->setEmbedding($embedding)
                    ->setUpdatedAt(new \DateTimeImmutable());

                $this->em->persist($chunk);
                $processed++;

                if ($processed % self::FLUSH_EVERY === 0) {
                    $this->em->flush();
                    $this->em->clear();
                }

                $io->progressAdvance();
            }
        }

        $this->em->flush();
        $io->progressFinish();

        if ($skipped > 0) {
            $io->warning("{$skipped} chunk(s) skipped — embedding service returned no vector for them.");
        }

        $io->success(sprintf(
            'Ingested %d file(s) into %d chunk(s), synced to Elasticsearch.',
            count($files),
            $processed
        ));

        return Command::SUCCESS;
    }

    /**
     * @return string[]
     */
    private function findDocFiles(string $directory): array
    {
        $finder = new Finder();
        $finder->files()->in($directory)->name('*.{' . implode(',', self::EXTENSIONS) . '}');

        $paths = [];
        foreach ($finder as $file) {
            $paths[] = $file->getRealPath();
        }

        return $paths;
    }

    /**
     * @return string[]
     */
    private function chunkText(string $text): array
    {        
        $chunks = explode('##', $text);

        return $chunks;
    }

    /**
     * @return float[] The embedding vector, or [] if the service failed.
     */
    public function embed(string $text): array
    {
        try {
            $response = $this->httpClient->request('POST', $this->ragUrl . '/embed', [
                'headers' => ['Authorization' => 'Bearer ' . $this->embeddingTokenService->issue('search')],
                'json' => ['text' => $text],
            ]);
            if ($response->getStatusCode() >= 400) {
                return [];
            }

            $data = $response->toArray();
            return $data['embedding'] ?? [];
        } catch (ExceptionInterface $e) {
            return [];
        }
    }
}