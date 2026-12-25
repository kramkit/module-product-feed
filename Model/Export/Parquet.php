<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Export;

use KramKit\ProductFeed\Model\Artifacts;
use KramKit\ProductFeed\Model\Channel\Layout;
use KramKit\ProductFeed\Model\Diagnostics\Pilot;
use KramKit\ProductFeed\Model\Profiles;
use KramKit\ProductFeed\Model\Remote\Failure;

class Parquet
{
    public function __construct(
        private readonly Profiles $profiles,
        private readonly Artifacts $artifacts,
        private readonly Pilot $pilot,
        private readonly ParquetWriter $writer
    ) {
    }

    public function export(int $id, ?string $name = null): array
    {
        if ($name !== null && !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,119}\.parquet$/D', $name)) {
            throw new Failure('invalid_parquet_name');
        }
        return $this->profiles->locked($id, function (array $profile) use ($id, $name): array {
            $check = $this->pilot->run($id);
            if ($check['status'] !== 'ready') {
                throw new Failure($check['blockers'][0]['code'] ?? 'publication_unapproved');
            }
            $runId = (int)$profile['published_id'];
            $run = $this->profiles->run($runId);
            $summary = $run['summary'];
            if ((int)$run['id'] !== $runId || (int)$run['profile_id'] !== $id
                || (int)$run['revision'] !== (int)$profile['revision'] || $run['status'] !== 'published'
                || ($check['checks']['snapshot_rows'] ?? null) !== ($summary['counts']['eligible'] ?? null)
            ) {
                throw new Failure('publication_changed');
            }
            $definition = $profile['definition'];
            $fields = array_keys(Layout::resolve($definition['channel'], $definition['format'], $definition['layout'] ?? '')['fields']);
            $name ??= $id . '-' . $runId . '.parquet';
            $path = $this->artifacts->path($runId, 'offers.jsonl');
            return $this->writer->write($path, $name, $fields, $id, $runId, $summary['counts']['eligible'], $summary['offers_hash']);
        });
    }
}
