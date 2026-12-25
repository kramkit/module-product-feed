<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

/** An immutable validation result shared by coverage accounting and the writer for one exact layout. */
final class AuditedRow
{
    private function __construct(
        public readonly array $findings,
        public readonly array $valid,
        private readonly string $channel,
        private readonly string $format,
        private readonly string $layout,
        private readonly array $output
    ) {
    }

    public static function check(Auditor $auditor, array $row, string $channel, string $format, string $layout): self
    {
        $valid = [];
        $findings = $auditor->inspect($row, $channel, $layout, $format, $valid);
        // Single-price destinations can source a discount even when sale_price is absent from the layout.
        $output = Fields::usesCurrentPrice($channel)
            ? array_intersect_key(Fields::forOutput($row, $channel), Layout::resolve($channel, $format, $layout)['fields'])
            : Fields::canonicalOrder($valid);
        return new self($findings, $valid, $channel, $format, $layout, $output);
    }

    public function output(string $channel, string $format, string $layout): array
    {
        if ($this->channel !== $channel || $this->format !== $format || $this->layout !== $layout) {
            throw new \LogicException('The validated offer belongs to a different feed layout.');
        }
        return $this->output;
    }
}
