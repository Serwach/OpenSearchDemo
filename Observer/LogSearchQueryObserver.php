<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Search\Model\Query;
use Serwach\OpenSearchDemo\Model\Logger\SearchEventLogger;
use Serwach\OpenSearchDemo\Model\SearchLogEntry;

/**
 * Observes catalogsearch_query_save_after.
 *
 * Magento fires this event every time a search query is persisted to the
 * catalogsearch_query table — i.e. after every customer search on the
 * storefront. At that moment the Query object already has num_results set.
 *
 * OBSERVER PATTERN IN MAGENTO
 * ─────────────────────────────
 * Magento's event system is a classic Observer / Pub-Sub pattern:
 *   • EventManager::dispatch('event_name', $data)  → publisher
 *   • ObserverInterface::execute(Observer $observer) → subscriber
 *
 * Observers are registered in etc/events.xml (global) or
 * etc/frontend/events.xml (storefront only), etc/adminhtml/events.xml, etc.
 * We use the global scope here because catalog search can also run from the
 * admin panel (admin quick-search).
 *
 * PERFORMANCE NOTE
 * ─────────────────
 * This observer makes a synchronous HTTP call to OpenSearch on every search.
 * In production you would instead push the event onto a RabbitMQ queue
 * (like in Serwach_RabbitMqDemo) and have a consumer batch-index the logs
 * asynchronously. This module keeps it synchronous for clarity.
 */
class LogSearchQueryObserver implements ObserverInterface
{
    public function __construct(
        private readonly SearchEventLogger $logger
    ) {}

    public function execute(Observer $observer): void
    {
        /** @var Query $query */
        $query = $observer->getData('data_object');

        if (!$query instanceof Query) {
            return;
        }

        $queryText = trim((string) $query->getQueryText());
        if ($queryText === '') {
            return;
        }

        $entry = new SearchLogEntry();
        $entry->setQueryText($queryText)
              ->setNumResults((int) $query->getNumResults())
              ->setStoreId((int) $query->getStoreId())
              ->setSearchedAt((new \DateTimeImmutable())->format(\DateTimeInterface::ATOM));

        $this->logger->log($entry);
    }
}
