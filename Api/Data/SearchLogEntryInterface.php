<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Api\Data;

/**
 * Represents one search-query event that will be indexed in OpenSearch.
 *
 * @api
 */
interface SearchLogEntryInterface
{
    public function getQueryText(): string;

    public function setQueryText(string $queryText): self;

    public function getNumResults(): int;

    public function setNumResults(int $numResults): self;

    public function getStoreId(): int;

    public function setStoreId(int $storeId): self;

    /** ISO-8601 timestamp, e.g. "2025-05-13T14:30:00Z" */
    public function getSearchedAt(): string;

    public function setSearchedAt(string $searchedAt): self;

    public function isZeroResult(): bool;
}
