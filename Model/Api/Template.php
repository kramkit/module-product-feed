<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Api;

use KramKit\ProductFeed\Api\Data\TemplateInterface;

final class Template implements TemplateInterface
{
    public function __construct(private readonly string $code, private readonly array $entry)
    {
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getLabel(): string
    {
        return $this->entry['label'];
    }

    public function getDescription(): string
    {
        return $this->entry['description'];
    }

    public function getFormat(): string
    {
        return $this->entry['format'];
    }

    public function getSupport(): string
    {
        return $this->entry['support'];
    }

    public function getScope(): string
    {
        return $this->entry['scope'];
    }

    public function getDirectFormats(): array
    {
        return $this->entry['direct_formats'];
    }
}
