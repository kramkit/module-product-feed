<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Api;

use KramKit\ProductFeed\Api\Data\ProfileInterface;

final class Profile implements ProfileInterface
{
    public const INLINE_DATA = ['supplement_data' => true, 'supplement_copy_data' => true, 'listing_data' => true];

    public function __construct(private readonly array $row, private readonly bool $includeDefinition = false)
    {
    }

    public function getId(): int
    {
        return (int)$this->row['id'];
    }

    public function getRevision(): int
    {
        return (int)$this->row['revision'];
    }

    public function getName(): string
    {
        return $this->row['definition']['name'];
    }

    public function getStoreId(): int
    {
        return (int)$this->row['definition']['store_id'];
    }

    public function getChannel(): string
    {
        return $this->row['definition']['channel'];
    }

    public function getFormat(): string
    {
        return $this->row['definition']['format'];
    }

    public function getDefinitionJson(): ?string
    {
        return $this->includeDefinition
            ? Result::encode(array_diff_key($this->row['definition'], self::INLINE_DATA))
            : null;
    }
}
