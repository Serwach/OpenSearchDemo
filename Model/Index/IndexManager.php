<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Model\Index;

use OpenSearch\Client;
use Psr\Log\LoggerInterface;
use Serwach\OpenSearchDemo\Model\Client\OpenSearchClientFactory;

/**
 * Creates, drops, and inspects the custom search-log index.
 *
 * ALIAS PATTERN
 * ─────────────
 * Instead of writing directly to a fixed index name, production systems use an
 * alias. When you need to change the mapping (add a field, change an analyzer),
 * you:
 *   1. Create a NEW versioned index with the new mapping.
 *   2. Reindex data from the old index into the new one.
 *   3. Atomically swap the alias to point to the new index.
 *   4. Delete the old index.
 *
 * This module sets up the alias so you can see the pattern even though the
 * reindex step is out of scope for a demo.
 *
 * ALIAS = serwach_search_log        ← writers & readers always use this
 * INDEX = serwach_search_log_v1     ← the actual physical index
 */
class IndexManager
{
    private const ALIAS   = IndexDefinition::INDEX_NAME;
    private const INDEX_V = IndexDefinition::INDEX_NAME . '_v1';

    public function __construct(
        private readonly OpenSearchClientFactory $clientFactory,
        private readonly IndexDefinition $definition,
        private readonly LoggerInterface $logger
    ) {}

    /**
     * Creates the physical index + alias if they do not already exist.
     * Safe to call multiple times — idempotent.
     */
    public function createIfNotExists(): void
    {
        $client = $this->clientFactory->create();

        if ($client->indices()->exists(['index' => self::INDEX_V])) {
            $this->logger->info('[OpenSearchDemo] Index already exists', ['index' => self::INDEX_V]);
            return;
        }

        $client->indices()->create([
            'index' => self::INDEX_V,
            'body'  => $this->definition->getSettings(),
        ]);

        // Alias points to the physical index; all code uses the alias name.
        $client->indices()->updateAliases([
            'body' => [
                'actions' => [
                    ['add' => ['index' => self::INDEX_V, 'alias' => self::ALIAS]],
                ],
            ],
        ]);

        $this->logger->info('[OpenSearchDemo] Index created', [
            'index' => self::INDEX_V,
            'alias' => self::ALIAS,
        ]);
    }

    /**
     * Drops the physical index and its alias.
     * Used by the setup command's --force flag for a clean re-create.
     */
    public function drop(): void
    {
        $client = $this->clientFactory->create();

        if (!$client->indices()->exists(['index' => self::INDEX_V])) {
            return;
        }

        $client->indices()->delete(['index' => self::INDEX_V]);
        $this->logger->info('[OpenSearchDemo] Index dropped', ['index' => self::INDEX_V]);
    }

    public function aliasName(): string
    {
        return self::ALIAS;
    }

    public function indexName(): string
    {
        return self::INDEX_V;
    }

    public function getClient(): Client
    {
        return $this->clientFactory->create();
    }
}
