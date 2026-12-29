<?php

declare(strict_types=1);

namespace App\Traits;

use App\Enums\JobStatus;
use App\Models\LegalEntity;
use Livewire\Attributes\Computed;

trait WatchesEntitySync
{
    #[Computed]
    public function isSync(): bool
    {
        return $this->getSyncStatus() === JobStatus::PROCESSING->value;
    }

    #[Computed]
    public function isSyncResumable(): bool
    {
        return in_array($this->getSyncStatus(), [JobStatus::PAUSED->value, JobStatus::FAILED->value], true);
    }

    #[Computed]
    public function pendingSyncEntities(): array
    {
        $organization = $this->syncOrganization();
        $entities = array_unique(['', ...$this->syncDependencies(), self::SYNC_ENTITY]);

        return array_values(array_filter($entities, static function (string $entity) use ($organization): bool {
            $status = $organization->getEntityStatus($entity);

            return $status === JobStatus::PROCESSING->value || $status === JobStatus::PROCESSING;
        }));
    }

    public function checkSyncStatus(): void
    {
        $organization = $this->syncOrganization();
        $this->authorize(...$this->syncPermission());
        $organization->refresh();
        unset($this->isSync, $this->isSyncResumable, $this->pendingSyncEntities);

        // Rendering the results of an eHealth search would repeat the remote request.
        if ($this->isEHealthSearch ?? false) {
            $this->dispatch(
                'sync-button-updated',
                disabled: $this->isSync,
                retry: $this->isSyncResumable,
                entities: $this->pendingSyncEntities,
            )->self();
            $this->skipRender();
        }
    }

    protected function getSyncStatus(): string
    {
        $status = $this->syncOrganization()->getEntityStatus(self::SYNC_ENTITY);

        return $status instanceof JobStatus ? $status->value : ($status ?? '');
    }

    protected function syncOrganization(): LegalEntity
    {
        return legalEntity();
    }

    protected function syncDependencies(): array
    {
        return [];
    }

    protected function syncPermission(): array
    {
        return ['sync', self::SYNC_MODEL];
    }
}
