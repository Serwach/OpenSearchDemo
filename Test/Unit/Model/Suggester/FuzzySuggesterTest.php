<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Test\Unit\Model\Suggester;

use Magento\Framework\App\Config\ScopeConfigInterface;
use OpenSearch\Client;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Serwach\OpenSearchDemo\Model\Client\OpenSearchClientFactory;
use Serwach\OpenSearchDemo\Model\Suggester\FuzzySuggester;

class FuzzySuggesterTest extends TestCase
{
    private Client&MockObject $osClient;
    private ScopeConfigInterface&MockObject $scopeConfig;
    private FuzzySuggester $suggester;

    protected function setUp(): void
    {
        $this->osClient    = $this->createMock(Client::class);
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);

        $factory = $this->createMock(OpenSearchClientFactory::class);
        $factory->method('create')->willReturn($this->osClient);

        $this->scopeConfig->method('getValue')->willReturn('magento2');

        $this->suggester = new FuzzySuggester($factory, $this->scopeConfig);
    }

    public function testReturnsSuggestionsFromHits(): void
    {
        $this->osClient->method('search')->willReturn([
            'hits' => [
                'hits' => [
                    ['_source' => ['name' => 'iPhone Case', 'sku' => 'IP-001'], '_score' => 1.5],
                    ['_source' => ['name' => 'iPhone Cover', 'sku' => 'IP-002'], '_score' => 1.1],
                ],
            ],
        ]);

        $result = $this->suggester->suggest('iphon caes');

        $this->assertCount(2, $result);
        $this->assertSame('iPhone Case', $result[0]['name']);
        $this->assertSame('IP-001', $result[0]['sku']);
        $this->assertSame(1.5, $result[0]['score']);
    }

    public function testReturnsEmptyArrayWhenNoHits(): void
    {
        $this->osClient->method('search')->willReturn(['hits' => ['hits' => []]]);

        $result = $this->suggester->suggest('xyz_nonexistent');

        $this->assertSame([], $result);
    }

    public function testQueryContainsFuzzyWithAutoFuzziness(): void
    {
        $this->osClient
            ->expects($this->once())
            ->method('search')
            ->with($this->callback(function (array $params): bool {
                $multiMatch = $params['body']['query']['multi_match'];
                $this->assertSame('AUTO', $multiMatch['fuzziness']);
                $this->assertContains('name^3', $multiMatch['fields']);
                $this->assertSame(1, $multiMatch['prefix_length']);
                return true;
            }))
            ->willReturn(['hits' => ['hits' => []]]);

        $this->suggester->suggest('laptop');
    }

    public function testIndexAliasUsesConfiguredPrefix(): void
    {
        $this->scopeConfig
            ->method('getValue')
            ->with('catalog/search/opensearch_index_prefix')
            ->willReturn('myshop');

        $factory = $this->createMock(OpenSearchClientFactory::class);
        $client  = $this->createMock(Client::class);
        $factory->method('create')->willReturn($client);

        $client
            ->expects($this->once())
            ->method('search')
            ->with($this->callback(function (array $params): bool {
                $this->assertStringStartsWith('myshop_product_1', $params['index']);
                return true;
            }))
            ->willReturn(['hits' => ['hits' => []]]);

        $suggester = new FuzzySuggester($factory, $this->scopeConfig);
        $suggester->suggest('test', 1);
    }
}
