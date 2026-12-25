<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Api;

use JsonException;
use KramKit\ProductFeed\Api\Data\ProfileInterface;
use KramKit\ProductFeed\Api\Data\ProfilePageInterface;
use KramKit\ProductFeed\Api\Data\ResultInterface;
use KramKit\ProductFeed\Api\Data\TemplatePageInterface;
use KramKit\ProductFeed\Api\FeedManagementInterface;
use KramKit\ProductFeed\Model\Channel\Library;
use KramKit\ProductFeed\Model\Channel\Presets;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Publication\Control;
use KramKit\ProductFeed\Model\Remote\Failure;
use KramKit\ProductFeed\Model\Remote\Service as Remote;
use KramKit\ProductFeed\Model\Runner;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Framework\Webapi\Exception as WebapiException;

final class FeedManagement implements FeedManagementInterface
{
    private const ACL = 'KramKit_ProductFeed::';

    public function __construct(
        private readonly Profiles $profiles,
        private readonly Runner $runner,
        private readonly Pilot $pilot,
        private readonly Control $control,
        private readonly Remote $remote,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    public function listProfiles(mixed $page = 1, mixed $pageSize = 20): ProfilePageInterface
    {
        $this->authorize('view');
        $page = $this->positiveInteger($page, 'page', 1000000);
        $size = $this->positiveInteger($pageSize, 'page_size', 100);
        $result = $this->profiles->page($page, $size);
        $profiles = array_map(static fn(array $row): Profile => new Profile($row), $result['items']);
        return new Page($profiles, $page, $size, $result['total']);
    }

    public function listTemplates(mixed $page = 1, mixed $pageSize = 20): TemplatePageInterface
    {
        $this->authorize('view');
        $page = $this->positiveInteger($page, 'page', 1000000);
        $size = $this->positiveInteger($pageSize, 'page_size', 100);
        $templates = Presets::all();
        ksort($templates, SORT_STRING);
        $items = [];
        foreach (array_slice($templates, ($page - 1) * $size, $size, true) as $code => $preset) {
            $items[] = new Template($code, ['scope' => Library::scope($code, $preset)] + $preset);
        }
        return new Page($items, $page, $size, count($templates));
    }

    public function getProfile(mixed $id): ProfileInterface
    {
        $this->authorize('view', 'manage');
        return new Profile($this->profile($this->positiveInteger($id, 'id')), true);
    }

    public function create(string $definitionJson): ResultInterface
    {
        $this->authorize('view', 'manage');
        $id = $this->save($this->definition($definitionJson));
        return new Result($id, 1, 'created');
    }

    public function update(mixed $id, mixed $revision, string $definitionJson): ResultInterface
    {
        $this->authorize('view', 'manage');
        $id = $this->positiveInteger($id, 'id');
        $revision = $this->positiveInteger($revision, 'revision');
        $profile = $this->current($id, $revision);
        $input = $this->definition($definitionJson);
        $old = $profile['definition'];
        $storeId = $input['store_id'] ?? null;
        $channel = $input['channel'] ?? 'google';
        if (is_scalar($storeId) && (int)$storeId === (int)$old['store_id']
            && is_string($channel) && trim($channel) === $old['channel']
        ) {
            $input += array_intersect_key($old, ['supplement_data' => true, 'listing_data' => true]);
        }
        if (!empty($old['review_required'])
            && !in_array($input['review_required'] ?? null, [1, '1'], true)) {
            $this->authorize('publish');
        }
        $this->save($input, $id, $revision);
        return new Result($id, $revision + 1, 'updated');
    }

    public function duplicate(mixed $id, mixed $revision, string $name): ResultInterface
    {
        $this->authorize('view', 'manage');
        $definition = $this->current(
            $this->positiveInteger($id, 'id'),
            $this->positiveInteger($revision, 'revision')
        )['definition'];
        unset($definition['supplement_copy_data']);
        $copyId = $this->save([
            'name' => $name, 'interval' => 0, 'interval_minutes' => 0, 'after_import' => 0, 'refresh_minutes' => 0,
            'condition_confirmed' => 0, 'schedule_times' => '', 'schedule_cron' => '',
        ] + $definition);
        return new Result($copyId, 1, 'created');
    }

    public function delete(mixed $id, mixed $revision, string $confirmation): ResultInterface
    {
        $this->authorize('view', 'delete');
        if ($confirmation !== 'DELETE') {
            throw new InputException(__('Set confirmation to DELETE to remove the profile and its history.'));
        }
        return $this->task($id, $revision, 'delete', 'deleted');
    }

    public function enqueue(mixed $id, mixed $revision, string $action): ResultInterface
    {
        $this->authorize('view', 'run');
        if (!in_array($action, ['generate', 'audit'], true)) {
            throw new InputException(__('Choose generate or audit.'));
        }
        return $this->task($id, $revision, $action, 'queued');
    }

    public function stop(mixed $id, mixed $revision, mixed $runId): ResultInterface
    {
        $this->authorize('view', 'manage', 'run');
        $id = $this->positiveInteger($id, 'id');
        $revision = $this->positiveInteger($revision, 'revision');
        $runId = $this->positiveInteger($runId, 'run_id');
        $this->current($id, $revision);
        try {
            $run = $this->profiles->run($runId);
        } catch (LocalizedException) {
            throw $this->conflict(__('The requested run is no longer active for this profile.'));
        }
        if ((int)$run['profile_id'] !== $id || (int)$run['revision'] !== $revision
            || $run['status'] !== 'running' || !$this->control->stop($id, $runId)
        ) {
            throw $this->conflict(__('The requested run is no longer active for this profile.'));
        }
        return new Result($id, $revision, 'stop_requested', ['run_id' => $runId]);
    }

    public function preview(mixed $id, mixed $revision, string $sku = ''): ResultInterface
    {
        $this->authorize('view', 'manage');
        $id = $this->positiveInteger($id, 'id');
        $revision = $this->positiveInteger($revision, 'revision');
        $profile = $this->current($id, $revision);
        try {
            $preview = $this->runner->preview($profile['definition'], $sku);
        } catch (LocalizedException) {
            throw new InputException(__('Check the saved feed definition and preview SKU.'));
        }
        return new Result($id, $revision, 'previewed', Report::preview($preview));
    }

    public function verify(mixed $id): ResultInterface
    {
        $this->authorize('view');
        $id = $this->positiveInteger($id, 'id');
        $profile = $this->profile($id);
        try {
            $report = $this->pilot->run($id);
        } catch (LocalizedException) {
            throw $this->conflict(__('The publication changed. Read the profile status before verifying again.'));
        }
        return new Result(
            $id,
            (int)($report['scope']['revision'] ?? $profile['revision']),
            $report['status'],
            Report::verification($report)
        );
    }

    public function status(mixed $id): ResultInterface
    {
        $this->authorize('view');
        $id = $this->positiveInteger($id, 'id');
        $profile = $this->profile($id);
        $latest = $this->profiles->history($id, 1)[0] ?? null;
        $progress = $this->control->progress($id);
        return new Result($id, (int)$profile['revision'], 'available', Report::status($profile, $latest, $progress));
    }

    public function deliver(
        mixed $id,
        mixed $revision,
        mixed $runId,
        string $connection,
        string $confirmation
    ): ResultInterface {
        $this->authorize('view', 'manage', 'publish');
        $id = $this->positiveInteger($id, 'id');
        $revision = $this->positiveInteger($revision, 'revision');
        $runId = $this->positiveInteger($runId, 'run_id');
        if ($confirmation !== 'DELIVER' || !preg_match('/\A[a-z][a-z0-9_-]{0,47}\z/', $connection)) {
            throw new InputException(__('Supply a configured connection name and set confirmation to DELIVER.'));
        }
        $profile = $this->current($id, $revision);
        if ((int)$profile['published_id'] !== $runId) {
            throw $this->conflict(__('Choose the current publication.'));
        }
        try {
            $report = $this->remote->syncApproved($id, $connection, $revision, $runId);
        } catch (LocalizedException | Failure) {
            throw $this->conflict(__('The connection or current publication is unavailable for approved delivery.'));
        }
        return new Result($id, $revision, $report['state'], Report::delivery($runId, $report));
    }

    private function authorize(string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            if (!$this->authorization->isAllowed(self::ACL . $permission)) {
                throw new AuthorizationException(__('You do not have permission to perform this feed operation.'));
            }
        }
    }

    private function positiveInteger(mixed $value, string $name, int $maximum = 4294967295): int
    {
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/', $value)) {
            $value = (int)$value;
        }
        if (!is_int($value) || $value < 1 || $value > $maximum) {
            throw new InputException(__('Enter %1 as a whole number from 1 through %2.', $name, $maximum));
        }
        return $value;
    }

    private function definition(string $json): array
    {
        if (strlen($json) > 4194304) {
            throw new InputException(__('Supply a profile definition JSON object of at most 4 MiB.'));
        }
        try {
            $definition = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $definition = null;
        }
        if (!$definition instanceof \stdClass
            || (property_exists($definition, 'mapping') && !($definition->mapping instanceof \stdClass))
        ) {
            throw new InputException(__('Supply a profile definition JSON object with an optional mapping object.'));
        }
        if (property_exists($definition, 'supplement_copy_data')) {
            throw new InputException(__('Use the copy review workflow to apply approved copy.'));
        }
        if (isset($definition->mapping)) {
            $definition->mapping = (array)$definition->mapping;
        }
        return (array)$definition;
    }

    private function profile(int $id): array
    {
        try {
            return $this->profiles->get($id);
        } catch (LocalizedException) {
            throw new NoSuchEntityException(__('Feed profile not found.'));
        }
    }

    private function current(int $id, int $revision): array
    {
        $profile = $this->profile($id);
        if ((int)$profile['revision'] !== $revision) {
            throw $this->conflict(__('The profile changed. Read its current revision and retry.'));
        }
        return $profile;
    }

    private function save(array $input, int $id = 0, int $revision = 0): int
    {
        try {
            return $this->profiles->save($input, $id, $revision);
        } catch (LocalizedException $error) {
            throw $this->mutationError($error, __('The feed definition is invalid. Check its settings and mappings.'));
        }
    }

    private function task(mixed $id, mixed $revision, string $action, string $status): ResultInterface
    {
        $id = $this->positiveInteger($id, 'id');
        $revision = $this->positiveInteger($revision, 'revision');
        $this->current($id, $revision);
        try {
            $this->profiles->task($id, $revision, $action);
        } catch (LocalizedException $error) {
            throw $this->mutationError($error, __('The requested feed operation could not be completed.'));
        }
        return new Result($id, $revision, $status, ['action' => $action]);
    }

    private function mutationError(LocalizedException $error, Phrase $fallback): LocalizedException
    {
        return match ($error->getRawMessage()) {
            'Feed profile not found.' => new NoSuchEntityException(__('Feed profile not found.')),
            'The profile changed. Reload it before continuing.' =>
                $this->conflict(__('The profile changed. Read its current revision and retry.')),
            'This profile is busy. Try again when the current operation finishes.' =>
                $this->conflict(__('The profile is busy. Retry when its operation finishes.')),
            'An operation is already queued for this profile.' =>
                $this->conflict(__('An operation is already queued for this profile.')),
            default => new InputException($fallback),
        };
    }

    private function conflict(Phrase $message): WebapiException
    {
        return new WebapiException($message, 0, 409);
    }
}
