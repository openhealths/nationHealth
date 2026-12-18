<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Classes\eHealth\Api\Responses\Collections\EquipmentDetails;
use App\Classes\eHealth\Api\Responses\Collections\EquipmentGetMany;
use App\Dto\Equipment\Model as EquipmentData;
use App\Enums\Equipment\Status;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\Equipment;
use App\Models\EquipmentName;
use App\Models\LegalEntity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

class EquipmentRepository
{
    /**
     * Create or update equipment with its relationships and names.
     *
     * @param  EquipmentData  $data
     * @param  Equipment  $equipment
     * @return Equipment
     * @param  bool  $allowMissingRecorder
     * @param  bool  $allowMissingParent
     * @throws Throwable
     */
    public function save(
        EquipmentData $data,
        Equipment $equipment,
        bool $allowMissingRecorder = false,
        bool $allowMissingParent = false,
    ): Equipment {
        return DB::transaction(function () use ($data, $equipment, $allowMissingRecorder, $allowMissingParent): Equipment {
            if ($data->legalEntityUuid !== null && $data->legalEntityUuid !== $equipment->legalEntity()->value('uuid')) {
                throw new UnexpectedValueException(
                    'Equipment does not belong to the legal entity',
                );
            }

            objectMapper()->map($data, $equipment);

            $this->setRelationshipIds($data, $equipment, $allowMissingRecorder, $allowMissingParent);
            $equipment->saveOrFail();

            $equipment->names()->delete();
            $equipment->names()->createMany($data->names);

            return $equipment;
        });
    }

    /**
     * Update equipment statuses and eHealth update metadata.
     *
     * @param  EquipmentData  $data
     * @param  Equipment  $equipment
     * @return void
     * @throws Throwable
     */
    public function updateStatus(EquipmentData $data, Equipment $equipment): void
    {
        $equipment->fill([
            'status' => $data->status,
            'availability_status' => $data->availabilityStatus,
            'error_reason' => $data->errorReason,
            'ehealth_updated_at' => $data->ehealthUpdatedAt,
            'ehealth_updated_by' => $data->ehealthUpdatedBy,
        ]);

        $equipment->saveOrFail();
    }

    /**
     * Delete a draft equipment with its names.
     * The record is locked and its status is checked again, since it may be registered or deleted after the policy check.
     * The names are deleted first, since they reference the equipment.
     *
     * @param  Equipment  $equipment
     * @return bool False when the equipment is no longer a draft.
     * @throws Throwable
     */
    public function deleteDraft(Equipment $equipment): bool
    {
        return DB::transaction(static function () use ($equipment): bool {
            $draft = Equipment::whereKey($equipment->id)->lockForUpdate()->first();

            if ($draft?->status !== Status::DRAFT) {
                return false;
            }

            $draft->names()->delete();
            $draft->delete();

            return true;
        });
    }

    /**
     * Sync equipment and related names for the legal entity.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EquipmentGetMany  $equipments
     * @param  bool  $resolveParents
     * @return void
     * @throws Throwable
     */
    public function sync(LegalEntity $legalEntity, EquipmentGetMany $equipments, bool $resolveParents = false): void
    {
        if ($equipments->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($legalEntity, $equipments, $resolveParents): void {
            $items = $equipments->toBase()->map(static fn(EquipmentDetails $details): EquipmentData => objectMapper()->map($details, EquipmentData::class));

            $divisionIds = $legalEntity->divisions()
                ->whereIn('uuid', $items->pluck('divisionUuid')->filter()->unique())
                ->pluck('id', 'uuid');

            $recorderIds = Employee::whereIn('uuid', $items->pluck('recorderUuid')->filter()->unique())
                ->pluck('id', 'uuid');

            $rows = $items->map(static function (EquipmentData $data) use ($legalEntity, $divisionIds, $recorderIds): array {
                if ($data->legalEntityUuid !== $legalEntity->uuid) {
                    throw new UnexpectedValueException("Equipment $data->uuid does not belong to the legal entity");
                }

                if ($data->divisionUuid !== null && !$divisionIds->has($data->divisionUuid)) {
                    throw new UnexpectedValueException("Division $data->divisionUuid is not found in the legal entity");
                }

                return [
                    ...objectMapper()->map($data, Equipment::class)->getAttributes(),
                    'legal_entity_id' => $legalEntity->id,
                    'division_id' => $data->divisionUuid === null ? null : $divisionIds[$data->divisionUuid],
                    'parent_id' => null,
                    'recorder' => $data->recorderUuid === null ? null : $recorderIds->get($data->recorderUuid),
                ];
            });

            $equipmentUuids = $items->pluck('uuid')->unique();

            if (
                Equipment::whereIn('uuid', $equipmentUuids)
                    ->where(static function ($query) use ($legalEntity): void {
                        $query->whereNull('legal_entity_id')
                            ->orWhere('legal_entity_id', '!=', $legalEntity->id);
                    })
                    ->exists()
            ) {
                throw new UnexpectedValueException('Equipment UUID belongs to another legal entity');
            }

            Equipment::upsert($rows->all(), 'uuid', array_values(array_diff(new Equipment()->getFillable(), ['uuid', 'parent_id', 'legal_entity_id'])));

            $equipmentIds = Equipment::where('legal_entity_id', $legalEntity->id)
                ->whereIn('uuid', $equipmentUuids)
                ->pluck('id', 'uuid');

            if ($equipmentIds->count() !== $equipmentUuids->count()) {
                throw new UnexpectedValueException('Equipment synchronization legal entity mismatch');
            }

            $names = $items->flatMap(
                static fn(EquipmentData $data): array => array_map(
                    static fn(array $name): array => [
                        ...$name,
                        'equipment_id' => $equipmentIds[$data->uuid],
                    ],
                    $data->names,
                ),
            )->all();

            EquipmentName::whereIn('equipment_id', $equipmentIds->values())
                ->delete();

            if ($names !== []) {
                EquipmentName::insert($names);
            }

            if ($resolveParents) {
                $this->syncParents($legalEntity, $equipments, allowMissingParents: true);
            }
        });
    }

    /**
     * Synchronize a single equipment with validated eHealth data.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EquipmentData  $data
     * @param  Equipment  $equipment
     * @return Equipment
     * @throws Throwable
     */
    public function syncOne(LegalEntity $legalEntity, EquipmentData $data, Equipment $equipment): Equipment
    {
        if ($equipment->legalEntityId !== $legalEntity->id || $data->legalEntityUuid !== $legalEntity->uuid) {
            throw new UnexpectedValueException('Equipment does not belong to the legal entity');
        }

        if ($equipment->uuid === null || $equipment->uuid !== $data->uuid) {
            throw new UnexpectedValueException('Equipment UUID mismatch');
        }

        return $this->save(
            $data,
            $equipment,
            allowMissingRecorder: true,
            allowMissingParent: true,
        )->refresh();
    }

    /**
     * Synchronize parent relationships after equipment has been stored.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EquipmentGetMany  $equipments
     * @param  bool  $allowMissingParents
     * @return void
     * @throws Throwable
     */
    public function syncParents(
        LegalEntity $legalEntity,
        EquipmentGetMany $equipments,
        bool $allowMissingParents = false,
    ): void {
        if ($equipments->isEmpty()) {
            return;
        }

        DB::transaction(static function () use ($legalEntity, $equipments, $allowMissingParents): void {
            $items = $equipments->toBase()->map(static fn(EquipmentDetails $details): EquipmentData => objectMapper()->map($details, EquipmentData::class));

            $equipmentIds = Equipment::where('legal_entity_id', $legalEntity->id)
                ->whereIn(
                    'uuid',
                    $items->pluck('uuid')
                        ->merge($items->pluck('parentUuid'))
                        ->filter()
                        ->unique(),
                )
                ->pluck('id', 'uuid');

            foreach ($items as $data) {
                if ($data->legalEntityUuid !== $legalEntity->uuid) {
                    throw new UnexpectedValueException("Equipment $data->uuid does not belong to the legal entity");
                }

                if (!$equipmentIds->has($data->uuid)) {
                    throw new UnexpectedValueException("Equipment $data->uuid is not found");
                }

                if ($data->parentUuid !== null && !$equipmentIds->has($data->parentUuid)) {
                    if (!$allowMissingParents) {
                        throw new UnexpectedValueException("Parent equipment $data->parentUuid is not found");
                    }

                    Log::warning('Parent equipment is not available locally', [
                        'equipment_uuid' => $data->uuid,
                        'parent_uuid' => $data->parentUuid,
                    ]);
                }

                Equipment::whereKey($equipmentIds[$data->uuid])->update([
                    'parent_id' => $data->parentUuid === null ? null : $equipmentIds->get($data->parentUuid),
                ]);
            }
        });
    }

    /**
     * Set equipment relationship IDs.
     *
     * @param  EquipmentData  $data
     * @param  Equipment  $equipment
     * @param  bool  $allowMissingRecorder
     * @param  bool  $allowMissingParent
     * @return void
     */
    protected function setRelationshipIds(
        EquipmentData $data,
        Equipment $equipment,
        bool $allowMissingRecorder = false,
        bool $allowMissingParent = false,
    ): void {
        $divisionId = filled($data->divisionUuid)
            ? Division::where('legal_entity_id', $equipment->legalEntityId)
                ->whereUuid($data->divisionUuid)
                ->value('id') : null;

        if (filled($data->divisionUuid) && $divisionId === null) {
            throw new UnexpectedValueException("Division $data->divisionUuid is not found in the legal entity");
        }

        $equipment->divisionId = $divisionId;
        $parentId = filled($data->parentUuid)
            ? Equipment::where('legal_entity_id', $equipment->legalEntityId)
                ->whereUuid($data->parentUuid)
                ->value('id') : null;

        if (filled($data->parentUuid) && $parentId === null && !$allowMissingParent) {
            throw new UnexpectedValueException("Parent equipment $data->parentUuid is not found");
        }

        $equipment->parentId = $parentId;
        $recorderId = filled($data->recorderUuid) ? Employee::whereUuid($data->recorderUuid)->value('id') : null;

        if ($recorderId === null && !$allowMissingRecorder) {
            throw new UnexpectedValueException("Recorder $data->recorderUuid is not found");
        }

        $equipment->recorder = $recorderId;
    }
}
