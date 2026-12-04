<?php

declare(strict_types=1);

namespace App\Repositories\MedicalEvents;

use App\Core\Arr;
use App\Enums\Person\MergedPersonStatus;
use App\Models\MedicalEvents\Sql\DeviceDispense;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Quantity;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Services\MedicalEvents\FhirResource;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * @property DeviceDispense $model
 */
class DeviceDispenseRepository extends BaseRepository
{
    public function findForPatientByUuid(Person|Preperson $patient, string $uuid): ?DeviceDispense
    {
        $deviceDispense = $this->model->readableFor($patient, true)->whereUuid($uuid)->first();
        if ($deviceDispense === null && $this->model->whereUuid($uuid)->exists()) {
            throw (new ModelNotFoundException())->setModel(DeviceDispense::class, [$uuid]);
        }

        return $deviceDispense;
    }

    /**
     * Store device dispenses in DB.
     *
     * @param  array  $data
     * @param  Person|Preperson  $patient
     * @return void
     * @throws Throwable
     */
    public function store(array $data, Person|Preperson $patient): void
    {
        [$ownerColumn, $ownerId] = $this->resolveOwner($patient);

        DB::transaction(function () use ($data, $ownerColumn, $ownerId) {
            foreach ($data as $datum) {
                $basedOn = isset($datum['basedOn'])
                    ? $this->storeIdentifier($datum['basedOn'])
                    : null;
                $performer = $this->storeIdentifier($datum['performer']);
                $location = $this->storeIdentifier($datum['location']);
                $performerLegalEntityData = FhirResource::make()
                    ->coding('eHealth/resources', 'legal_entity')
                    ->toIdentifier(legalEntity()->uuid);
                $performerLegalEntityData['displayValue'] = legalEntity()->name;
                $performerLegalEntity = $this->storeIdentifier($performerLegalEntityData);
                $program = isset($datum['program'])
                    ? $this->storeIdentifier($datum['program'])
                    : null;
                $partOf = isset($datum['partOf'])
                    ? $this->storeIdentifier($datum['partOf'])
                    : null;
                $encounter = $this->storeIdentifier($datum['encounter']);

                $deviceDispense = $this->model->create([
                    'uuid' => $datum['uuid'] ?? $datum['id'],
                    $ownerColumn => $ownerId,
                    'based_on_id' => $basedOn?->id,
                    'status' => $datum['status'],
                    'primary_source' => $datum['primarySource'] ?? null,
                    'report_origin_id' => isset($datum['reportOrigin']) ? Repository::codeableConcept()->store($datum['reportOrigin'])->id : null,
                    'performer_id' => $performer->id,
                    'external_provider' => isset($datum['externalProvider']) ? Arr::toSnakeCase($datum['externalProvider']) : null,
                    'location_id' => $location->id,
                    'when_handed_over' => $datum['whenHandedOver'],
                    'note' => $datum['note'] ?? null,
                    'performer_legal_entity_id' => $performerLegalEntity?->id,
                    'program_id' => $program?->id,
                    'part_of_id' => $partOf?->id,
                    'encounter_id' => $encounter->id,
                    'context_episode_id' => $datum['contextEpisodeId'] ?? null,
                    'origin_episode_id' => $datum['originEpisodeId'] ?? null,
                    'status_reason_id' => isset($datum['statusReason'])
                        ? Repository::codeableConcept()->store($datum['statusReason'])->id
                        : null,
                    'explanatory_letter' => $datum['explanatoryLetter'] ?? null,
                    'ehealth_inserted_at' => $datum['ehealthInsertedAt'] ?? null,
                    'ehealth_updated_at' => $datum['ehealthUpdatedAt'] ?? null
                ]);

                foreach ($datum['details'] as $detail) {
                    $device = isset($detail['device'])
                        ? $this->storeIdentifier($detail['device'])
                        : null;
                    $programDevice = isset($detail['programDevice'])
                        ? $this->storeIdentifier($detail['programDevice'])
                        : null;
                    $quantity = Quantity::create($detail['quantity']);

                    $deviceDispense->details()->create([
                        'device_id' => $device?->id,
                        'device_code_id' => isset($detail['deviceCode'])
                            ? Repository::codeableConcept()->store($detail['deviceCode'])->id
                            : null,
                        'program_device_id' => $programDevice?->id,
                        'quantity_id' => $quantity->id,
                        'sell_price' => $detail['sellPrice'] ?? null,
                        'reimbursement_amount' => $detail['reimbursementAmount'] ?? null,
                        'discount_amount' => $detail['discountAmount'] ?? null
                    ]);
                }

                if (isset($datum['supportingInfo'])) {
                    foreach ($datum['supportingInfo'] as $supporting) {
                        $identifier = $this->storeIdentifier($supporting);

                        $deviceDispense->supportingInfo()->attach($identifier->id);
                    }
                }
            }
        });
    }

    public function get(string $encounterUuid): array
    {
        return $this->model
            ->withAllRelations()
            ->forEncounter($encounterUuid)
            ->get()
            ->toArray();
    }

    /**
     * Resolve context episode UUIDs for device dispense encounters.
     *
     * @param  Person|Preperson  $patient
     * @param  array  $encounterUuids
     * @param  bool  $hasPatientAccess
     * @return array
     */
    public function getEpisodeIdsByEncounterUuids(
        Person|Preperson $patient,
        array $encounterUuids,
        bool $hasPatientAccess
    ): array {
        if (empty($encounterUuids)) {
            return [];
        }

        return Encounter::readableFor($patient, $hasPatientAccess)
            ->whereIn('uuid', $encounterUuids)
            ->with('episode')
            ->get(['uuid', 'episode_id'])
            ->pluck('episode.value', 'uuid')
            ->filter()
            ->all();
    }

    /**
     * Ensure device dispenses belong to the patient context.
     *
     * @param  Person|Preperson  $patient
     * @param  array  $data
     * @return void
     */
    public function assertPatientSubjects(Person|Preperson $patient, array $data): void
    {
        $patientUuids = collect([$patient->uuid]);

        if ($patient instanceof Person) {
            $patientUuids = $patientUuids->merge(
                $patient->mergedPersons()
                    ->whereStatus(MergedPersonStatus::MERGED)
                    ->pluck('merged_uuid')
            );
        }

        foreach ($data as $datum) {
            if (!isset($datum['subject'])) {
                continue;
            }

            $subjectUuid = data_get($datum, 'subject.identifier.value');

            if (!$patientUuids->containsStrict($subjectUuid)) {
                throw new InvalidArgumentException(
                    'Device dispense subject does not match its patient context.'
                );
            }
        }
    }

    /**
     * Sync device dispenses and their related data.
     *
     * @param  Person|Preperson  $patient
     * @param  array  $validatedData
     * @return void
     * @throws Throwable
     */
    public function sync(Person|Preperson $patient, array $validatedData): void
    {
        $this->assertPatientSubjects($patient, $validatedData);

        [$ownerColumn, $ownerId] = $this->resolveOwner($patient);

        DB::transaction(function () use ($patient, $ownerColumn, $ownerId, $validatedData) {
            $existingDeviceDispenses = $this->model
                ->whereIn('uuid', collect($validatedData)->pluck('uuid')->toArray())
                ->lockForUpdate()
                ->withAllRelations()
                ->get()
                ->keyBy('uuid');

            $patientDeviceDispenseUuids = $this->model
                ->readableFor($patient, true)
                ->whereIn('uuid', $existingDeviceDispenses->keys()->all())
                ->pluck('uuid');

            foreach ($validatedData as $data) {
                $existing = $existingDeviceDispenses->get($data['uuid']);

                if ($existing && !$patientDeviceDispenseUuids->containsStrict($data['uuid'])) {
                    throw (new ModelNotFoundException())->setModel(DeviceDispense::class, [$data['uuid']]);
                }

                $subject = isset($data['subject']) ? $this->syncIdentifier($existing, $data['subject'], 'subject') : $existing?->subject;
                $basedOn = isset($data['based_on'])
                    ? $this->syncIdentifier($existing, $data['based_on'], 'basedOn')
                    : null;
                $performer = $this->syncIdentifier($existing, $data['performer'] ?? null, 'performer');
                $location = $this->syncIdentifier($existing, $data['location'] ?? null, 'location');
                $performerLegalEntity = isset($data['performer_legal_entity'])
                    ? $this->syncIdentifier($existing, $data['performer_legal_entity'], 'performerLegalEntity')
                    : null;
                $program = isset($data['program'])
                    ? $this->syncIdentifier($existing, $data['program'], 'program')
                    : null;
                $partOf = isset($data['part_of'])
                    ? $this->syncIdentifier($existing, $data['part_of'], 'partOf')
                    : null;
                $encounter = $this->syncIdentifier($existing, $data['encounter'] ?? null, 'encounter');
                $statusReason = isset($data['status_reason'])
                    ? $this->syncCodeableConcept($existing, $data['status_reason'], 'statusReason')
                    : null;
                $reportOrigin = array_key_exists('report_origin', $data) ? $this->syncCodeableConcept($existing, $data['report_origin'], 'reportOrigin') : $existing?->reportOrigin;

                $deviceDispenseData = [
                    'subject_id' => $subject?->id,
                    'based_on_id' => $basedOn?->id,
                    'status' => $data['status'],
                    'primary_source' => $data['primary_source'] ?? $existing?->primarySource,
                    'report_origin_id' => $reportOrigin?->id,
                    'performer_id' => $performer?->id,
                    'external_performer' => array_key_exists('external_performer', $data) ? $data['external_performer'] : $existing?->externalPerformer,
                    'external_provider' => array_key_exists('external_provider', $data) ? $data['external_provider'] : $existing?->externalProvider,
                    'location_id' => $location?->id,
                    'when_handed_over' => $data['when_handed_over'] ?? null,
                    'note' => $data['note'] ?? null,
                    'performer_legal_entity_id' => $performerLegalEntity?->id,
                    'program_id' => $program?->id,
                    'payment_id' => array_key_exists('payment_id', $data) ? $data['payment_id'] : $existing?->paymentId,
                    'payment_amount' => array_key_exists('payment_amount', $data) ? $data['payment_amount'] : $existing?->paymentAmount,
                    'part_of_id' => $partOf?->id,
                    'encounter_id' => $encounter?->id,
                    'context_episode_id' => array_key_exists('context_episode_id', $data) ? $data['context_episode_id'] : $existing?->contextEpisodeId,
                    'origin_episode_id' => array_key_exists('origin_episode_id', $data) ? $data['origin_episode_id'] : $existing?->originEpisodeId,
                    'status_reason_id' => $statusReason?->id,
                    'explanatory_letter' => $data['explanatory_letter'] ?? null,
                    'ehealth_inserted_at' => $data['ehealth_inserted_at'] ?? $existing?->getRawOriginal('ehealth_inserted_at'),
                    'ehealth_inserted_by' => $data['ehealth_inserted_by'] ?? $existing?->ehealthInsertedBy,
                    'ehealth_updated_at' => $data['ehealth_updated_at'] ?? $existing?->getRawOriginal('ehealth_updated_at'),
                    'ehealth_updated_by' => $data['ehealth_updated_by'] ?? $existing?->ehealthUpdatedBy
                ];

                if ($existing) {
                    $existing->update($deviceDispenseData);
                    $deviceDispense = $existing;
                } else {
                    $deviceDispense = $this->model->create(
                        array_merge(
                            [
                                'uuid' => $data['uuid'],
                                $ownerColumn => $ownerId
                            ],
                            $deviceDispenseData
                        )
                    );
                }

                $this->syncDetails($deviceDispense, $data['details']);

                $this->syncPivot(
                    $deviceDispense,
                    'supportingInfo',
                    $this->syncIdentifiers(
                        $existing,
                        $data['supporting_info'] ?? [],
                        'supportingInfo'
                    )
                );
            }
        });
    }

    /**
     * Sync device dispense details.
     *
     * @param  DeviceDispense  $deviceDispense
     * @param  array  $details
     * @return void
     */
    private function syncDetails(DeviceDispense $deviceDispense, array $details): void
    {
        $existingDetails = $deviceDispense->relationLoaded('details') ? $deviceDispense->details : collect();

        foreach ($details as $index => $detail) {
            $existingDetail = $existingDetails[$index] ?? null;

            $device = isset($detail['device']) ? $this->syncIdentifier($existingDetail, $detail['device'], 'device') : null;
            $deviceCode = isset($detail['device_code']) ? $this->syncCodeableConcept($existingDetail, $detail['device_code'], 'deviceCode') : null;
            $programDevice = isset($detail['program_device']) ? $this->syncIdentifier($existingDetail, $detail['program_device'], 'programDevice') : null;
            $quantity = Repository::quantity()->sync($existingDetail?->quantity, $detail['quantity']);

            $detailData = [
                'device_id' => $device?->id,
                'device_code_id' => $deviceCode?->id,
                'program_device_id' => $programDevice?->id,
                'quantity_id' => $quantity?->id,
                'sell_price' => $detail['sell_price'] ?? null,
                'reimbursement_amount' => $detail['reimbursement_amount'] ?? null,
                'discount_amount' => $detail['discount_amount'] ?? null
            ];

            if ($existingDetail) {
                $existingDetail->update($detailData);

                continue;
            }

            $deviceDispense->details()->create($detailData);
        }

        foreach ($existingDetails->slice(count($details)) as $extra) {
            $quantity = $extra->quantity;
            $extra->delete();
            $quantity?->delete();
        }
    }

    private function storeIdentifier(array $data)
    {
        $identifier = Repository::identifier()->store(
            $data['identifier']['value'],
            $data['display_value'] ?? $data['displayValue'] ?? null
        );
        Repository::codeableConcept()->attach($identifier, $data);

        return $identifier;
    }
}
