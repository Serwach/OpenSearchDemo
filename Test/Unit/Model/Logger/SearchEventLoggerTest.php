<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Test\Unit\Model\Logger;

use OpenSearch\Client;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Serwach\OpenSearchDemo\Model\Index\IndexManager;
use Serwach\OpenSearchDemo\Model\Logger\SearchEventLogger;
use Serwach\OpenSearchDemo\Model\SearchLogEntry;

class SearchEventLoggerTest extends TestCase
{
    private Client&MockObject $osClient;
    private IndexManager&MockObject $indexManager;
    private LoggerInterface&MockObject $logger;
    private SearchEventLogger $service;

    protected function setUp(): void
    {
        $this->osClient     = $this->createMock(Client::class);
        $this->indexManager = $this->createMock(IndexManager::class);
        $this->logger       = $this->createMock(LoggerInterface::class);

        $this->indexManager->method('aliasName')->willReturn('serwach_search_log');
        $this->indexManager->method('getClient')->willReturn($this->osClient);

        $this->service = new SearchEventLogger($this->indexManager, $this->logger);
    }

    public function testIndexesDocumentWithCorrectShape(): void
    {
        $entry = $this->buildEntry('iphone case', 12, 1);

        $this->osClient
            ->expects($this->once())
            ->method('index')
            ->with($this->callback(function (array $params) use ($entry): bool {
                $body = $params['body'];
                $this->assertSame('serwach_search_log', $params['index']);
                $this->assertSame($entry->getQueryText(), $body['query_text']);
                $this->assertSame($entry->getNumResults(), $body['num_results']);
                $this->assertSame('1', $body['store_id']);
                $this->assertFalse($body['is_zero_result']);
                $this->assertNotEmpty($params['id']);
                return true;
            }));

        $this->service->log($entry);
    }

    public function testZeroResultFlagIsSetCorrectly(): void
    {
        $entry = $this->buildEntry('iphon caes', 0, 1);

        $this->osClient
            ->expects($this->once())
            ->method('index')
            ->with($this->callback(function (array $params): bool {
                $this->assertTrue($params['body']['is_zero_result']);
                return true;
            }));

        $this->service->log($entry);
    }

    public function testDoesNotThrowOnOpenSearchFailure(): void
    {
        $entry = $this->buildEntry('test', 0, 1);

        $this->osClient->method('index')->willThrowException(new \RuntimeException('Connection refused'));
        $this->logger->expects($this->once())->method('error');

        // Must not propagate the exception — observer must never crash the storefront.
        $this->service->log($entry);
    }

    public function testSameQueryProducesSameDocId(): void
    {
        $entry1 = $this->buildEntry('laptop', 5, 1, '2025-05-13T10:00:00+00:00');
        $entry2 = $this->buildEntry('laptop', 5, 1, '2025-05-13T10:00:00+00:00');

        $ids = [];
        $this->osClient->method('index')->willReturnCallback(function (array $params) use (&$ids): array {
            $ids[] = $params['id'];
            return [];
        });

        $this->service->log($entry1);
        $this->service->log($entry2);

        $this->assertCount(2, $ids);
        $this->assertSame($ids[0], $ids[1], 'Same query+store+time must produce identical doc IDs');
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function buildEntry(
        string $query,
        int $results,
        int $storeId,
        string $at = '2025-05-13T10:00:00+00:00'
    ): SearchLogEntry {
        $entry = new SearchLogEntry();
        $entry->setQueryText($query)
              ->setNumResults($results)
              ->setStoreId($storeId)
              ->setSearchedAt($at);
        return $entry;
    }
}
