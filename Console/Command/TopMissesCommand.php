<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Console\Command;

use Magento\Framework\Console\Cli;
use Serwach\OpenSearchDemo\Model\Analytics\TopMissesAnalyzer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Shows the top zero-result searches and fuzzy product suggestions for each.
 *
 * Usage:
 *   bin/magento serwach:opensearch:top-misses
 *   bin/magento serwach:opensearch:top-misses --limit=20 --store=2
 */
class TopMissesCommand extends Command
{
    private const OPT_LIMIT = 'limit';
    private const OPT_STORE = 'store';

    public function __construct(
        private readonly TopMissesAnalyzer $analyzer
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('serwach:opensearch:top-misses')
            ->setDescription('Show top zero-result searches with fuzzy product suggestions')
            ->addOption(self::OPT_LIMIT, 'l', InputOption::VALUE_OPTIONAL, 'Number of top queries to show', 10)
            ->addOption(self::OPT_STORE, 's', InputOption::VALUE_OPTIONAL, 'Store ID', 1);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io      = new SymfonyStyle($input, $output);
        $limit   = (int) $input->getOption(self::OPT_LIMIT);
        $storeId = (int) $input->getOption(self::OPT_STORE);

        $io->title(sprintf('Top %d Zero-Result Searches — Store #%d', $limit, $storeId));

        try {
            $misses = $this->analyzer->getTopMisses($limit, $storeId);
            $trend  = $this->analyzer->getDailyTrend($storeId);
        } catch (\Throwable $e) {
            $io->error([
                'OpenSearch query failed.',
                $e->getMessage(),
                'Make sure you ran: bin/magento serwach:opensearch:setup',
            ]);
            return Cli::RETURN_FAILURE;
        }

        if (empty($misses)) {
            $io->info('No zero-result searches found in the log index yet.');
            $io->comment('Tip: perform a few searches on the storefront, then re-run this command.');
            return Cli::RETURN_SUCCESS;
        }

        // ── Table: top missed queries ──────────────────────────────────────────
        $rows = [];
        foreach ($misses as $rank => $miss) {
            $suggestions = array_map(
                static fn(array $s) => sprintf('%s (score %.2f)', $s['name'], $s['score']),
                $miss['suggestions']
            );

            $rows[] = [
                $rank + 1,
                $miss['query'],
                $miss['count'],
                $suggestions ? implode("\n", $suggestions) : '<none — catalog may be empty>',
            ];
        }

        $io->table(
            ['#', 'Search query', 'Searches', 'Fuzzy suggestions (product name)'],
            $rows
        );

        // ── Table: daily trend ─────────────────────────────────────────────────
        if (!empty($trend)) {
            $io->section('Daily failure trend (date_histogram aggregation)');
            $io->table(
                ['Date', 'Zero-result searches'],
                array_map(static fn(array $t) => [$t['date'], $t['count']], $trend)
            );
        }

        return Cli::RETURN_SUCCESS;
    }
}
