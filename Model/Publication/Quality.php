<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Publication;

use KramKit\ProductFeed\Model\Channel\Fields;
use KramKit\ProductFeed\Model\Channel\Layout;
use Magento\Framework\Exception\LocalizedException;

/** Per-field coverage includes rejected offers and excludes deliberate filters. */
final class Quality
{
    private array $valid = [];
    private int $offers = 0;

    public function __construct(private readonly array $profile)
    {
        $columns = Layout::resolve($profile['channel'], $profile['format'], $profile['layout'])['fields'];
        $this->valid = array_fill_keys(array_keys($columns), 0);
    }

    public static function normalize(array $d): array
    {
        if ($d['quality_limits'] === '') {
            return $d;
        }
        $fields = Layout::resolve($d['channel'], $d['format'], $d['layout'])['fields'];
        $limits = [];
        foreach (preg_split('/\R/u', $d['quality_limits']) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!preg_match('/^\s*([a-z0-9_]+)\s*=\s*(100|[1-9]?\d)\s*$/D', $line, $parts)
                || !isset($fields[$parts[1]]) || isset($limits[$parts[1]])) {
                throw new LocalizedException(__('Use one selected field per line with a minimum percentage, such as brand=95.'));
            }
            $limits[$parts[1]] = $parts[1] . '=' . $parts[2];
        }
        $d['quality_limits'] = implode("\n", $limits);
        return $d;
    }

    public function observe(array $row, array $issues, ?array $valid = null): void
    {
        ++$this->offers;
        $invalid = [];
        foreach ($issues as $issue) {
            if ($issue['severity'] === 'error') {
                $invalid[$issue['field']] = true;
            }
        }
        if ($valid !== null) {
            foreach ($valid as $key => $_) {
                if (!isset($invalid[$key]) && isset($this->valid[$key])) {
                    ++$this->valid[$key];
                }
            }
            return;
        }
        foreach ($this->valid as $key => $count) {
            if (!isset($invalid[$key]) && isset($row[$key]) && !Fields::isBlank($row[$key])
                && Fields::invalidReason($key, $this->profile['channel'], $row) === null) {
                ++$this->valid[$key];
            }
        }
    }

    public function finish(array $summary): array
    {
        $quality = ['offers' => $this->offers, 'valid' => $this->valid, 'below' => []];
        foreach (array_filter(explode("\n", $this->profile['quality_limits'] ?? '')) as $line) {
            [$key, $minimum] = explode('=', $line);
            if ($this->valid[$key] * 100 < (int)$minimum * $this->offers) {
                $quality['below'][$key] = (int)$minimum;
                $summary['reason'] = trim($summary['reason'] . ' ' . __(
                    'Only %1 of %2 offers have a valid %3. The required minimum is %4%.',
                    $this->valid[$key], $this->offers, $key, $minimum
                ));
            }
        }
        $summary['quality'] = $quality;
        return $summary;
    }
}
