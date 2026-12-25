<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Api\Data;

/** An operation's state and its optional JSON report. */
interface ResultInterface
{
    /** @return int */
    public function getProfileId(): int;

    /** @return int */
    public function getRevision(): int;

    /** @return string */
    public function getStatus(): string;

    /** @return string|null */
    public function getDetailsJson(): ?string;
}
