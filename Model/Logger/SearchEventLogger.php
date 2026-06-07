<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Model\Logger;

use Psr\Log\LoggerInterface;
use Serwach\OpenSearchDemo\Api\Data\SearchLogEntryInterface;
use Serwach\OpenSearchDemo\Model\Index\IndexManager;

/**
 * Indexes a single search-event document into the custom OpenSearch index.
 *
 * DOCUMENT INDEXING CONCEPTS TAUGHT HERE
 * ────────────────────────────────────────
 * • index() — writes one document. If a document with the same _id already
 *   exists it is replaced (full replace, not partial update).
 * • _id — the document identifier. We derive it from a hash of the
 *   search text + store_id + second-precision timestamp to deduplicate
 *   near-simultaneous identical searches while keeping each event distinct.
 * • Refresh policy — by default OpenSearch makes a new document visible
 *   within ~1 second (refresh_interval). For analytics logging we accept
 *   this delay; passing 'refresh' => 'true' would force an immediate refresh
 *   but at significant cost on write-heavy systems.
 */
class SearchEventLogger
{
    public function __construct(
        private readonly IndexManager $indexManager,
        private readonly LoggerInterface $logger
    ) {}

    public function log(SearchLogEntryInterface $entry): void
    {
        $document = [
            'query_text'     => $entry->getQueryText(),
            'num_results'    => $entry->getNumResults(),
            'store_id'       => (string) $entry->getStoreId(),
            'searched_at'    => $entry->getSearchedAt(),
            'is_zero_result' => $entry->isZeroResult(),
        ];

        // Deterministic ID: same query in the same second+store = same doc.
        // This prevents duplicates when Magento saves the same query twice
        // in quick succession (e.g. page 1 and page 2 of the same search).
        $docId = md5($entry->getQueryText() . '|' . $entry->getStoreId() . '|' . $entry->getSearchedAt());

        try {
            $this->indexManager->getClient()->index([
                'index' => $this->indexManager->aliasName(),
                'id'    => $docId,
                'body'  => $document,
            ]);
        } catch (\Throwable $e) {
            // Never let a logging failure crash the storefront search page.
            $this->logger->error('[OpenSearchDemo] Failed to log search event', [
                'query' => $entry->getQueryText(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
