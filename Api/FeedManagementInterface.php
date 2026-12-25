<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Api;

use KramKit\ProductFeed\Api\Data\ProfileInterface;
use KramKit\ProductFeed\Api\Data\ProfilePageInterface;
use KramKit\ProductFeed\Api\Data\ResultInterface;
use KramKit\ProductFeed\Api\Data\TemplatePageInterface;

/** Manage product feeds through Magento's authenticated API. */
interface FeedManagementInterface
{
    /**
     * List saved feed profiles in descending ID order.
     *
     * @param mixed $page
     * @param mixed $pageSize
     * @return \KramKit\ProductFeed\Api\Data\ProfilePageInterface
     */
    public function listProfiles(mixed $page = 1, mixed $pageSize = 20): ProfilePageInterface;

    /**
     * List available templates in ascending code order.
     *
     * @param mixed $page
     * @param mixed $pageSize
     * @return \KramKit\ProductFeed\Api\Data\TemplatePageInterface
     */
    public function listTemplates(mixed $page = 1, mixed $pageSize = 20): TemplatePageInterface;

    /**
     * Return one saved definition.
     *
     * @param mixed $id
     * @return \KramKit\ProductFeed\Api\Data\ProfileInterface
     */
    public function getProfile(mixed $id): ProfileInterface;

    /**
     * Create a feed using the validated Magento profile definition.
     *
     * @param string $definitionJson
     * @return \KramKit\ProductFeed\Api\Data\ResultInterface
     */
    public function create(string $definitionJson): ResultInterface;

    /**
     * Replace a saved profile definition at the given revision.
     *
     * @param mixed $id
     * @param mixed $revision
     * @param string $definitionJson
     * @return \KramKit\ProductFeed\Api\Data\ResultInterface
     */
    public function update(mixed $id, mixed $revision, string $definitionJson): ResultInterface;

    /**
     * Copy a saved definition with schedules and condition confirmation reset.
     *
     * @param mixed $id
     * @param mixed $revision
     * @param string $name
     * @return \KramKit\ProductFeed\Api\Data\ResultInterface
     */
    public function duplicate(mixed $id, mixed $revision, string $name): ResultInterface;

    /**
     * Delete a profile and its history with the exact confirmation DELETE.
     *
     * @param mixed $id
     * @param mixed $revision
     * @param string $confirmation
     * @return \KramKit\ProductFeed\Api\Data\ResultInterface
     */
    public function delete(mixed $id, mixed $revision, string $confirmation): ResultInterface;

    /**
     * Queue a generate or audit action for Magento cron.
     *
     * @param mixed $id
     * @param mixed $revision
     * @param string $action
     * @return \KramKit\ProductFeed\Api\Data\ResultInterface
     */
    public function enqueue(mixed $id, mixed $revision, string $action): ResultInterface;

    /**
     * Request cancellation of an active run.
     *
     * @param mixed $id
     * @param mixed $revision
     * @param mixed $runId
     * @return \KramKit\ProductFeed\Api\Data\ResultInterface
     */
    public function stop(mixed $id, mixed $revision, mixed $runId): ResultInterface;

    /**
     * Return a bounded catalog preview for the saved revision.
     *
     * @param mixed $id
     * @param mixed $revision
     * @param string $sku
     * @return \KramKit\ProductFeed\Api\Data\ResultInterface
     */
    public function preview(mixed $id, mixed $revision, string $sku = ''): ResultInterface;

    /**
     * Verify the current publication using the local pilot checks.
     *
     * @param mixed $id
     * @return \KramKit\ProductFeed\Api\Data\ResultInterface
     */
    public function verify(mixed $id): ResultInterface;

    /**
     * Return queue, publication and latest-run metadata for a saved profile.
     *
     * @param mixed $id
     * @return \KramKit\ProductFeed\Api\Data\ResultInterface
     */
    public function status(mixed $id): ResultInterface;

    /**
     * Deliver a verified current publication to an eligible preconfigured connection.
     *
     * @param mixed $id
     * @param mixed $revision
     * @param mixed $runId
     * @param string $connection
     * @param string $confirmation
     * @return \KramKit\ProductFeed\Api\Data\ResultInterface
     */
    public function deliver(
        mixed $id,
        mixed $revision,
        mixed $runId,
        string $connection,
        string $confirmation
    ): ResultInterface;
}
