<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Bus\Batch;
use Illuminate\Support\Str;
use Illuminate\Bus\PendingBatch;
use Illuminate\Bus\DatabaseBatchRepository;

class EHealthDatabaseBatchRepository extends DatabaseBatchRepository
{
    /**
     * Read the sync entity from an already loaded batch using the queue driver's option format.
     *
     * @param  string|null  $options
     * @return string|null
     */
    public function getSyncEntity(?string $options): ?string
    {
        return $options ? ($this->unserialize($options)['sync_entity'] ?? null) : null;
    }

    public function store(PendingBatch $batch): Batch
    {
        $id = (string) Str::orderedUuid();

        $legalEntityId = $batch->options['legal_entity_id'] ?? null;

        unset($batch->options['legal_entity_id']);

        $attributes = [
            'id' => $id,
            'name' => $batch->name,
            'total_jobs' => 0,
            'pending_jobs' => 0,
            'failed_jobs' => 0,
            'failed_job_ids' => '[]',
            'options' => $this->serialize($batch->options),
            'legal_entity_id' => $legalEntityId,
            'created_at' => time(),
            'cancelled_at' => null,
            'finished_at' => null,
        ];

        $this->connection->table($this->table)->insert($attributes);

        // All initial values are known here. Laravel refreshes the counters after adding the jobs.
        return $this->toBatch((object) $attributes);
    }
}
