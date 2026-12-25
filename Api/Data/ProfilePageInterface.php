<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Api\Data;

interface ProfilePageInterface
{
    /** @return \KramKit\ProductFeed\Api\Data\ProfileInterface[] */
    public function getItems(): array;

    /** @return int */
    public function getPage(): int;

    /** @return int */
    public function getPageSize(): int;

    /** @return int */
    public function getTotalCount(): int;
}
