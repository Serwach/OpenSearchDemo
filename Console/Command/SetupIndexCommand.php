<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Console\Command;

use Magento\Framework\Console\Cli;
use Serwach\OpenSearchDemo\Model\Index\IndexDefinition;
use Serwach\OpenSearchDemo\Model\Index\IndexManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Creates the custom OpenSearch index with its mapping and custom analyzers.
 *
 * Usage:
 *   bin/magento serwach:opensearch:setup           # create if not exists
 *   bin/magento serwach:opensearch:setup --force   # drop & recreate
 */
class SetupIndexCommand extends Command
{
    private const OPT_FORCE = 'force';

    public function __construct(
        private readonly IndexManager $indexManager
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('serwach:opensearch:setup')
            ->setDescription('Create the serwach_search_log OpenSearch index with custom mapping')
            ->addOption(
                self::OPT_FORCE,
                'f',
                InputOption::VALUE_NONE,
                'Drop and recreate the index (destroys all existing log data)'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($input->getOption(self::OPT_FORCE)) {
            $io->warning('--force flag detected. Dropping existing index…');
            $this->indexManager->drop();
        }

        try {
            $this->indexManager->createIfNotExists();
        } catch (\Throwable $e) {
            $io->error('Failed to create index: ' . $e->getMessage());
            return Cli::RETURN_FAILURE;
        }

        $io->success(sprintf(
            'Index "%s" (alias: "%s") is ready.',
            $this->indexManager->indexName(),
            $this->indexManager->aliasName()
        ));

        $io->section('Custom analyzers registered');
        $io->listing([
            'search_log_analyzer        — standard tokenizer + stop-words + snowball stemmer',
            'autocomplete_index_analyzer — edge_ngram(2-20) + lowercase  [index time]',
            'autocomplete_search_analyzer — standard + lowercase           [query time]',
        ]);

        $io->section('Fields mapped');
        $io->table(
            ['Field', 'Type', 'Sub-fields / Notes'],
            [
                ['query_text',    'text',    '.keyword (aggregation), .autocomplete (prefix search)'],
                ['num_results',   'integer', 'Can be used for range queries'],
                ['store_id',      'keyword', 'Exact filter only'],
                ['searched_at',   'date',    'Enables date_histogram aggregation'],
                ['is_zero_result','boolean', 'Fast filter for failed searches'],
            ]
        );

        return Cli::RETURN_SUCCESS;
    }
}
