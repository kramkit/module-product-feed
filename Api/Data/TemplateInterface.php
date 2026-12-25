<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Api\Data;

interface TemplateInterface
{
    /** @return string */
    public function getCode(): string;

    /** @return string */
    public function getLabel(): string;

    /** @return string */
    public function getDescription(): string;

    /** @return string */
    public function getFormat(): string;

    /** @return string */
    public function getSupport(): string;

    /** @return string */
    public function getScope(): string;

    /** @return string[] */
    public function getDirectFormats(): array;
}
