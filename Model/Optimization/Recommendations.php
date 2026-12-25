<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Optimization;

use IntlBreakIterator;
use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Enrichment\CopyApi;
use KramKit\ProductFeed\Model\Enrichment\CopyFacts;
use KramKit\ProductFeed\Model\Enrichment\Supplement;
use Magento\Framework\Exception\LocalizedException;

class Recommendations
{
    public const TITLE = 'local-title';
    public const DESCRIPTION = 'local-description';
    public const OPENAI = 'openai';

    public function __construct(private readonly CopyFacts $copyFacts, private readonly CopyApi $api)
    {
    }

    public function draft(array $rows, string $channel, string $mode): array
    {
        $facts = [];
        $offers = [];
        $originals = [];
        foreach ($rows as $row) {
            if (!Supplement::validSku($row['id'])) {
                continue;
            }
            try {
                [$evidence] = $this->copyFacts->input([$row], $channel);
            } catch (LocalizedException) {
                continue;
            }
            $evidence['item'] = count($facts);
            $facts[] = $evidence;
            $offers[] = $row;
            $originals['sku:' . $row['id']] = [
                'old_title' => mb_substr($row['title'] ?? '', 0, 512, 'UTF-8'),
                'old_description' => mb_substr($row['description'] ?? '', 0, 5000, 'UTF-8'),
            ];
        }
        if (!$facts) {
            return [];
        }
        $selections = $mode === self::OPENAI
            ? $this->api->select($facts)
            : $this->localSelections($facts, $offers, $channel, $mode);
        $drafts = $this->copyFacts->drafts($offers, $facts, $selections, $channel);
        if ($drafts) {
            $this->copyFacts->csv($drafts, $channel);
        }
        return array_map(static fn(array $row): array => $row + $originals['sku:' . $row['sku']], $drafts);
    }

    private function localSelections(array $facts, array $rows, string $channel, string $mode): array
    {
        $selections = [];
        foreach ($facts as $index => $fact) {
            $selections[] = [
                'item' => $index,
                'title_order' => $mode === self::TITLE ? array_keys((array)$fact['title_facts']) : [],
                'description_sentences' => $mode === self::DESCRIPTION
                    ? $this->descriptionSelection($rows[$index]['description'] ?? '', $fact['description_sentences'], $channel)
                    : [],
            ];
        }
        return $selections;
    }

    /** Local cleanup removes exact repetitions only, preserving every distinct sentence and its order. */
    private function descriptionSelection(string $source, array $sentences, string $channel): array
    {
        if (!$sentences || Fields::invalidReason('description', $channel, ['description' => implode(' ', $sentences)]) !== null) {
            return [];
        }
        $plain = trim(preg_replace('/[\p{Z}\s]+/u', ' ', html_entity_decode($source, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        $iterator = IntlBreakIterator::createSentenceInstance('en_US');
        if (!$iterator->setText($plain)) {
            return [];
        }
        $original = [];
        foreach ($iterator->getPartsIterator() as $part) {
            $original[] = trim($part);
        }
        return count($original) > count($sentences) && array_values(array_unique($original)) === $sentences
            ? array_keys($sentences)
            : [];
    }
}
