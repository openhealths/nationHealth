<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\Api\Responses\Collections\EquipmentGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Repositories\Repository;
use Throwable;

class EquipmentParentsSync extends EquipmentSync
{
    /**
     * Synchronize parent relationships after all equipment pages are stored.
     *
     * @param  EHealthResponse|null  $response
     * @return void
     * @throws Throwable
     */
    protected function processResponse(?EHealthResponse $response): void
    {
        /** @var EquipmentGetMany|null $equipmentData */
        $equipmentData = $response?->validate();

        if ($equipmentData === null || $equipmentData->isEmpty()) {
            return;
        }

        Repository::equipment()->syncParents($this->legalEntity, $equipmentData);
    }

    /**
     * Get next entity job if needed.
     *
     * @return EHealthJob|null
     */
    protected function getNextEntityJob(): ?EHealthJob
    {
        return $this->standalone || !$this->nextEntity ? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin) : $this->nextEntity;
    }
}
