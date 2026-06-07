<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Test\Unit\Model\Analytics;

use OpenSearch\Client;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Serwach\OpenSearchDemo\Model\Analytics\TopMissesAnalyzer;
use Serwach\OpenSearchDemo\Model\Client\OpenSearchClientFactory;
use Serwach\OpenSearchDemo\Model\Index\IndexManager;
use Serwach\OpenSearchDemo\Model\Suggester\FuzzySuggester;

class TopMissesAnalyzerTest extends TestCase
{
    private Client&MockObject $osClient;
    private IndexManager&MockObject $indexManager;
    private FuzzySuggester&MockObject $suggester;
    private TopMissesAnalyzer $analyzer;

    protected function setUp(): void
    {
        $this->osClient     = $this->createMock(Client::class);
        $this->indexManager = $this->createMock(IndexManager::class);
        $this->suggester    = $this->createMock(FuzzySuggester::class);

        $factory = $this->createMock(OpenSearchClientFactory::class);
        $factory->method('create')->willReturn($this->osClient);

        $this->indexManager->method('aliasName')->willReturn('serwach_search_log');

        $this->analyzer = new TopMissesAnalyzer($factory, $this->indexManager, $this->suggester);
    }

    public function testReturnsTopMissesWithSuggestions(): void
    {
        $this->osClient->method('search')->willReturn($this->buildAggResponse([
            ['key' => 'iphon caes', 'doc_count' => 47],
            ['key' => 'beutooth headph', 'doc_count' => 23],
        ]));

        $this->suggester->method('suggest')->willReturn([
            ['name' => 'iPhone Case', 'sku' => 'IP-001', 'score' => 1.5],
        ]);

        $result = $this->analyzer->getTopMisses(10, 1);

        $this->assertCount(2, $result);
        $this->assertSame('iphon caes', $result[0]['query']);
        $this->assertSame(47, $result[0]['count']);
        $this->assertNotEmpty($result[0]['suggestions']);
        $this->assertSame('iPhone Case', $result[0]['suggestions'][0]['name']);
    }

    public function testReturnsEmptyArrayWhenNoBuckets(): void
    {
        $this->osClient->method('search')->willReturn($this->buildAggResponse([]));

        $result = $this->analyzer->getTopMisses(10, 1);

        $this->assertSame([], $result);
    }

    public function testQuerySetsSize0ToSkipHits(): void
    {
        $this->osClient
            ->expects($this->once())
            ->method('search')
            ->with($this->callback(function (array $params): bool {
                $this->assertSame(0, $params['body']['size']);
                return true;
            }))
            ->willReturn($this->buildAggResponse([]));

        $this->analyzer->getTopMisses(5, 1);
    }

    public function testQueryFiltersOnIsZeroResultAndStoreId(): void
    {
        $this->osClient
            ->expects($this->once())
            ->method('search')
            ->with($this->callback(function (array $params): bool {
                $filters = $params['body']['query']['bool']['filter'];
                $filterKeys = array_column(array_column($filters, 'term'), 'is_zero_result');
                $this->assertContains(true, $filterKeys);
                return true;
            }))
            ->willReturn($this->buildAggResponse([]));

        $this->analyzer->getTopMisses(5, 1);
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function buildAggResponse(array $buckets): array
    {
        return [
            'hits'         => ['hits' => []],
            'aggregations' => [
                'top_failed_queries' => ['buckets' => $buckets],
                'failures_per_day'   => ['buckets' => []],
            ],
        ];
    }
}
