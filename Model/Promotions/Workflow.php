<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Promotions;

use DateTimeImmutable;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;

class Workflow
{
    private const PAGE_SIZE = 50;

    public function __construct(
        private readonly Source $source,
        private readonly Mapper $mapper,
        private readonly File $file,
        private readonly EncryptorInterface $signer
    ) {
    }

    public function preview(string $store, string $destination, array $ids, int $after): array
    {
        $ids = $this->ruleIds($ids);
        if ($after < 0 || ($ids && $after > 0)) {
            throw new LocalizedException(__('Use the preview cursor or select individual rules.'));
        }
        $scope = $this->scope($store, $destination);
        $rules = $this->source->read($scope, $ids, $after, self::PAGE_SIZE + 1);
        $more = count($rules) > self::PAGE_SIZE;
        if ($more) {
            $rules = array_slice($rules, 0, self::PAGE_SIZE, true);
        }
        $now = new DateTimeImmutable();
        $result = [];
        foreach ($ids ?: array_keys($rules) as $id) {
            $entry = isset($rules[$id])
                ? $this->mapper->map($rules[$id], $scope, $now)
                : ['rule_id' => $id, 'status' => 'skipped', 'reason' => 'rule_not_in_scope'];
            if (isset($entry['row'])) {
                $entry['review'] = $id . ':' . $this->signature($scope, $entry['row']);
                $entry['code_required'] = $entry['row']['generic_redemption_code'] !== '';
                unset($entry['row']['generic_redemption_code']);
            }
            $result[] = $entry;
        }
        return $this->summary($scope) + ['rules' => $result, 'next_after' => $more ? array_key_last($rules) : null];
    }

    public function export(string $store, string $destination, array $review, bool $confirmed, string $path): array
    {
        if (!$confirmed || !$review || count($review) > self::PAGE_SIZE) {
            throw new LocalizedException(__('Review up to 50 rules and use --confirm-public to export selected public promotions.'));
        }
        $selected = [];
        foreach ($review as $token) {
            if (!is_string($token) || !preg_match('/\A([1-9]\d{0,9}):([a-f0-9]{64})\z/', $token, $parts)
                || isset($selected[(int)$parts[1]])) {
                throw new LocalizedException(__('Copy each selected rule’s review value from a fresh preview.'));
            }
            $selected[(int)$parts[1]] = $parts[2];
        }
        $scope = $this->scope($store, $destination);
        $rules = $this->source->read($scope, array_keys($selected), 0, self::PAGE_SIZE);
        $now = new DateTimeImmutable();
        $rows = [];
        foreach ($selected as $id => $signature) {
            $entry = isset($rules[$id]) ? $this->mapper->map($rules[$id], $scope, $now) : [];
            if (!isset($entry['row']) || !hash_equals($this->signature($scope, $entry['row']), $signature)) {
                throw new LocalizedException(__('Cart rule %1 changed or is no longer eligible. Preview the selected rules again.', $id));
            }
            $rows[] = $entry['row'];
        }
        $this->file->write($path, $rows);
        return $this->summary($scope) + ['count' => count($rows), 'promotion_ids' => array_column($rows, 'promotion_id')];
    }

    private function scope(string $store, string $destination): array
    {
        if (!preg_match('/\A[a-zA-Z0-9_]{1,32}\z/', $store) || !in_array($destination, Mapper::DESTINATIONS, true)) {
            throw new LocalizedException(__('Supply an active store view code and an online Merchant Center destination.'));
        }
        return $this->source->scope($store, $destination);
    }

    private function ruleIds(array $ids): array
    {
        if (count($ids) > self::PAGE_SIZE) {
            throw new LocalizedException(__('Select up to 50 cart rules per preview.'));
        }
        $selected = [];
        foreach ($ids as $id) {
            if ((!is_string($id) && !is_int($id)) || !preg_match('/\A[1-9]\d{0,9}\z/', (string)$id) || isset($selected[(int)$id])) {
                throw new LocalizedException(__('Supply a different positive cart rule ID for each selection.'));
            }
            $selected[(int)$id] = true;
        }
        return array_keys($selected);
    }

    private function signature(array $scope, array $row): string
    {
        return $this->signer->hash(json_encode(['kramkit-feed-promotions-v1', $this->summary($scope), $row],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function summary(array $scope): array
    {
        return [
            'store' => $scope['store_code'], 'store_id' => $scope['store_id'], 'website_id' => $scope['website_id'],
            'locale' => $scope['locale'], 'timezone' => $scope['timezone']->getName(), 'destination' => $scope['destination'],
        ];
    }
}
