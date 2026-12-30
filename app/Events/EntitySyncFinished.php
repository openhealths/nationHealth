<?php

declare(strict_types=1);

namespace App\Events;

use App\Enums\JobStatus;
use App\Models\LegalEntity;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

class EntitySyncFinished implements ShouldBroadcast, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;

    public function __construct(
        private readonly int $legalEntityId,
        public readonly string $entity,
    ) {}

    public static function dispatchFor(LegalEntity $legalEntity): void
    {
        // Each import can span several batches. Only the saved status releases its lock.
        foreach ([
            '',
            LegalEntity::ENTITY_DIVISION,
            LegalEntity::ENTITY_HEALTHCARE_SERVICE,
            LegalEntity::ENTITY_EMPLOYEE,
            LegalEntity::ENTITY_EMPLOYEE_REQUEST,
            LegalEntity::ENTITY_EMPLOYEE_ROLE,
            LegalEntity::ENTITY_DECLARATION,
            LegalEntity::ENTITY_EQUIPMENT,
            LegalEntity::ENTITY_CONNECTION,
            LegalEntity::ENTITY_CONTRACT,
            LegalEntity::ENTITY_CONTRACT_REQUEST,
        ] as $entity) {
            $value = $legalEntity->getChanges()[$entity . 'sync_status'] ?? null;
            if ($value !== null && JobStatus::tryFrom($value)?->blocksSync() === false) {
                self::dispatch($legalEntity->id, $entity);
            }
        }
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('sync.' . $this->legalEntityId);
    }

    public function broadcastWhen(): bool
    {
        return realtimeUpdatesEnabled();
    }
}
