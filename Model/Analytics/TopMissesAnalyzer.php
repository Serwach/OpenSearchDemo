<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Model\Analytics;

use Serwach\OpenSearchDemo\Model\Client\OpenSearchClientFactory;
use Serwach\OpenSearchDemo\Model\Index\IndexManager;
use Serwach\OpenSearchDemo\Model\Suggester\FuzzySuggester;

/**
 * Analyses the search-log index to find the most common zero-result queries
 * and attaches fuzzy product suggestions to each one.
 *
 * AGGREGATION CONCEPTS TAUGHT HERE
 * ──────────────────────────────────
 * OpenSearch aggregations are like SQL GROUP BY + aggregate functions, but far
 * more powerful because they can be nested and combined freely.
 *
 * • query (filter) — narrows the document set BEFORE aggregating.
 *   Here we filter for is_zero_result=true so we only count failed searches.
 *
 * • terms aggregation — groups documents by the value of a field and returns
 *   the top N buckets by document count.
 *   We use query_text.keyword (exact, not analyzed) so "iPhone" and "iphone"
 *   are separate buckets. If we used the analyzed "query_text" field, tokens
 *   like "iph" from the ngram analyzer would create nonsense buckets.
 *
 * • size (in aggregation) — how many top buckets to return. Default is 10.
 *
 * • doc_count — number of documents that fell into each bucket.
 *
 * • date_histogram aggregation (bonus) — groups documents by time interval.
 *   Useful for "how many failed searches per day this week?".
 *   calendar_interval: "day" means each bucket spans exactly one calendar day.
 *
 * WHY size: 0 IN THE TOP-LEVEL QUERY?
 * ─────────────────────────────────────
 * We set "size": 0 on the search request itself because we only want the
 * aggregation results, not individual matching documents ("hits"). Fetching hits
 * would waste bandwidth and CPU since we discard them anyway.
 */
class TopMissesAnalyzer
{
    public function __construct(
        private readonly OpenSearchClientFactory $clientFactory,
        private readonly IndexManager $indexManager,
        private readonly FuzzySuggester $suggester
    ) {}

    /**
     * Returns the top N most-searched queries that returned 0 results,
     * each enriched with fuzzy product suggestions.
     *
     * Return shape:
     *   [
     *     [
     *       'query'       => 'iphon caes',
     *       'count'       => 47,
     *       'suggestions' => [['name'=>'iPhone Case','sku'=>'IP-001','score'=>0.83], ...]
     *     ],
     *     ...
     *   ]
     */
    public function getTopMisses(int $limit = 10, int $storeId = 1): array
    {
        $response = $this->clientFactory->create()->search([
            'index' => $this->indexManager->aliasName(),
            'body'  => [
                // size: 0 → skip returning individual hit documents; we only need aggs.
                'size'  => 0,

                // Filter: only consider zero-result search events.
                'query' => [
                    'bool' => [
                        'filter' => [
                            ['term' => ['is_zero_result' => true]],
                            ['term' => ['store_id'       => (string) $storeId]],
                        ],
                    ],
                ],

                'aggs' => [
                    // AGGREGATION 1: top N distinct failed queries by occurrence count.
                    'top_failed_queries' => [
                        'terms' => [
                            // .keyword = exact, unanalyzed value → correct grouping
                            'field' => 'query_text.keyword',
                            'size'  => $limit,
                            // order by doc_count descending (most frequent first)
                            'order' => ['_count' => 'desc'],
                        ],
                    ],

                    // AGGREGATION 2 (bonus): daily histogram so you can see trends.
                    // This runs in parallel with top_failed_queries — both are
                    // computed in a single request to OpenSearch.
                    'failures_per_day' => [
                        'date_histogram' => [
                            'field'             => 'searched_at',
                            'calendar_interval' => 'day',
                            'format'            => 'yyyy-MM-dd',
                            // Skip days with 0 failed searches to keep output tidy.
                            'min_doc_count'     => 1,
                        ],
                    ],
                ],
            ],
        ]);

        return $this->buildResult($response, $storeId);
    }

    /**
     * Returns day-by-day failure counts from the last response's date_histogram.
     * Convenience helper for the CLI command to show a trend table.
     */
    public function getDailyTrend(int $storeId = 1): array
    {
        $response = $this->clientFactory->create()->search([
            'index' => $this->indexManager->aliasName(),
            'body'  => [
                'size'  => 0,
                'query' => [
                    'bool' => [
                        'filter' => [
                            ['term' => ['is_zero_result' => true]],
                            ['term' => ['store_id'       => (string) $storeId]],
                        ],
                    ],
                ],
                'aggs' => [
                    'failures_per_day' => [
                        'date_histogram' => [
                            'field'             => 'searched_at',
                            'calendar_interval' => 'day',
                            'format'            => 'yyyy-MM-dd',
                            'min_doc_count'     => 1,
                        ],
                    ],
                ],
            ],
        ]);

        $buckets = $response['aggregations']['failures_per_day']['buckets'] ?? [];
        $trend = [];
        foreach ($buckets as $bucket) {
            $trend[] = [
                'date'  => $bucket['key_as_string'],
                'count' => $bucket['doc_count'],
            ];
        }
        return $trend;
    }

    private function buildResult(array $response, int $storeId): array
    {
        $buckets = $response['aggregations']['top_failed_queries']['buckets'] ?? [];
        $result  = [];

        foreach ($buckets as $bucket) {
            $queryText   = $bucket['key'];
            $suggestions = $this->suggester->suggest($queryText, $storeId);

            $result[] = [
                'query'       => $queryText,
                'count'       => $bucket['doc_count'],
                'suggestions' => $suggestions,
            ];
        }

        return $result;
    }
}
