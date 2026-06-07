<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Console\Command;

use Magento\Framework\Console\Cli;
use Serwach\OpenSearchDemo\Model\Suggester\FuzzySuggester;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Test the fuzzy product suggester interactively from the CLI.
 *
 * Usage:
 *   bin/magento serwach:opensearch:suggest "iphon caes"
 *   bin/magento serwach:opensearch:suggest "beutooth headphns" --store=2
 */
class SuggestCommand extends Command
{
    private const ARG_QUERY = 'query';
    private const OPT_STORE = 'store';

    public function __construct(
        private readonly FuzzySuggester $suggester
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('serwach:opensearch:suggest')
            ->setDescription('Test fuzzy product suggestions for a (possibly misspelled) query')
            ->addArgument(self::ARG_QUERY, InputArgument::REQUIRED, 'The search query to find suggestions for')
            ->addOption(self::OPT_STORE, 's', InputOption::VALUE_OPTIONAL, 'Store ID', 1);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io      = new SymfonyStyle($input, $output);
        $query   = (string) $input->getArgument(self::ARG_QUERY);
        $storeId = (int) $input->getOption(self::OPT_STORE);

        $io->title(sprintf('Fuzzy suggestions for: "%s" (store #%d)', $query, $storeId));

        try {
            $suggestions = $this->suggester->suggest($query, $storeId);
        } catch (\Throwable $e) {
            $io->error([
                'OpenSearch query failed.',
                $e->getMessage(),
                'Make sure OpenSearch is running and the catalog has been reindexed:',
                '  bin/magento indexer:reindex catalogsearch_fulltext',
            ]);
            return Cli::RETURN_FAILURE;
        }

        if (empty($suggestions)) {
            $io->warning('No similar products found.');
            $io->comment('The catalog index may be empty. Run: bin/magento indexer:reindex catalogsearch_fulltext');
            return Cli::RETURN_SUCCESS;
        }

        $io->table(
            ['Rank', 'Product name', 'SKU', 'Relevance score'],
            array_map(
                static fn(int $i, array $s) => [$i + 1, $s['name'], $s['sku'], $s['score']],
                array_keys($suggestions),
                $suggestions
            )
        );

        $io->comment([
            'Score explanation:',
            '  Higher = better match. OpenSearch uses TF/IDF + BM25 + fuzziness.',
            '  Fields searched: name (weight ×3), sku (weight ×2), description (weight ×1)',
            '  Fuzziness: AUTO (1 edit for 3-5 chars, 2 edits for 6+ chars)',
        ]);

        return Cli::RETURN_SUCCESS;
    }
}
