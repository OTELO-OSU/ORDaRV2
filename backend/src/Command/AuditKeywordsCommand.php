<?php
namespace App\Command;

use App\Repository\DatasetRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use App\Service\EarthPortalAnnotatorService;

#[AsCommand(name: 'app:audit-keywords')]
class AuditKeywordsCommand extends Command
{
    public function __construct(
        private EarthPortalAnnotatorService $earthPortal,
        private DatasetRepository $DatasetRepository,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $datasets = $this->DatasetRepository->findAll();
        $io = new SymfonyStyle($input, $output);
        // Count total keywords across all datasets for progress bar
        $totalKeywords = array_map(function($d) {
            $metadata = $d->getMetadata();
            return isset($metadata['keywords']) ? count($metadata['keywords']) : 0;
        }, $datasets);
        $totalKeywords = array_sum($totalKeywords);
        $io->progressStart($totalKeywords);

        foreach ($datasets as $dataset) {
            usleep(200_000); // throttle : 5 req/s max vers EarthPortal
            if (!isset($dataset->getMetadata()['keywords'])) {
                $io->progressAdvance();
                continue;
            }
            foreach ($dataset->getMetadata()['keywords'] as $keyword) {
                try {
                    $suggestions = $this->earthPortal->searchKeywords($keyword, 20);
                } catch (\RuntimeException $e) {
                    $io->progressAdvance();
                    continue;
                }

                $exact = false;
                $best = null;
                $bestScore = 0.0;
                foreach ($suggestions as $candidate) {
                    if (mb_strtolower($candidate) === mb_strtolower($keyword)) {
                        $exact = true;
                        break;
                    }
                    similar_text(mb_strtolower($candidate), mb_strtolower($keyword), $percent);
                    if ($percent / 100 > $bestScore) {
                        $bestScore = $percent / 100;
                        $best = $candidate;
                    }
                }
                if (!$exact && $best !== null && $bestScore >= 0.75) {
                    file_put_contents('keyword_audits.log', PHP_EOL . sprintf('In dataset %d: "%s" ressemble à "%s" (score: %.2f)', $dataset->getId(), $keyword, $best, $bestScore), FILE_APPEND | LOCK_EX);
                }
                $io->progressAdvance();
            }
            
        }

        $io->progressFinish();
        return Command::SUCCESS;
    }
}