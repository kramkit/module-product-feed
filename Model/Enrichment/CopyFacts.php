<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Enrichment;

use IntlBreakIterator;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Writer;
use Magento\Framework\Exception\LocalizedException;

class CopyFacts
{
    private const MAX_SENTENCES = 8;
    private const FIELDS = ['title', 'brand', 'color', 'size', 'material'];
    private const COLUMNS = ['sku', 'title', 'description'];

    public function __construct(private readonly Suggestions $suggestions)
    {
    }

    /** Use approved display text and keep product identifiers outside the provider request. */
    public function input(array $rows, string $channel): array
    {
        $facts = [];
        foreach (array_values($rows) as $index => $row) {
            $identifiers = array_filter([$row['id'], $row['gtin'] ?? '', $row['mpn'] ?? '', $row['item_group_id'] ?? ''],
                static fn(string $value): bool => mb_strlen($value, 'UTF-8') >= 3);
            $fields = [];
            foreach (self::FIELDS as $field) {
                $value = $this->safeText($row[$field] ?? '', $identifiers);
                if ($value !== '' && strlen($value) <= 256) {
                    $fields[$field] = $value;
                }
            }
            $title = $this->suggestions->titleFacts($fields, $channel);
            $sentences = $this->sentences($row['description'] ?? '', $identifiers);
            if (!$title && !$sentences) {
                throw new LocalizedException(__('Every selected offer needs safe published text to draft product copy.'));
            }
            $facts[] = ['item' => $index, 'title_facts' => (object)$title, 'description_sentences' => $sentences];
        }
        return $facts;
    }

    public function drafts(array $rows, array $facts, array $selections, string $channel): array
    {
        if (count($rows) !== count($facts) || count($rows) !== count($selections)) {
            $this->invalidSelection();
        }
        $drafts = [];
        foreach (array_values($rows) as $index => $row) {
            $selection = $selections[$index];
            if (!is_array($selection) || count($selection) !== 3 || ($selection['item'] ?? null) !== $index
                || !is_array($selection['title_order'] ?? null) || !array_is_list($selection['title_order'])
                || !is_array($selection['description_sentences'] ?? null) || !array_is_list($selection['description_sentences'])
            ) {
                $this->invalidSelection();
            }
            $evidence = $facts[$index];
            $title = $this->title((array)$evidence['title_facts'], $selection['title_order'], $channel);
            $description = $this->description($evidence['description_sentences'], $selection['description_sentences'], $channel);
            $title = $title === $this->plain($row['title'] ?? '') ? '' : $title;
            $description = $description === $this->plain($row['description'] ?? '') ? '' : $description;
            if ($title !== '' || $description !== '') {
                $drafts[] = ['sku' => $row['id'], 'title' => $title, 'description' => $description];
            }
        }
        return $drafts;
    }

    public function csv(array $drafts, string $channel): string
    {
        $csv = Writer::delimited(self::COLUMNS, ',', false);
        foreach ($drafts as $row) {
            $csv .= Writer::delimited([$row['sku'], $row['title'], $row['description']], ',', false);
        }
        Supplement::normalize(['supplement_data' => $csv, 'channel' => $channel]);
        return $csv;
    }

    private function title(array $facts, array $order, string $channel): string
    {
        if ($order && !in_array('title', $order, true)) {
            $this->invalidSelection();
        }
        $seen = [];
        foreach ($order as $field) {
            if (!is_string($field) || !isset($facts[$field]) || isset($seen[$field])) {
                $this->invalidSelection();
            }
            $seen[$field] = true;
        }
        return $this->suggestions->title($facts, $order, $channel);
    }

    private function description(array $sentences, array $order, string $channel): string
    {
        $text = [];
        $last = -1;
        foreach ($order as $index) {
            if (!is_int($index) || $index <= $last || !isset($sentences[$index])) {
                $this->invalidSelection();
            }
            $text[] = $sentences[$index];
            $last = $index;
        }
        $description = implode(' ', $text);
        if ($description !== '' && (Fields::isSpreadsheetFormula($description)
            || Fields::invalidReason('description', $channel, ['description' => $description]) !== null)
        ) {
            $this->invalidSelection();
        }
        return $description;
    }

    private function sentences(string $description, array $identifiers): array
    {
        $plain = $this->plain($description);
        if ($plain === '' || preg_match('/[<>]/u', $plain)) {
            return [];
        }
        $iterator = IntlBreakIterator::createSentenceInstance('en_US');
        if (!$iterator->setText($plain)) {
            return [];
        }
        $sentences = [];
        foreach ($iterator->getPartsIterator() as $part) {
            $sentence = $this->safeText($part, $identifiers);
            if ($sentence !== '' && strlen($sentence) <= 300 && !in_array($sentence, $sentences, true)) {
                $sentences[] = $sentence;
            }
            if (count($sentences) === self::MAX_SENTENCES) {
                break;
            }
        }
        return $sentences;
    }

    private function plain(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[\p{Z}\s]+/u', ' ', $text) ?? '');
    }

    private function safeText(string $text, array $identifiers): string
    {
        $text = $this->plain($text);
        if ($text === '' || Fields::isSpreadsheetFormula($text)
            || preg_match('~[<>\p{C}]|&(?:lt|gt|#0*60|#0*62|#x0*3[c-e]);|(?:[a-z][a-z0-9+.-]*://|www\.|mailto:)|\S+@\S+\.\p{L}{2,}~iu', $text)
        ) {
            return '';
        }
        foreach ($identifiers as $identifier) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($identifier, '/') . '(?![\p{L}\p{N}])/iu', $text)) {
                return '';
            }
        }
        return $text;
    }

    private function invalidSelection(): never
    {
        throw new LocalizedException(__('OpenAI selected unavailable or conflicting product facts. No draft was written.'));
    }
}
