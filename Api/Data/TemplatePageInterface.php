<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Api\Data;

interface TemplatePageInterface
{
    /** @return \KramKit\ProductFeed\Api\Data\TemplateInterface[] */
    public function getItems(): array;

    /** @return int */
    public function getPage(): int;

    /** @return int */
    public function getPageSize(): int;

    /** @return int */
    public function getTotalCount(): int;
}
