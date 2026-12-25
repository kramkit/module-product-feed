<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Api;

use KramKit\ProductFeed\Api\Data\ResultInterface;

final class Result implements ResultInterface
{
    public function __construct(
        private readonly int $profileId,
        private readonly int $revision,
        private readonly string $status,
        private readonly ?array $details = null
    ) {
    }

    public static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function getProfileId(): int
    {
        return $this->profileId;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getDetailsJson(): ?string
    {
        return $this->details === null ? null : self::encode($this->details);
    }
}
