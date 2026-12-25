<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Classification;

final class Matcher
{
    public const MAX_CANDIDATES = 5;
    private const STOP_WORDS = ['a', 'an', 'and', 'for', 'of', 'the', 'with'];
    private const MARGIN = 6;

    private array $categories = [];
    private array $index = [];

    public function __construct(array $categories)
    {
        foreach ($categories as $id => $parts) {
            $leaf = $this->words((string)end($parts));
            if (!$leaf) {
                continue;
            }
            $this->categories[$id] = [
                'id' => (string)$id,
                'path' => implode(' > ', $parts),
                'leaf' => $leaf,
                'context' => array_unique($this->words(implode(' ', array_slice($parts, 0, -1)))),
            ];
            $this->index[$leaf[0]][] = $id;
        }
    }

    public function match(array $offer): array
    {
        $title = $this->text($offer, 'title', 300);
        $type = $this->text($offer, 'product_type', 500);
        $mainTitle = preg_split('/\s+(?:for|compatible\s+with|fits)\s+/iu', $title, 2)[0];
        $titleWords = $this->words($mainTitle);
        $typeWords = $this->words($type);
        $anchor = array_unique([...$titleWords, ...$typeWords]);
        $description = $this->words($this->text($offer, 'description', 1200));
        $brand = $this->words($this->text($offer, 'brand', 100));
        $context = array_unique([...$anchor, ...$description, ...$brand]);
        $typeParts = explode('>', $type);
        $typeLeaf = $this->words((string)end($typeParts));

        $scores = [];
        foreach ($anchor as $word) {
            foreach ($this->index[$word] ?? [] as $id) {
                $category = $this->categories[$id];
                $leaf = $category['leaf'];
                if (array_diff($leaf, $anchor)) {
                    continue;
                }
                $inTitle = $this->contains($titleWords, $leaf);
                $inType = $this->contains($typeWords, $leaf);
                $exactType = $typeLeaf === $leaf;
                if (!$inTitle && !$inType) {
                    continue;
                }
                $ancestorHits = array_intersect(array_diff($category['context'], $leaf), $context);
                $scores[$id] = 7 * count(array_unique($leaf)) + 9 * (int)$inTitle + 7 * (int)$inType
                    + 15 * (int)$exactType + min(8, 3 * count(array_intersect($ancestorHits, $anchor)))
                    + min(4, count($ancestorHits));
            }
        }
        if (!$scores) {
            return ['status' => 'insufficient_evidence'];
        }
        arsort($scores, SORT_NUMERIC);
        $highest = reset($scores);
        $near = array_filter($scores, static fn(int $score): bool => $highest - $score < self::MARGIN);
        if (count($near) === 1) {
            return ['status' => 'matched', 'id' => (string)key($near)];
        }
        if (count($near) > self::MAX_CANDIDATES || ($title === '' && $type === '')) {
            return ['status' => 'ambiguous'];
        }
        $candidates = [];
        foreach (array_keys($near) as $id) {
            $candidates[] = array_intersect_key($this->categories[$id], ['id' => true, 'path' => true]);
        }
        return ['status' => 'ambiguous', 'shortlist' => [
            'title' => $title, 'product_type' => $type, 'candidates' => $candidates,
        ]];
    }

    private function contains(array $haystack, array $needle): bool
    {
        return str_contains(' ' . implode(' ', $haystack) . ' ', ' ' . implode(' ', $needle) . ' ');
    }

    private function text(array $offer, string $field, int $limit): string
    {
        $value = $offer[$field] ?? '';
        if (!is_string($value)) {
            return '';
        }
        // Keep product type hierarchy separators while omitting links and email-like strings.
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('~</?[a-z][a-z0-9]*(?:\s[^<>]*)?/?>~iu', ' ', $value) ?? '';
        $value = preg_replace('~(?:https?://|www\.)\S+|\S+@\S+|\p{C}+~iu', ' ', $value) ?? '';
        return mb_substr(trim($value), 0, $limit, 'UTF-8');
    }

    private function words(string $value): array
    {
        $value = mb_strtolower(\Normalizer::normalize($value) ?: $value, 'UTF-8');
        $tokens = preg_split('/[^\p{L}\p{M}\p{N}]+/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = [];
        foreach ($tokens as $word) {
            if (in_array($word, self::STOP_WORDS, true)) {
                continue;
            }
            // English plurals cover common catalog titles while keeping other scripts intact.
            $words[] = preg_replace(['/(?<=[a-z]{2})ies$/D', '/(?<=[a-z]{2})(ch|sh|x|ss)es$/D', '/(?<=[a-z]{3})(?<![suia])s$/D'], ['y', '$1', ''], $word);
        }
        return $words;
    }
}
