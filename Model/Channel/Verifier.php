<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Channel;

use JsonException;
use Magento\Framework\Exception\LocalizedException;
use stdClass;
use XMLReader;

final class Verifier
{
    private const MAX_RECORD_BYTES = 4 * 1024 * 1024;

    public function verify(
        string $absolutePath,
        string $channel,
        string $format,
        int $expectedCount,
        string $layout = '',
        ?callable $progress = null
    ): void {
        $resolved = Layout::resolve($channel, $format, $layout);
        $required = Presets::get($channel)['required'];
        if (!is_file($absolutePath) || !is_readable($absolutePath) || $expectedCount < 0) {
            $this->fail((string)__('The output file could not be read.'));
        }

        if ($format === 'xml') {
            $count = $this->xml($absolutePath, $resolved, $required, $progress);
        } else {
            $stream = @fopen($absolutePath, 'rb');
            if ($stream === false) {
                $this->fail((string)__('The output file could not be read.'));
            }
            try {
                $count = in_array($format, ['csv', 'tsv'], true)
                    ? $this->delimited($stream, $resolved, $required, $progress)
                    : $this->json($stream, $format, $resolved, $required, $channel, $progress);
            } finally {
                fclose($stream);
            }
        }

        if ($count !== $expectedCount) {
            $this->fail((string)__('Expected %1 product rows and found %2.', $expectedCount, $count));
        }
    }

    /** @param resource $stream */
    private function delimited($stream, array $layout, array $required, ?callable $progress): int
    {
        $delimiter = $layout['delimiter'];
        $fields = Layout::columns($layout);
        if ($this->line($stream) !== implode($delimiter, $fields) . "\r\n") {
            $this->fail((string)__('The feed column headers do not match the profile layout.'));
        }

        $count = 0;
        $record = '';
        $unpairedQuote = 0;
        while (($line = $this->line($stream)) !== null) {
            $record .= $line;
            if (strlen($record) > self::MAX_RECORD_BYTES) {
                $this->fail((string)__('A feed record is larger than the output limit.'));
            }
            $unpairedQuote ^= substr_count($line, '"') % 2;
            if ($unpairedQuote !== 0) {
                continue;
            }

            if (!str_ends_with($record, "\r\n") || !mb_check_encoding($record, 'UTF-8')) {
                $this->fail((string)__('A delimited feed record is incomplete or has invalid text.'));
            }
            $cells = str_getcsv(substr($record, 0, -2), $delimiter, '"', '');
            if (count($cells) !== count($fields) || $cells[0] === null
                || Writer::delimited($cells, $delimiter, false) !== $record
            ) {
                $this->fail((string)__('A delimited feed record does not match the column layout.'));
            }

            $values = array_combine(array_keys($fields), $cells);
            $this->assertRequired($values, $required);
            if ($layout['family'] === 'applovin') {
                if (!in_array($values['availability'], ['true', 'false'], true)
                    || strpbrk(implode('', $cells), ",\r\n") !== false
                ) {
                    $this->fail((string)__('Invalid Axon catalog values.'));
                }
                $this->numericPrices($values);
                if ($layout['axon_dates']) {
                    $start = $values['sale_price_effective_date'];
                    $end = $values['sale_price_end'];
                    if ($values['sale_price'] === '' ? $start !== '' || $end !== ''
                        : strlen($start) !== 19 || strlen($end) !== 19
                            || Fields::invalidReason('sale_price_effective_date', 'applovin',
                                ['sale_price_effective_date' => $start . '/' . $end]) !== null
                    ) {
                        $this->fail((string)__('The sale price and its UTC start and end dates do not match.'));
                    }
                }
            }
            ++$count;
            if ($progress && $count % 1000 === 0) {
                $progress($count);
            }
            $record = '';
        }
        if ($record !== '') {
            $this->fail((string)__('The last delimited feed record is incomplete.'));
        }

        return $count;
    }

    /** @param resource $stream */
    private function json($stream, string $format, array $layout, array $required, string $channel, ?callable $progress): int
    {
        $array = $format === 'json';
        if ($array && $this->line($stream) !== "[\n") {
            $this->fail((string)__('The JSON product array is missing its opening bracket.'));
        }

        $count = 0;
        $needsRecord = false;
        $closed = false;
        $names = array_values($layout['fields']);
        while (($line = $this->line($stream)) !== null) {
            if ($array && $line === "]\n" && !$needsRecord) {
                $closed = true;
                break;
            }
            if (($array && $count > 0 && !$needsRecord) || !str_ends_with($line, "\n")) {
                $this->fail((string)__('A JSON feed record is incomplete.'));
            }

            $needsRecord = $array && str_ends_with($line, ",\n");
            $text = substr($line, 0, $needsRecord ? -2 : -1);
            try {
                $record = json_decode($text, false, 3, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $this->fail((string)__('A JSON feed record could not be decoded.'));
            }

            if ($channel === 'chatgpt') {
                if (!$record instanceof stdClass || !Discovery::verify($record, $text)) {
                    $this->fail((string)__('The discovery record has invalid fields or variant data.'));
                }
                ++$count;
                if ($progress && $count % 1000 === 0) {
                    $progress($count);
                }
                continue;
            }
            if (!$record instanceof stdClass || array_keys(get_object_vars($record)) !== $names
                || json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !== $text
            ) {
                $this->fail((string)__('A JSON feed record does not match the field layout.'));
            }
            $values = [];
            foreach ($layout['fields'] as $field => $name) {
                if (!is_string($record->$name)) {
                    $this->fail((string)__('A JSON feed field does not have a text value.'));
                }
                $values[$field] = $record->$name;
            }
            $this->assertRequired($values, $required);
            ++$count;
            if ($progress && $count % 1000 === 0) {
                $progress($count);
            }
        }
        if ($array && (!$closed || $this->line($stream) !== null)) {
            $this->fail((string)__('The JSON product array is incomplete or contains trailing data.'));
        }

        return $count;
    }

    private function xml(string $path, array $layout, array $required, ?callable $progress): int
    {
        $style = $layout['style'];
        $root = $layout['root'];
        $container = match ($style) {
            'rss' => $root . '/channel',
            'skroutz' => $root . '/products',
            default => $root,
        };
        $metadata = match ($style) {
            'rss' => [$container . '/title', $container . '/link', $container . '/description'],
            'skroutz' => [$root . '/created_at'],
            default => [],
        };
        $outline = array_fill_keys(array_merge([$root, $container], $metadata), false);
        $namespace = $style === 'zbozi' ? Layout::ZBOZI_NAMESPACE : '';
        $item = $container . '/' . $layout['item'];
        $itemDepth = substr_count($item, '/');
        $xmlFields = array_flip($layout['fields']);

        $reader = new XMLReader();
        $oldErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            if (!$reader->open($path, null, LIBXML_NONET) || !$reader->setParserProperty(XMLReader::LOADDTD, false)) {
                $this->fail((string)__('The XML feed could not be opened.'));
            }
            $count = 0;
            $stack = [];
            $rowCounts = [];
            $rowValues = [];
            $rowPath = '';
            $textField = null;
            $metadataText = false;
            while ($reader->read()) {
                if (in_array($reader->nodeType, [XMLReader::DOC_TYPE, XMLReader::ENTITY_REF, XMLReader::PI], true)) {
                    $this->fail((string)__('The XML feed contains an unsupported node.'));
                }

                if ($reader->nodeType === XMLReader::ELEMENT) {
                    $stack = array_slice($stack, 0, $reader->depth);
                    $stack[] = $reader->localName;
                    $node = implode('/', $stack);
                    $textField = null;
                    $metadataText = false;

                    if ($node === $item) {
                        if ($reader->namespaceURI !== $namespace) {
                            $this->fail((string)__('The XML product element has an unexpected namespace.'));
                        }
                        $rowCounts = [];
                        $rowValues = [];
                        $rowPath = $node . '/';
                        ++$count;
                        if ($progress && $count % 1000 === 0) {
                            $progress($count);
                        }
                        if ($style === 'ceneo') {
                            foreach (['id' => 'id', 'url' => 'link', 'price' => 'price', 'avail' => 'lead_time', 'stock' => 'quantity'] as $attribute => $field) {
                                $rowValues[$field] = $reader->getAttribute($attribute) ?? '';
                            }
                        }
                        if ($reader->isEmptyElement) {
                            $this->assertRequired($rowValues, $required);
                            $rowPath = '';
                        }
                        continue;
                    }

                    if ($rowPath === '' || !str_starts_with($node, $rowPath)) {
                        if (!array_key_exists($node, $outline) || $outline[$node] || $reader->namespaceURI !== $namespace
                            || ($node === $root && $style === 'rss' && $reader->getAttribute('version') !== '2.0')
                            || ($node === $root && $layout['custom_namespace'] && $reader->lookupNamespace('c') !== Layout::CUSTOM_NAMESPACE)
                            || ($node === $root && $style === 'ceneo' && $reader->getAttribute('version') !== '1')
                        ) {
                            $this->fail((string)__('The XML feed envelope does not match the profile layout.'));
                        }
                        $outline[$node] = true;
                        $metadataText = in_array($node, $metadata, true);
                        continue;
                    }

                    $relative = substr($node, strlen($rowPath));
                    [$textField, $actualValue, $repeat] = $this->xmlField($reader, $style, $relative, $xmlFields, $layout);
                    if ($textField === null) {
                        continue;
                    }
                    if (!$repeat && isset($rowCounts[$textField])) {
                        $this->fail((string)__('An XML feed record contains a repeated field.'));
                    }
                    $rowCounts[$textField] = true;
                    $rowValues[$textField] = $actualValue;
                    if ($actualValue !== '' || $reader->isEmptyElement || str_starts_with($textField, '@')) {
                        $textField = null;
                    }
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                    if ($rowPath !== '' && $reader->depth === $itemDepth) {
                        if ($layout['shipping_country'] !== null
                            && (($rowValues['shipping/country'] ?? '') !== $layout['shipping_country']
                                || !preg_match('/\A[0-9]+(?:\.[0-9]{1,2})? ' . $layout['currency'] . '\z/', $rowValues['shipping/price'] ?? ''))
                        ) {
                            $this->fail((string)__('The shipping country or shipping price is missing or invalid.'));
                        }
                        if ($layout['family'] === 'easyplatform') {
                            $this->numericPrices($rowValues);
                        }
                        if (isset($rowCounts['@certification'])) {
                            $this->assertRequired($rowValues, ['certification_authority', 'certification_name', 'certification_code']);
                            $rowValues['certification'] = '1';
                        }
                        if ($style === 'ceneo' && (!isset($rowCounts['@imgs'], $rowCounts['@attrs'])
                            || array_intersect(['brand', 'gtin', 'mpn', 'isbn'], array_keys(array_filter($rowValues))) === [])
                        ) {
                            $this->fail((string)__('A Ceneo product is missing its image or product attributes.'));
                        }
                        $this->assertRequired($rowValues, $required);
                        $rowPath = '';
                    }
                    $textField = null;
                    $metadataText = false;
                } elseif (in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA], true)
                    && !Fields::isBlank($reader->value)
                ) {
                    if ($textField !== null) {
                        if (in_array($textField, ['shipping/country', 'shipping/price'], true)
                            || ($layout['family'] === 'easyplatform' && in_array($textField, ['price', 'sale_price'], true))
                        ) {
                            if (strlen($rowValues[$textField]) + strlen($reader->value) > 64) {
                                $this->fail((string)__('The amount or country code exceeds the size limit.'));
                            }
                            $rowValues[$textField] .= $reader->value;
                        } else {
                            $rowValues[$textField] = '1';
                        }
                    } elseif (!$metadataText) {
                        $this->fail((string)__('The XML feed contains text outside an output field.'));
                    }
                }
            }

            if (libxml_get_last_error() !== false || in_array(false, $outline, true) || $rowPath !== '') {
                $this->fail((string)__('The XML feed is malformed or incomplete.'));
            }
            return $count;
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($oldErrors);
        }
    }

    private function numericPrices(array $values): void
    {
        foreach (['price', 'sale_price'] as $field) {
            $value = $values[$field] ?? '';
            if ($value !== '' && (!preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/', $value) || (float)$value <= 0)) {
                $this->fail((string)__('Enter a positive price without a currency code.'));
            }
        }
    }

    private function xmlField(XMLReader $reader, string $style, string $path, array $fields, array $layout): array
    {
        $namespace = match (true) {
            $style === 'zbozi' => Layout::ZBOZI_NAMESPACE,
            $layout['classic_rss'] && in_array($path, ['title', 'description', 'link'], true) => '',
            $style === 'rss' => Layout::GOOGLE_NAMESPACE,
            default => '',
        };
        if ($reader->namespaceURI !== $namespace) {
            $this->fail((string)__('An XML feed field has an unexpected namespace.'));
        }
        if ($layout['shipping_country'] !== null) {
            if ($path === 'shipping') {
                return ['shipping_cost', '1', false];
            }
            if (in_array($path, ['shipping/country', 'shipping/price'], true)) {
                return [$path, '', false];
            }
        }
        if ($style === 'glami') {
            if ($path === 'PARAM') {
                return [$this->glamiField($reader), '1', false];
            }
            if (in_array($path, ['size', 'size_system', 'colour'], true)) {
                $this->fail((string)__('GLAMI options must use PARAM elements.'));
            }
        }
        if ($style === 'ceneo') {
            return $this->ceneoField($reader, $path, $fields);
        }
        if ($style === 'rss' && ($fields['certification'] ?? '') === 'certification') {
            if ($path === 'certification') {
                return ['@certification', '', false];
            }
            if (in_array($path, ['certification/certification_authority', 'certification/certification_name', 'certification/certification_code'], true)) {
                return [$reader->localName, '', false];
            }
        }
        if (!isset($fields[$path])) {
            $this->fail((string)__('An XML feed record contains an unexpected field.'));
        }

        return [$fields[$path], '', $fields[$path] === 'additional_image_link'];
    }

    /** Read exactly one name/value pair without expanding arbitrary XML subtrees. */
    private function glamiField(XMLReader $reader): string
    {
        $depth = $reader->depth;
        $name = null;
        $values = [];
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth) {
                if (array_keys($values) === ['PARAM_NAME', 'VAL'] && !Fields::isBlank($values['VAL'])) {
                    $field = match ($values['PARAM_NAME']) {
                        'size' => 'size', 'size_system' => 'size_system', 'colour' => 'color', default => null,
                    };
                    if ($field !== null) {
                        return $field;
                    }
                }
                break;
            }
            if (in_array($reader->nodeType, [XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                continue;
            }
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === $depth + 1
                && $reader->namespaceURI === '' && in_array($reader->localName, ['PARAM_NAME', 'VAL'], true)
                && !isset($values[$reader->localName]) && !$reader->isEmptyElement
            ) {
                $name = $reader->localName;
                $values[$name] = '';
            } elseif ($name !== null && in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA], true)
                && strlen($values[$name]) + strlen($reader->value) <= 65536
            ) {
                $values[$name] .= $reader->value;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $name === $reader->localName) {
                $name = null;
            } else {
                break;
            }
        }
        $this->fail((string)__('A GLAMI option is malformed or has an unknown name.'));
    }

    private function ceneoField(XMLReader $reader, string $path, array $fields): array
    {
        if (in_array($path, ['imgs', 'attrs'], true)) {
            return ['@' . $path, '', false];
        }
        if ($path === 'attrs/a') {
            $name = str_replace(' ', '_', $reader->getAttribute('name') ?? '');
            if (in_array($name, ['Marka', 'EAN', 'Kod_producenta', 'ISBN'], true)) {
                return [$fields[$name], '', false];
            }
        }
        if (in_array($path, ['imgs/main', 'imgs/i'], true)) {
            return [$fields[$reader->localName], $reader->getAttribute('url') ?? '', $reader->localName === 'i'];
        }
        if (in_array($path, ['cat', 'name', 'desc'], true)) {
            return [$fields[$path], '', false];
        }

        $this->fail((string)__('A Ceneo product contains an unexpected XML field.'));
    }

    private function assertRequired(array $values, array $required): void
    {
        foreach ($required as $field) {
            if (Fields::isBlank($values[$field] ?? '')) {
                $this->fail((string)__('A generated product row is missing the required value %1.', $field));
            }
        }
    }

    /** @param resource $stream */
    private function line($stream): ?string
    {
        $value = fgets($stream, self::MAX_RECORD_BYTES + 1);
        if ($value === false && feof($stream)) {
            return null;
        }
        if ($value === false || strlen($value) >= self::MAX_RECORD_BYTES) {
            $this->fail((string)__('A feed record could not be read within the output limit.'));
        }
        return $value;
    }

    private function fail(string $reason): never
    {
        throw new LocalizedException(__('Feed verification failed. %1', $reason));
    }
}
