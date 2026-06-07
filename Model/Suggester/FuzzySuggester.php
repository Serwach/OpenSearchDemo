<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Model\Suggester;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Serwach\OpenSearchDemo\Model\Client\OpenSearchClientFactory;

/**
 * Finds product names that are similar to a (possibly misspelled) query.
 *
 * FUZZY QUERY CONCEPTS TAUGHT HERE
 * ──────────────────────────────────
 * • multi_match  — search across multiple fields in a single query clause.
 * • fields + boost  — "name^3" means a match in the name field is 3× more
 *   relevant than a match in the description field.
 * • fuzziness: AUTO — OpenSearch automatically picks an edit-distance
 *   (Levenshtein) tolerance based on token length:
 *     length 1-2  → 0 edits (exact)
 *     length 3-5  → 1 edit  (1 char insert/delete/substitute/transpose)
 *     length 6+   → 2 edits
 *   "iphon" matches "iphone" (1 edit); "beutooth" matches "bluetooth" (2 edits).
 * • prefix_length — the first N characters must match exactly. This prevents
 *   "cat" matching "hat" when prefix_length=1.
 * • _score — every matching document gets a relevance score. Higher score = better
 *   match. We return results ordered by descending score.
 * • _source — the list of fields we want returned. Fetching less data is faster.
 *
 * WHY WE QUERY MAGENTO'S CATALOG INDEX DIRECTLY
 * ────────────────────────────────────────────────
 * Magento's catalog search reindex populates a product index whose alias follows
 * the pattern  {index_prefix}_product_{store_id}  (e.g. magento2_product_1).
 * We read the prefix from Magento config so the query always targets the right
 * index regardless of environment.
 */
class FuzzySuggester
{
    private const CONFIG_INDEX_PREFIX = 'catalog/search/opensearch_index_prefix';

    /** Maximum number of suggestions to return. */
    private const MAX_SUGGESTIONS = 5;

    public function __construct(
        private readonly OpenSearchClientFactory $clientFactory,
        private readonly ScopeConfigInterface $scopeConfig
    ) {}

    /**
     * Returns up to MAX_SUGGESTIONS product name suggestions for the given query.
     *
     * Each item in the returned array:
     *   ['name' => string, 'sku' => string, 'score' => float]
     *
     * An empty array means no similar products were found.
     */
    public function suggest(string $query, int $storeId = 1): array
    {
        $indexAlias = $this->resolveProductIndexAlias($storeId);

        $response = $this->clientFactory->create()->search([
            'index' => $indexAlias,
            'body'  => [
                // We only care about relevance scores and field values — no need
                // for aggregations or highlighting here.
                'size'    => self::MAX_SUGGESTIONS,
                '_source' => ['name', 'sku'],
                'query'   => [
                    // multi_match lets us search several fields at once.
                    'multi_match' => [
                        'query'         => $query,
                        'fields'        => [
                            'name^3',   // product name is 3× more important
                            'sku^2',    // SKU is 2× more important
                            'description',
                        ],
                        'type'          => 'best_fields',
                        'fuzziness'     => 'AUTO',
                        'prefix_length' => 1,   // first char must be exact
                        'operator'      => 'or', // any matching token scores the doc
                    ],
                ],
            ],
        ]);

        return $this->extractSuggestions($response);
    }

    private function resolveProductIndexAlias(int $storeId): string
    {
        $prefix = $this->scopeConfig->getValue(self::CONFIG_INDEX_PREFIX) ?? 'magento2';
        // Use wildcard so this works even if the versioned alias hasn't been
        // set up yet (e.g. catalog:search:reindex was never run in this env).
        return sprintf('%s_product_%d*', $prefix, $storeId);
    }

    private function extractSuggestions(array $response): array
    {
        $hits = $response['hits']['hits'] ?? [];
        $suggestions = [];

        foreach ($hits as $hit) {
            $suggestions[] = [
                'name'  => $hit['_source']['name'] ?? '(no name)',
                'sku'   => $hit['_source']['sku']  ?? '',
                'score' => round((float) $hit['_score'], 4),
            ];
        }

        return $suggestions;
    }
}
