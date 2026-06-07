<?php

declare(strict_types=1);

namespace Serwach\OpenSearchDemo\Model;

use Serwach\OpenSearchDemo\Api\Data\SearchLogEntryInterface;

class SearchLogEntry implements SearchLogEntryInterface
{
    private string $queryText   = '';
    private int    $numResults  = 0;
    private int    $storeId     = 1;
    private string $searchedAt  = '';

    public function getQueryText(): string
    {
        return $this->queryText;
    }

    public function setQueryText(string $queryText): self
    {
        $this->queryText = $queryText;
        return $this;
    }

    public function getNumResults(): int
    {
        return $this->numResults;
    }

    public function setNumResults(int $numResults): self
    {
        $this->numResults = $numResults;
        return $this;
    }

    public function getStoreId(): int
    {
        return $this->storeId;
    }

    public function setStoreId(int $storeId): self
    {
        $this->storeId = $storeId;
        return $this;
    }

    public function getSearchedAt(): string
    {
        return $this->searchedAt;
    }

    public function setSearchedAt(string $searchedAt): self
    {
        $this->searchedAt = $searchedAt;
        return $this;
    }

    public function isZeroResult(): bool
    {
        return $this->numResults === 0;
    }
}
