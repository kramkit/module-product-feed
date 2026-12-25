<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

final class Writer
{
    /** @var resource|null */
    private $stream = null;
    private string $channel;
    private string $sourceLayout;
    private string $family;
    private string $format;
    private array $layout;
    private array $transforms;
    private bool $firstRow;

    /** @param resource $stream */
    public function open($stream, string $channel, string $format, string $title, string $baseUrl, string $layout = ''): void
    {
        if ($this->stream !== null) {
            throw new LogicException((string)__('Close the current feed before opening another.'));
        }

        $resolved = Layout::resolve($channel, $format, $layout);
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException((string)__('Open a writable stream for the feed.'));
        }

        $this->format = $format;
        $this->channel = $channel;
        $this->family = Presets::get($channel)['family'];
        $this->layout = $resolved;
        $this->sourceLayout = $layout;
        $this->transforms = $this->valueTransforms();
        $this->firstRow = true;
        $this->stream = $stream;

        try {
            $header = match ($format) {
                'csv', 'tsv' => implode($resolved['delimiter'], Layout::columns($resolved)) . "\r\n",
                'json' => "[\n",
                'xml' => $this->xmlHeader($title, $baseUrl),
                default => '',
            };
            $this->writeChunk($header);
        } catch (Throwable $exception) {
            $this->stream = null;
            throw $exception;
        }
    }

    /** Return the validated canonical values used in the publication snapshot. */
    public function write(array|AuditedRow $row): array
    {
        if ($this->stream === null) {
            throw new LogicException((string)__('Open a feed before writing product rows.'));
        }

        $normalized = $row instanceof AuditedRow
            ? $row->output($this->channel, $this->format, $this->sourceLayout)
            : Fields::forOutput($row, $this->channel);
        $values = [];
        foreach ($this->layout['fields'] as $field => $label) {
            $values[$label] = isset($this->transforms[$field])
                ? $this->transformValue($field, $normalized) : ($normalized[$field] ?? '');
        }

        if ($this->layout['axon_dates']) {
            $values['salePriceStartDate'] = $values['salePriceEndDate'] = '';
            if (isset($normalized['sale_price_effective_date'])) {
                $dates = explode('/', $normalized['sale_price_effective_date']);
                foreach (['salePriceStartDate', 'salePriceEndDate'] as $index => $field) {
                    $zone = new \DateTimeZone('UTC');
                    $values[$field] = (new \DateTimeImmutable($dates[$index], $zone))->setTimezone($zone)->format('Y-m-d\TH:i:s');
                }
            }
        }
        if ($this->channel === 'chatgpt') {
            $values = Discovery::record($values);
        }
        $line = match ($this->format) {
            'csv', 'tsv' => self::delimited($values, $this->layout['delimiter']),
            'json', 'jsonl' => $this->jsonRecord($values),
            'xml' => $this->xmlItem($values),
            default => throw new LogicException((string)__('Select a supported output format.')),
        };
        $this->writeChunk($line);
        $this->firstRow = false;
        return array_intersect_key($normalized, $this->layout['fields']);
    }

    public function close(): void
    {
        if ($this->stream === null) {
            return;
        }

        try {
            if ($this->format === 'xml') {
                $this->writeChunk($this->xmlFooter());
            } elseif ($this->format === 'json') {
                $this->writeChunk(($this->firstRow ? '' : "\n") . "]\n");
            }
            if (!fflush($this->stream)) {
                throw new RuntimeException((string)__('Could not flush the feed output.'));
            }
        } finally {
            $this->stream = null;
        }
    }

    public static function delimited(array $values, string $delimiter, bool $protectFormulas = true): string
    {
        $cells = [];
        foreach ($values as $value) {
            if ($protectFormulas && Fields::isSpreadsheetFormula($value)) {
                $value = "'" . $value;
            }
            $cells[] = '"' . str_replace('"', '""', $value) . '"';
        }

        return implode($delimiter, $cells) . "\r\n";
    }

    private function valueTransforms(): array
    {
        $transforms = [];
        if (in_array($this->family, ['compari_ro', 'pricemania'], true)) {
            $transforms['lead_time'] = 'stock_lead_time';
        }
        if ($this->family === 'pricemania') {
            $transforms['brand'] = 'uppercase';
        }
        if ($this->family === 'applovin') {
            $transforms['availability'] = 'boolean';
        } elseif (in_array($this->family, ['meta', 'microsoft', 'tiktok', 'pinterest', 'favi'], true)
            || RetailFiles::usesSpacedAvailability($this->channel)
        ) {
            $transforms['availability'] = 'spaced';
        }
        if (in_array($this->family, ['favi', 'applovin', 'easyplatform'], true)) {
            $transforms['price'] = $transforms['sale_price'] = 'amount';
        }
        if (Fields::usesCurrentPrice($this->channel)) {
            $transforms['price'] = $transforms['shipping_cost'] = 'amount';
        }
        return $transforms;
    }

    private function transformValue(string $field, array $values): string
    {
        $value = $values[$field] ?? '';
        return match ($this->transforms[$field]) {
            'stock_lead_time' => ($values['availability'] ?? '') === 'out_of_stock'
                ? ($this->family === 'compari_ro' ? 'NO' : '100') : $value,
            'uppercase' => mb_strtoupper($value, 'UTF-8'),
            'boolean' => $value === '' ? '' : ($value === 'in_stock' ? 'true' : 'false'),
            'spaced' => str_replace('_', ' ', $value),
            'amount' => explode(' ', $value, 2)[0],
            default => throw new LogicException('Unknown output transformation.'),
        };
    }

    private function jsonRecord(array $values): string
    {
        $json = json_encode((object)$values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($this->format === 'jsonl') {
            return $json . "\n";
        }

        return ($this->firstRow ? '' : ",\n") . $json;
    }

    private function xmlHeader(string $title, string $baseUrl): string
    {
        $title = $this->escapeXml($title);
        $baseUrl = $this->escapeXml($baseUrl);
        $root = $this->layout['root'];
        $body = match ($this->layout['style']) {
            'rss' => '<rss version="2.0" xmlns:g="' . Layout::GOOGLE_NAMESPACE . '"'
                . ($this->layout['custom_namespace'] ? ' xmlns:c="' . Layout::CUSTOM_NAMESPACE . '"' : '') . ">\n"
                . "  <channel>\n    <title>$title</title>\n    <link>$baseUrl</link>\n    <description>$title</description>\n",
            'skroutz' => "<$root>\n  <created_at>" . gmdate('Y-m-d\TH:i:s\Z') . "</created_at>\n  <products>\n",
            'zbozi' => '<SHOP xmlns="' . Layout::ZBOZI_NAMESPACE . '">' . "\n",
            'ceneo' => '<offers xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" version="1">' . "\n",
            default => "<$root>\n",
        };

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n" . $body;
    }

    private function xmlFooter(): string
    {
        $root = $this->layout['root'];
        return match ($this->layout['style']) {
            'rss' => "  </channel>\n</rss>\n",
            'skroutz' => "  </products>\n</$root>\n",
            default => "</$root>\n",
        };
    }

    private function xmlItem(array $values): string
    {
        $style = $this->layout['style'];
        if ($style === 'ceneo') {
            return $this->ceneoItem($values);
        }

        $indent = in_array($style, ['rss', 'skroutz'], true) ? '    ' : '  ';
        $item = $this->layout['item'];
        $body = "$indent<$item>\n";
        $prefix = $style === 'rss' ? 'g:' : '';
        $extraImages = $this->layout['fields']['additional_image_link'] ?? null;
        foreach ($values as $field => $value) {
            if ($value === '') {
                continue;
            }
            if ($style === 'glami' && in_array($field, ['size', 'size_system', 'colour'], true)) {
                $body .= "$indent  <PARAM>\n"
                    . $this->xmlElement('PARAM_NAME', $field, $indent . '    ')
                    . $this->xmlElement('VAL', $value, $indent . '    ')
                    . "$indent  </PARAM>\n";
                continue;
            }
            if ($field === 'shipping' && $this->layout['shipping_country'] !== null) {
                $body .= "$indent  <g:shipping>\n"
                    . $this->xmlElement('g:country', $this->layout['shipping_country'], $indent . '    ')
                    . $this->xmlElement('g:price', $value, $indent . '    ')
                    . "$indent  </g:shipping>\n";
                continue;
            }
            if ($style === 'rss' && $field === 'certification'
                && ($this->layout['fields']['certification'] ?? '') === 'certification') {
                $body .= $this->xmlCertification($value, $indent . '  ');
                continue;
            }
            $name = $this->layout['classic_rss'] && in_array($field, ['title', 'description', 'link'], true)
                ? $field : $prefix . $field;
            $items = $style !== 'flat' && $field === $extraImages ? array_map('trim', explode(',', $value)) : [$value];
            foreach ($items as $entry) {
                $body .= $this->xmlElement($name, $entry, $indent . '  ');
            }
        }

        return $body . "$indent</$item>\n";
    }

    private function xmlCertification(string $value, string $indent): string
    {
        $parts = array_combine(['certification_authority', 'certification_name', 'certification_code'], explode(':', $value));
        $body = "$indent<g:certification>\n";
        foreach ($parts as $field => $part) {
            $body .= $this->xmlElement('g:' . $field, $part, $indent . '  ');
        }

        return $body . "$indent</g:certification>\n";
    }

    private function ceneoItem(array $values): string
    {
        $body = '  <o';
        foreach (['id', 'url', 'price', 'avail', 'stock'] as $field) {
            if ($values[$field] !== '') {
                $body .= ' ' . $field . '="' . $this->escapeXml($values[$field], true) . '"';
            }
        }
        $body .= ">\n";
        $body .= $this->xmlElement('cat', $values['cat'], '    ');
        $body .= $this->xmlElement('name', $values['name'], '    ');
        $body .= "    <imgs>\n";
        foreach (['main', 'i'] as $field) {
            if ($values[$field] === '') {
                continue;
            }
            $images = $field === 'main' ? [$values[$field]] : array_map('trim', explode(',', $values[$field]));
            foreach ($images as $value) {
                $body .= '      <' . $field . ' url="' . $this->escapeXml($value, true) . "\"/>\n";
            }
        }
        $body .= "    </imgs>\n";
        $body .= $this->xmlElement('desc', $values['desc'], '    ');
        $body .= "    <attrs>\n";
        foreach (['Marka', 'EAN', 'Kod_producenta', 'ISBN'] as $field) {
            if ($values[$field] !== '') {
                $name = $this->escapeXml(str_replace('_', ' ', $field), true);
                $body .= '      <a name="' . $name . '">' . $this->escapeXml($values[$field]) . "</a>\n";
            }
        }

        return $body . "    </attrs>\n  </o>\n";
    }

    private function xmlElement(string $name, string $value, string $indent): string
    {
        return "$indent<$name>" . $this->escapeXml($value) . "</$name>\n";
    }

    private function writeChunk(string $chunk): void
    {
        while ($chunk !== '') {
            $written = fwrite($this->stream, $chunk);
            if ($written === false || $written === 0) {
                throw new RuntimeException((string)__('Could not write the feed output.'));
            }

            $chunk = substr($chunk, $written);
        }
    }

    private function escapeXml(string $value, bool $attribute = false): string
    {
        $escaped = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
        return $attribute ? strtr($escaped, ["\r" => '&#13;', "\t" => '&#9;', "\n" => '&#10;'])
            : str_replace("\r", '&#13;', $escaped);
    }
}
