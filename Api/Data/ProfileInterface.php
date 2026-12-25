<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Api\Data;

/** Public metadata and optional settings for a saved profile. */
interface ProfileInterface
{
    /** @return int */
    public function getId(): int;

    /** @return int */
    public function getRevision(): int;

    /** @return string */
    public function getName(): string;

    /** @return int */
    public function getStoreId(): int;

    /** @return string */
    public function getChannel(): string;

    /** @return string */
    public function getFormat(): string;

    /** @return string|null */
    public function getDefinitionJson(): ?string;
}
