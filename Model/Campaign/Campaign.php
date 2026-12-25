<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Campaign;

use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Layout;
use Magento\Framework\Exception\LocalizedException;

final class Campaign
{
    private const UTM = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_id', 'utm_term', 'utm_content'];
    public const TITLE_FIELDS = ['title', 'brand', 'color', 'size', 'material', 'pattern'];
    private readonly array $settings;
    private readonly array $titleFields;
    private readonly array $parameters;
    private readonly string $channel;

    public function __construct(array $definition)
    {
        $this->settings = array_intersect_key($definition, self::defaults()) + self::defaults();
        preg_match_all('/\{([a-z_]+)\}/', $this->settings['experiment_title'], $matches);
        $this->titleFields = $matches[1];
        $this->parameters = array_filter(
            array_intersect_key($this->settings, array_fill_keys(self::UTM, true)),
            static fn(string $value) => $value !== ''
        );
        $this->channel = $definition['channel'] ?? 'google';
    }

    public static function defaults(): array
    {
        return array_fill_keys([
            ...self::UTM, 'campaign_fragment', 'campaign_overwrite', 'campaign_label', 'campaign_tag',
            'experiment_key', 'experiment_split', 'experiment_percent', 'experiment_title',
        ], '');
    }

    public static function normalize(array $definition): array
    {
        $definition += self::defaults();
        foreach (self::defaults() as $field => $_) {
            $value = $definition[$field];
            $limit = match ($field) {
                'experiment_title' => 200,
                'experiment_key', 'campaign_tag' => 64,
                default => 150,
            };
            if (
                !is_string($value) || !mb_check_encoding($value, 'UTF-8')
                || mb_strlen($value, 'UTF-8') > $limit || preg_match('/\p{C}/u', $value)
            ) {
                throw new LocalizedException(__('Limit %1 to %2 valid text characters.', $field, $limit));
            }
            $definition[$field] = trim($value);
        }
        if (
            !in_array($definition['campaign_overwrite'], ['', '0', '1'], true)
            || !in_array($definition['experiment_split'], ['', 'group', 'sku'], true)
            || !in_array($definition['campaign_label'], ['', '0', '1', '2', '3', '4'], true)
        ) {
            throw new LocalizedException(__('Select a supported campaign overwrite, assignment and label option.'));
        }
        $key = $definition['experiment_key'];
        $title = $definition['experiment_title'];
        if (($key === '') !== ($title === '') || ($key !== '' && !self::isToken($key))) {
            throw new LocalizedException(__('Title experiments require a short experiment key and a variant format.'));
        }
        $percent = $definition['experiment_percent'];
        if ($percent !== '' && !preg_match('/^[1-9][0-9]?$/D', $percent)) {
            throw new LocalizedException(__('Set the variant allocation to a whole percentage from 1 to 99.'));
        }
        if (
            ($definition['campaign_tag'] !== '' && !self::isToken($definition['campaign_tag']))
            || (($definition['campaign_tag'] !== '') !== ($definition['campaign_label'] !== ''))
        ) {
            throw new LocalizedException(__('Enter a short campaign tag and select one custom label slot.'));
        }
        $parameters = array_intersect_key($definition, array_fill_keys(self::UTM, true));
        foreach ($parameters as $field => $value) {
            $allowCohort = $field === 'utm_content' && $key !== '';
            if (strpbrk($allowCohort ? str_replace('{cohort}', '', $value) : $value, '{}') !== false) {
                throw new LocalizedException(__('The cohort placeholder requires UTM content and a title experiment.'));
            }
        }
        if ($key !== '') {
            preg_match_all('/\{([a-z_]+)\}/', $title, $matches);
            $fields = $matches[1];
            $separators = preg_replace('/\{[a-z_]+\}/', '', $title);
            if (
                count($fields) < 2 || count($fields) !== count(array_unique($fields))
                || !in_array('title', $fields, true) || array_diff($fields, self::TITLE_FIELDS)
                || preg_match('/\A[\p{Z}\p{Pd},.:|()\/·]*\z/u', $separators) !== 1
            ) {
                throw new LocalizedException(__('Use the title, a distinct product field and optional separators.'));
            }
        }

        $required = [];
        if (implode('', $parameters) !== '' || $definition['campaign_fragment'] !== '') {
            $required[] = 'link';
        }
        if ($definition['campaign_label'] !== '') {
            $required[] = 'custom_label_' . $definition['campaign_label'];
        }
        if ($key !== '') {
            $required = [...$required, 'id', 'title'];
            if ($definition['experiment_split'] !== 'sku') {
                $required[] = 'item_group_id';
            }
        }
        if ($required !== [] && isset($definition['channel'], $definition['format'], $definition['layout'])) {
            $layout = Layout::resolve($definition['channel'], $definition['format'], $definition['layout']);
            $missing = array_diff($required, array_keys($layout['fields']));
            if ($missing !== []) {
                $fields = implode(', ', $missing);
                throw new LocalizedException(__('Add the campaign fields %1 to the output layout.', $fields));
            }
        }

        return $definition;
    }

    public function experimentKey(): string
    {
        return $this->settings['experiment_key'];
    }

    public function assignmentUnit(array $row): string
    {
        $group = $row['item_group_id'] ?? '';
        if (
            $this->settings['experiment_split'] !== 'sku' && !Fields::isBlank($group)
            && Fields::invalidReason('item_group_id', $this->channel, $row) === null
        ) {
            return 'group:' . $group;
        }
        return 'sku:' . $row['id'];
    }

    public function cohort(array $row): string
    {
        if ($this->experimentKey() === '' || Fields::isBlank($row['id'] ?? '')) {
            return 'all';
        }
        $digest = hash('sha256', $this->experimentKey() . ':' . $this->assignmentUnit($row));
        $bucket = (int)hexdec(substr($digest, 0, 7));
        return $bucket * 100 < (int)($this->settings['experiment_percent'] ?: '50') * 268435456
            ? 'variant' : 'control';
    }

    public function apply(array $row): array
    {
        $cohort = $this->cohort($row);
        if ($cohort === 'variant') {
            $row = $this->applyTitle($row);
        }

        if (!empty($row['link']) && ($this->parameters !== [] || $this->settings['campaign_fragment'] !== '')) {
            $row = $this->applyLink($row, $cohort);
        }

        if ($this->settings['campaign_label'] !== '') {
            $field = 'custom_label_' . $this->settings['campaign_label'];
            if ($this->settings['campaign_overwrite'] === '1' || Fields::isBlank($row[$field] ?? '')) {
                $value = $this->settings['campaign_tag'] . ($cohort === 'all' ? '' : '-' . $cohort);
                $candidate = array_replace($row, [$field => $value]);
                if (Fields::invalidReason($field, $this->channel, $candidate) === null) {
                    $row = $candidate;
                }
            }
        }
        return $row;
    }

    private function applyTitle(array $row): array
    {
        $fields = [];
        foreach ($this->titleFields as $field) {
            $value = $row[$field] ?? '';
            if (Fields::isBlank($value) || Fields::invalidReason($field, $this->channel, $row) !== null) {
                return $row;
            }
            $fields['{' . $field . '}'] = $value;
        }
        $candidate = array_replace($row, ['title' => strtr($this->settings['experiment_title'], $fields)]);
        return Fields::invalidReason('title', $this->channel, $candidate) === null ? $candidate : $row;
    }

    private function applyLink(array $row, string $cohort): array
    {
        if (Fields::invalidReason('link', $this->channel, $row) !== null) {
            return $row;
        }
        $parameters = $this->parameters;
        if (isset($parameters['utm_content'])) {
            $parameters['utm_content'] = str_replace('{cohort}', $cohort, $parameters['utm_content']);
        }
        [$withoutFragment, $fragment] = array_pad(explode('#', $row['link'], 2), 2, null);
        [$base, $query] = array_pad(explode('?', $withoutFragment, 2), 2, null);
        $overwrite = $this->settings['campaign_overwrite'] === '1';
        $parts = $query === null || $query === '' ? [] : explode('&', $query);
        foreach ($parts as $index => $part) {
            $key = rawurldecode(explode('=', $part, 2)[0]);
            if (!$overwrite) {
                unset($parameters[$key]);
            } elseif (isset($parameters[$key])) {
                unset($parts[$index]);
            }
        }
        foreach ($parameters as $key => $value) {
            $parts[] = $key . '=' . rawurlencode($value);
        }
        if ($this->settings['campaign_fragment'] !== '' && ($fragment === null || $overwrite)) {
            $fragment = rawurlencode($this->settings['campaign_fragment']);
        }
        $link = $base . ($parts !== [] || $query !== null ? '?' . implode('&', $parts) : '');
        $link .= $fragment === null ? '' : '#' . $fragment;
        $candidate = array_replace($row, ['link' => $link]);
        return Fields::invalidReason('link', $this->channel, $candidate) === null ? $candidate : $row;
    }

    private static function isToken(string $value): bool
    {
        return preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63}$/D', $value) === 1;
    }
}
