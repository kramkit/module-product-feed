<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Api;

use KramKit\ProductFeed\Api\Data\ProfilePageInterface;
use KramKit\ProductFeed\Api\Data\TemplatePageInterface;

final class Page implements ProfilePageInterface, TemplatePageInterface
{
    public function __construct(
        private readonly array $items,
        private readonly int $page,
        private readonly int $pageSize,
        private readonly int $totalCount
    ) {
    }

    public function getItems(): array
    {
        return $this->items;
    }

    public function getPage(): int
    {
        return $this->page;
    }

    public function getPageSize(): int
    {
        return $this->pageSize;
    }

    public function getTotalCount(): int
    {
        return $this->totalCount;
    }
}
