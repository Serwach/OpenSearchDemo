<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Test\Unit\Observer;

use Magento\Framework\Event\Observer;
use Magento\Search\Model\Query;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Serwach\OpenSearchDemo\Model\Logger\SearchEventLogger;
use Serwach\OpenSearchDemo\Observer\LogSearchQueryObserver;

class LogSearchQueryObserverTest extends TestCase
{
    private SearchEventLogger&MockObject $logger;
    private LogSearchQueryObserver $observer;

    protected function setUp(): void
    {
        $this->logger   = $this->createMock(SearchEventLogger::class);
        $this->observer = new LogSearchQueryObserver($this->logger);
    }

    public function testLogsQueryWithResults(): void
    {
        $query = $this->buildQueryMock('iphone case', 42, 1);

        $this->logger->expects($this->once())->method('log');

        $this->observer->execute($this->buildObserver($query));
    }

    public function testLogsZeroResultQuery(): void
    {
        $query = $this->buildQueryMock('iphon caes', 0, 1);

        $this->logger->expects($this->once())->method('log');

        $this->observer->execute($this->buildObserver($query));
    }

    public function testSkipsEmptyQueryText(): void
    {
        $query = $this->buildQueryMock('   ', 0, 1);

        $this->logger->expects($this->never())->method('log');

        $this->observer->execute($this->buildObserver($query));
    }

    public function testSkipsNonQueryDataObject(): void
    {
        $observer = $this->createMock(Observer::class);
        $observer->method('getData')->with('data_object')->willReturn(new \stdClass());

        $this->logger->expects($this->never())->method('log');

        $this->observer->execute($observer);
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function buildQueryMock(string $text, int $numResults, int $storeId): Query&MockObject
    {
        $query = $this->createMock(Query::class);
        $query->method('getQueryText')->willReturn($text);
        $query->method('getNumResults')->willReturn($numResults);
        $query->method('getStoreId')->willReturn($storeId);
        return $query;
    }

    private function buildObserver(Query $query): Observer&MockObject
    {
        $observer = $this->createMock(Observer::class);
        $observer->method('getData')->with('data_object')->willReturn($query);
        return $observer;
    }
}
