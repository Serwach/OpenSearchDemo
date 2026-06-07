<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Model\Index;

/**
 * Defines the name, settings, and mapping of the custom search-log index.
 *
 * MAPPING CONCEPTS TAUGHT HERE
 * ─────────────────────────────
 * • text   — full-text field, analysed at index and query time.
 * • keyword — exact-value field, used for aggregations and filters. Not analyzed.
 * • integer / boolean / date — numeric / boolean / date types with no analysis.
 * • multi-field  — a single source field stored under multiple representations
 *   (e.g. query_text as text for search AND as keyword for aggregation).
 * • copy_to — values are copied to a hidden field so you can search all of them
 *   with a single query. We use it to build a catch-all "search_text" field.
 *
 * ANALYZER CONCEPTS TAUGHT HERE
 * ──────────────────────────────
 * • standard   — splits on whitespace/punctuation, lowercases. Good for most text.
 * • stop       — filter removes common English stopwords (the, a, is…).
 * • snowball    — stems words to their root (running → run, searches → search).
 * • edge_ngram — generates prefixes from 2 to 20 characters. Enables autocomplete:
 *   "sea" matches "searches", "search", "sea". Stored only at index time; at
 *   query time we use the plain "standard" analyzer so we don't ngram the query.
 */
class IndexDefinition
{
    public const INDEX_NAME = 'serwach_search_log';

    public function getSettings(): array
    {
        return [
            'settings' => [
                'number_of_shards'   => 1,
                'number_of_replicas' => 0,
                'analysis' => [
                    'tokenizer' => [
                        // Generates prefix tokens: "iph" → ["ip", "iph"]
                        'edge_ngram_tokenizer' => [
                            'type'        => 'edge_ngram',
                            'min_gram'    => 2,
                            'max_gram'    => 20,
                            'token_chars' => ['letter', 'digit'],
                        ],
                    ],
                    'analyzer' => [
                        // Used at INDEX TIME for the query_text field.
                        // Produces: lowercase + stop-words removed + stemmed tokens.
                        'search_log_analyzer' => [
                            'type'      => 'custom',
                            'tokenizer' => 'standard',
                            'filter'    => ['lowercase', 'stop', 'snowball'],
                        ],
                        // Used at INDEX TIME for the autocomplete sub-field.
                        // Produces ngram tokens so prefix queries are fast.
                        'autocomplete_index_analyzer' => [
                            'type'      => 'custom',
                            'tokenizer' => 'edge_ngram_tokenizer',
                            'filter'    => ['lowercase'],
                        ],
                        // Used at QUERY TIME for autocomplete.
                        // We do NOT ngram the user's query — that would match too broadly.
                        'autocomplete_search_analyzer' => [
                            'type'      => 'custom',
                            'tokenizer' => 'standard',
                            'filter'    => ['lowercase'],
                        ],
                    ],
                ],
            ],
            'mappings' => [
                'properties' => [
                    // text  → full-text search with stemming/stop-words
                    // .keyword → exact match, used for terms aggregation
                    // .autocomplete → prefix search (edge ngrams)
                    'query_text' => [
                        'type'     => 'text',
                        'analyzer' => 'search_log_analyzer',
                        'copy_to'  => 'search_all',
                        'fields'   => [
                            'keyword' => [
                                'type'         => 'keyword',
                                'ignore_above' => 256,
                            ],
                            'autocomplete' => [
                                'type'            => 'text',
                                'analyzer'        => 'autocomplete_index_analyzer',
                                'search_analyzer' => 'autocomplete_search_analyzer',
                            ],
                        ],
                    ],

                    // Hidden catch-all field populated by copy_to.
                    // No need to send it explicitly — OpenSearch fills it automatically.
                    'search_all' => [
                        'type'     => 'text',
                        'analyzer' => 'search_log_analyzer',
                    ],

                    // integer because num_results can be 0, small, or large.
                    'num_results' => ['type' => 'integer'],

                    // keyword because we only ever filter/bucket by store_id exactly.
                    'store_id' => ['type' => 'keyword'],

                    // date enables date-histogram aggregations (trend over time).
                    'searched_at' => ['type' => 'date'],

                    // boolean for cheap, fast filter: "give me only zero-result searches"
                    'is_zero_result' => ['type' => 'boolean'],
                ],
            ],
        ];
    }
}
