# Serwach_OpenSearchDemo

A learning-focused Magento 2 module that demonstrates **OpenSearch** by solving a real e-commerce problem: **"dead search" — zero-result queries**.

When a customer types a misspelled product name (e.g. "iphon caes") they get 0 results and leave. This module:

1. Logs every search query (+ result count) to a **custom OpenSearch index** with a proper mapping.
2. Uses a **fuzzy multi-field query** to find similar products even with typos.
3. Runs **aggregation queries** to surface the most-common failed searches, each enriched with product suggestions.

---

## Table of Contents

1. [Core Concepts](#1-core-concepts)
2. [Architecture & Flow](#2-architecture--flow)
3. [OpenSearch Concepts Taught](#3-opensearch-concepts-taught)
4. [Module Structure](#4-module-structure)
5. [Installation](#5-installation)
6. [Usage](#6-usage)
7. [Running Tests](#7-running-tests)
8. [Extending the Module](#8-extending-the-module)

---

## 1. Core Concepts

### Why OpenSearch?

MySQL `LIKE '%query%'` and even Magento's default search have real limitations:

| Problem | MySQL LIKE | OpenSearch |
|---|---|---|
| Typo tolerance ("iphon") | ✗ | ✓ (fuzzy queries) |
| Relevance ranking | ✗ | ✓ (BM25 scoring) |
| Field weighting | ✗ | ✓ (boost) |
| Aggregations / analytics | Slow full-scan | ✓ (fast, in-memory) |
| Autocomplete | ✗ | ✓ (edge ngrams) |

### The "Dead Search" Problem

```
Customer types: "beutooth headphns"
                        │
             Magento exact search
                        │
                  0 results  ←── customer bounces, revenue lost
```

With this module:

```
Customer types: "beutooth headphns"
                        │
     1. Observer logs event to serwach_search_log
                        │
     2. FuzzySuggester queries catalog index:
        multi_match + fuzziness:AUTO
                        │
        ┌────────────────────────────────────┐
        │  "Bluetooth Headphones"  score 1.8 │
        │  "Bluetooth Speaker"     score 1.2 │
        └────────────────────────────────────┘
                        │
     3. TopMissesAnalyzer shows trends to shop owner
        → owner adds "beutooth" as a search synonym
```

---

## 2. Architecture & Flow

```
┌───────────────────────────────────────────────────────────────────────────┐
│                         MAGENTO STOREFRONT                                │
│                                                                           │
│   Customer searches → Magento saves Query to DB                          │
│         │                                                                 │
│         │  event: catalogsearch_query_save_after                         │
│         ▼                                                                 │
│   LogSearchQueryObserver::execute()                                       │
│         │  builds SearchLogEntry (queryText, numResults, storeId, time)  │
│         ▼                                                                 │
│   SearchEventLogger::log()                                                │
│         │  calls OpenSearch\Client::index()                              │
│         │  index = serwach_search_log (alias → serwach_search_log_v1)   │
│         ▼                                                                 │
└─────────┼─────────────────────────────────────────────────────────────────┘
          │  HTTP POST /_doc
          ▼
┌───────────────────────────────────────────────────────────────────────────┐
│                         OPENSEARCH                                        │
│                                                                           │
│   Index: serwach_search_log_v1   (alias: serwach_search_log)            │
│   ┌─────────────────────────────────────────────────────────────┐        │
│   │ { query_text: "iphon caes", num_results: 0,                 │        │
│   │   store_id: "1", searched_at: "2025-05-13T14:30:00Z",      │        │
│   │   is_zero_result: true }                                    │        │
│   └─────────────────────────────────────────────────────────────┘        │
│                                                                           │
│   Index: magento2_product_1_v*  (Magento's catalog index)               │
│   ┌─────────────────────────────────────────────────────────────┐        │
│   │ { name: "iPhone Case", sku: "IP-001", description: "..." } │        │
│   └─────────────────────────────────────────────────────────────┘        │
└───────────────────────────────────────────────────────────────────────────┘
          ▲
          │  TopMissesCommand queries both indices
          │
┌─────────────────────────────────┐
│  bin/magento                    │
│  serwach:opensearch:top-misses  │
│                                 │
│  ┌──────────────────────────────────────────────────────────┐  │
│  │ #  Query           Searches  Suggestions                 │  │
│  │ 1  "iphon caes"   47        iPhone Case (score 1.83)    │  │
│  │ 2  "beutooth..."  23        Bluetooth Headphones (1.71) │  │
│  └──────────────────────────────────────────────────────────┘  │
└─────────────────────────────────┘
```

---

## 3. OpenSearch Concepts Taught

### 3.1 Custom Index with Explicit Mapping

Magento's catalog index is managed by Magento itself. We create a **second custom index** for analytics. This teaches you what happens "under the hood" when Magento runs `indexer:reindex`.

#### Field Types

| Type | Use case | Analyzed? |
|---|---|---|
| `text` | Full-text search (product names, descriptions) | Yes |
| `keyword` | Exact match, grouping, aggregations | No |
| `integer` | Numeric range queries | N/A |
| `boolean` | Binary filter (is_zero_result) | N/A |
| `date` | Time-based queries and histograms | N/A |

#### Multi-fields (`.keyword`, `.autocomplete`)

```
"query_text": "iphon caes"
       │
       ├── query_text        (text, analyzed)  → full-text search
       ├── query_text.keyword (keyword)         → aggregation: exact bucket
       └── query_text.autocomplete (text)       → prefix/autocomplete search
```

The same source value is indexed three ways simultaneously. No extra storage of the original is needed — OpenSearch derives all sub-fields from one input.

#### `copy_to`

```json
"query_text": { "copy_to": "search_all" }
```

Values from `query_text` are automatically copied to `search_all`. This hidden catch-all field lets you `multi_match` across many fields as if they were one. You never need to set `search_all` explicitly when indexing.

### 3.2 Custom Analyzers

An **analyzer** is a pipeline: `char_filter → tokenizer → token_filter`.

```
Input: "iPhones & Cases!"
           │
    ┌──────▼──────────────────────────────┐
    │  standard tokenizer                 │
    │  splits on whitespace/punctuation   │
    └──────┬──────────────┬──────────────┘
           ▼              ▼
       "iPhones"       "Cases"
           │              │
    ┌──────▼──────────────▼──────────────┐
    │  lowercase filter                   │
    └──────┬──────────────┬──────────────┘
           ▼              ▼
        "iphones"       "cases"
           │              │
    ┌──────▼──────────────▼──────────────┐
    │  stop filter  (removes "the","a"..) │
    │  snowball filter (stems tokens)     │
    └──────┬──────────────┬──────────────┘
           ▼              ▼
         "iphon"        "case"       ← what is actually stored in the index
```

#### Edge Ngram — autocomplete

```
Input: "iphone"
       │
  edge_ngram(min=2, max=6):
       │
  ["ip", "iph", "ipho", "iphon", "iphone"]
```

At **query time** we switch to the standard analyzer (NOT edge_ngram). If we used edge_ngrams on the query too, then "ip" would generate ["ip"] and match anything starting with "ip" — too broad.

### 3.3 Fuzzy Queries — Typo Tolerance

```json
{
  "multi_match": {
    "query": "iphon caes",
    "fields": ["name^3", "sku^2", "description"],
    "fuzziness": "AUTO",
    "prefix_length": 1
  }
}
```

| Parameter | Meaning |
|---|---|
| `fuzziness: AUTO` | 0 edits for 1-2 chars, 1 edit for 3-5 chars, 2 edits for 6+ chars |
| `prefix_length: 1` | First character must match exactly (prevents "cat"↔"hat") |
| `name^3` | Matches in `name` are 3× more relevant than in `description` |
| `best_fields` | Score is taken from the best-matching field, not combined |

**Edit distance (Levenshtein):** minimum number of single-character operations (insert, delete, substitute, transpose) needed to transform one string into another.

```
"iphon" → "iphone":  insert "e"    = 1 edit ✓ (AUTO allows 1 for 5-char token)
"caes"  → "case":    transpose ae  = 1 edit ✓
"beutooth" → "bluetooth": 2 edits  ✓ (AUTO allows 2 for 8-char token)
```

### 3.4 Aggregations

Aggregations are like SQL `GROUP BY` + aggregate functions, computed in memory on the inverted index — extremely fast.

```json
{
  "size": 0,
  "query": { "bool": { "filter": [{"term": {"is_zero_result": true}}] } },
  "aggs": {
    "top_failed_queries": {
      "terms": { "field": "query_text.keyword", "size": 10 }
    },
    "failures_per_day": {
      "date_histogram": { "field": "searched_at", "calendar_interval": "day" }
    }
  }
}
```

**Why `size: 0`?** We only care about aggregation results, not individual documents. Setting `size: 0` skips the "hits" phase entirely → faster response, less bandwidth.

**Why `query_text.keyword` not `query_text`?** The analyzed `query_text` field is split into tokens at index time. Aggregating on it would bucket `"iphon"` and `"case"` separately instead of `"iphon caes"` as a phrase. The `.keyword` sub-field stores the full unanalyzed value — exactly what we want for grouping.

#### Two aggregations in one request

`top_failed_queries` (terms) and `failures_per_day` (date_histogram) run **in parallel inside a single OpenSearch request**. OpenSearch scans documents once and feeds them to both aggregations simultaneously. This is far more efficient than two separate requests.

### 3.5 Index Aliases — Zero-Downtime Reindexing

```
serwach_search_log  (alias)
        │
        └──► serwach_search_log_v1  (physical index)
```

All application code writes to and reads from the **alias**. When you need to change the mapping (add a field, change an analyzer):

```
1. Create serwach_search_log_v2 with new mapping
2. POST /_reindex  (copy data from v1 → v2)
3. Atomic alias swap:
   { "actions": [
       { "remove": {"alias":"serwach_search_log", "index":"serwach_search_log_v1"} },
       { "add":    {"alias":"serwach_search_log", "index":"serwach_search_log_v2"} }
   ]}
4. Delete serwach_search_log_v1
```

No downtime. No code changes. This is exactly how Magento manages its own catalog index (`magento2_product_1_v1`, `_v2`, etc.).

---

## 4. Module Structure

```
Serwach/OpenSearchDemo/
├── Api/
│   └── Data/
│       └── SearchLogEntryInterface.php     ← data contract for a log entry
├── Console/Command/
│   ├── SetupIndexCommand.php               ← serwach:opensearch:setup
│   ├── TopMissesCommand.php                ← serwach:opensearch:top-misses
│   └── SuggestCommand.php                  ← serwach:opensearch:suggest
├── Model/
│   ├── Client/
│   │   └── OpenSearchClientFactory.php     ← builds OpenSearch\Client from config
│   ├── Index/
│   │   ├── IndexDefinition.php             ← mapping + analyzer settings
│   │   └── IndexManager.php                ← create/drop/alias index
│   ├── Logger/
│   │   └── SearchEventLogger.php           ← indexes one search event document
│   ├── Suggester/
│   │   └── FuzzySuggester.php              ← fuzzy multi_match against catalog index
│   ├── Analytics/
│   │   └── TopMissesAnalyzer.php           ← terms + date_histogram aggregations
│   └── SearchLogEntry.php                  ← concrete DTO
├── Observer/
│   └── LogSearchQueryObserver.php          ← listens to catalogsearch_query_save_after
├── Test/Unit/
│   ├── Model/
│   │   ├── Logger/SearchEventLoggerTest.php
│   │   ├── Suggester/FuzzySuggesterTest.php
│   │   └── Analytics/TopMissesAnalyzerTest.php
│   └── Observer/LogSearchQueryObserverTest.php
├── etc/
│   ├── di.xml                              ← CLI command registration
│   ├── events.xml                          ← observer registration
│   └── module.xml
├── registration.php
└── README.md
```

---

## 5. Installation

### Prerequisites

- Magento 2.4.4+ with `Magento_OpenSearch` module enabled
- OpenSearch 2.x running (already configured in `docker-compose.yml`)
- Catalog search engine set to `opensearch` in Admin → Stores → Config → Catalog → Catalog Search

### Enable the module

```bash
bin/magento module:enable Serwach_OpenSearchDemo
bin/magento setup:upgrade
bin/magento cache:flush
```

### Create the custom index

```bash
bin/magento serwach:opensearch:setup
```

This creates `serwach_search_log_v1` with the custom mapping and registers the alias `serwach_search_log`. You only need to do this once. If you change the mapping definition in `IndexDefinition.php`, re-run with `--force`.

### Reindex the product catalog (so FuzzySuggester has data)

```bash
bin/magento indexer:reindex catalogsearch_fulltext
```

---

## 6. Usage

### Step 1 — Generate search events

Go to the storefront and search for several things, including deliberate misspellings:

```bash
# Or simulate by visiting the storefront URL, e.g.:
# http://localhost/catalogsearch/result/?q=iphon+caes
# http://localhost/catalogsearch/result/?q=beutooth+headphns
# http://localhost/catalogsearch/result/?q=laptop+bag
```

### Step 2 — Test fuzzy suggestions for a single query

```bash
bin/magento serwach:opensearch:suggest "iphon caes"
bin/magento serwach:opensearch:suggest "beutooth headphns"
bin/magento serwach:opensearch:suggest "lapttop"
```

Example output:

```
 Fuzzy suggestions for: "iphon caes" (store #1)
 ─────────────────────────────────────────────
  Rank  Product name       SKU       Relevance score
  1     iPhone Case        IP-001    1.8324
  2     iPhone Cover       IP-002    1.3211
  3     Phone Case         PHC-99    0.9871

 Score explanation:
   Higher = better match. OpenSearch uses TF/IDF + BM25 + fuzziness.
   Fields searched: name (weight ×3), sku (weight ×2), description (weight ×1)
   Fuzziness: AUTO (1 edit for 3-5 chars, 2 edits for 6+ chars)
```

### Step 3 — Analyze all zero-result searches

```bash
bin/magento serwach:opensearch:top-misses
bin/magento serwach:opensearch:top-misses --limit=20 --store=2
```

Example output:

```
 Top 10 Zero-Result Searches — Store #1
 ═══════════════════════════════════════
  #   Search query          Searches  Fuzzy suggestions
  1   "iphon caes"          47        iPhone Case (score 1.83)
                                      iPhone Cover (score 1.32)
  2   "beutooth headphns"   23        Bluetooth Headphones (score 1.71)
  3   "lapttop bag"         18        Laptop Bag (score 1.55)

 Daily failure trend (date_histogram aggregation)
 ─────────────────────────────────────────────────
  Date        Zero-result searches
  2025-05-11  34
  2025-05-12  67
  2025-05-13  28
```

---

## 7. Running Tests

```bash
# All module tests
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist \
    app/code/Serwach/OpenSearchDemo/Test/Unit

# Individual test files
vendor/bin/phpunit app/code/Serwach/OpenSearchDemo/Test/Unit/Observer/LogSearchQueryObserverTest.php
vendor/bin/phpunit app/code/Serwach/OpenSearchDemo/Test/Unit/Model/Logger/SearchEventLoggerTest.php
vendor/bin/phpunit app/code/Serwach/OpenSearchDemo/Test/Unit/Model/Suggester/FuzzySuggesterTest.php
vendor/bin/phpunit app/code/Serwach/OpenSearchDemo/Test/Unit/Model/Analytics/TopMissesAnalyzerTest.php
```

All tests are **unit tests** — they mock the `OpenSearch\Client` and do not need a running OpenSearch server.

---

## 8. Extending the Module

| Feature | How |
|---|---|
| Show suggestions on storefront | Create a custom search results block that calls `FuzzySuggester` when Magento returns 0 results |
| Async logging (production-safe) | Move `SearchEventLogger::log()` call into a RabbitMQ queue (see `Serwach_RabbitMqDemo`) |
| Search synonyms from misses | Read `TopMissesAnalyzer::getTopMisses()` output and auto-generate `Magento_Search` synonym entries |
| Bulk reindex of historical data | Read `catalogsearch_query` table, build a bulk body, call `OpenSearch\Client::bulk()` |
| Phrase-match aggregation | Change `terms` agg field to `query_text` (analyzed) + add `significant_terms` agg to find unusual patterns |
| Kibana / OpenSearch Dashboards | Point it at the OpenSearch container and create a dashboard on the `serwach_search_log` index |
