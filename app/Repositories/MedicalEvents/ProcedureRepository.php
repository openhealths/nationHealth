<?php

declare(strict_types=1);

namespace App\Repositories\MedicalEvents;

use App\Enums\Person\ProcedureStatus;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\FocalDevice;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Models\Person\Person;
use App\Models\Preperson;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * @property Procedure $model
 */
class ProcedureRepository extends BaseRepository
{
    protected ?string $employeeUuid;

    protected ?string $employeeFullName;

    public function __construct(Model $model)
    {
        parent::__construct($model);

        $employee = Auth::user()?->getProcedureWriterEmployee();

        $this->employeeUuid = $employee?->uuid;
        $this->employeeFullName = $employee?->fullName;
    }

    private function getEmployeeDisplayValue(?string $employeeUuid): ?string
    {
        if (!$employeeUuid) {
            return null;
        }

        if ($employeeUuid === $this->employeeUuid) {
            return $this->employeeFullName;
        }

        return Employee::query()
            ->select(['uuid', 'party_id'])
            ->with('party:id,last_name,first_name,second_name')
            ->where('uuid', $employeeUuid)
            ->first()
            ?->fullName;
    }

    private function getServiceDisplayValue(?string $serviceId): ?string
    {
        if (!$serviceId) {
            return null;
        }

        return collect(dictionary()->services()->flattened()->toArray())
            ->firstWhere('id', $serviceId)['name'] ?? null;
    }

    /**
     * Store procedure in DB.
     *
     * @param  array  $data
     * @param  Person|Preperson  $patient
     * @return int
     * @throws Throwable
     */
    public function store(array $data, Person|Preperson $patient): int
    {
        [$ownerColumn, $ownerId] = $this->resolveOwner($patient);

        return DB::transaction(function () use ($data, $ownerColumn, $ownerId) {
            foreach ($data as $datum) {
                $basedOn = null;
                $basedOnData = data_get($datum, 'basedOn.0') ?? data_get($datum, 'basedOn');
                if (!empty($basedOnData)) {
                    $basedOn = Repository::identifier()->store($basedOnData['identifier']['value']);
                    Repository::codeableConcept()->attach($basedOn, $basedOnData);
                }

                $codeValue = $datum['code']['identifier']['value'];

                $code = Repository::identifier()->store(
                    $codeValue,
                    $this->getServiceDisplayValue($codeValue),
                );

                Repository::codeableConcept()->attach($code, $datum['code']);

                $encounter = null;
                if (isset($datum['encounter'])) {
                    $encounter = Repository::identifier()->store($datum['encounter']['identifier']['value']);
                    Repository::codeableConcept()->attach($encounter, $datum['encounter']);
                }

                $recordedByValue = $datum['recordedBy']['identifier']['value'];

                $recordedBy = Repository::identifier()->store(
                    $recordedByValue,
                    $this->getEmployeeDisplayValue($recordedByValue),
                );

                Repository::codeableConcept()->attach($recordedBy, $datum['recordedBy']);

                $performer = null;
                $performerData = data_get($datum, 'performer.0') ?? data_get($datum, 'performer');

                if (!empty($performerData)) {
                    $performerValue = $performerData['identifier']['value'];

                    $performer = Repository::identifier()->store(
                        $performerValue,
                        $this->getEmployeeDisplayValue($performerValue),
                    );

                    Repository::codeableConcept()->attach($performer, $performerData);
                }

                $division = null;
                if (isset($datum['division'])) {
                    $division = Repository::identifier()->store($datum['division']['identifier']['value']);
                    Repository::codeableConcept()->attach($division, $datum['division']);
                }

                $managingOrganization = Repository::identifier()->store(
                    $datum['managingOrganization']['identifier']['value'],
                    legalEntity()->name,
                );
                Repository::codeableConcept()->attach($managingOrganization, $datum['managingOrganization']);

                $category = Repository::codeableConcept()->store($datum['category']);

                $procedure = $this->model->create([
                    'uuid' => $datum['uuid'] ?? $datum['id'],
                    $ownerColumn => $ownerId,
                    'status' => $datum['status'],
                    'based_on_id' => $basedOn?->id,
                    'code_id' => $code->id,
                    'performed_date_time' => $datum['performedDateTime'] ?? null,
                    'encounter_id' => $encounter?->id,
                    'recorded_by_id' => $recordedBy->id,
                    'primary_source' => $datum['primarySource'],
                    'performer_id' => $performer?->id,
                    'report_origin_id' => isset($datum['reportOrigin'])
                        ? Repository::codeableConcept()->store($datum['reportOrigin'])->id
                        : null,
                    'division_id' => $division?->id,
                    'managing_organization_id' => $managingOrganization->id,
                    'outcome_id' => isset($datum['outcome'])
                        ? Repository::codeableConcept()->store($datum['outcome'])->id
                        : null,
                    'note' => $datum['note'] ?? null,
                    'category_id' => $category->id,
                ]);

                if (isset($datum['performedPeriod'])) {
                    $procedure->performedPeriod()->create([
                        'start' => $datum['performedPeriod']['start'],
                        'end' => $datum['performedPeriod']['end'],
                    ]);
                }

                if (isset($datum['reasonReferences'])) {
                    foreach ($datum['reasonReferences'] as $reasonReference) {
                        $identifier = Repository::identifier()->store($reasonReference['identifier']['value']);
                        Repository::codeableConcept()->attach($identifier, $reasonReference);

                        $procedure->reasonReferences()->attach($identifier->id);
                    }
                }

                if (isset($datum['complicationDetails'])) {
                    foreach ($datum['complicationDetails'] as $complicationDetail) {
                        $identifier = Repository::identifier()->store(
                            $complicationDetail['identifier']['value'],
                        );
                        Repository::codeableConcept()->attach($identifier, $complicationDetail);

                        $procedure->complicationDetails()->attach($identifier->id);
                    }
                }

                if (isset($datum['paperReferral'])) {
                    Repository::paperReferral()->store($datum['paperReferral'], $procedure);
                }

                if (!empty($datum['usedCodes'])) {
                    $usedCodeIds = [];
                    foreach ($datum['usedCodes'] as $usedCodeData) {
                        $usedCode = Repository::codeableConcept()->store($usedCodeData);

                        $usedCodeIds[] = $usedCode->id;
                    }

                    $procedure->usedCodes()->attach($usedCodeIds);
                }

                if (!empty($datum['usedReferences'])) {
                    $usedReferenceIds = [];

                    foreach ($datum['usedReferences'] as $usedReferenceData) {
                        $equipmentUuid = data_get($usedReferenceData, 'identifier.value');

                        if (!$equipmentUuid) {
                            continue;
                        }

                        $identifier = Repository::identifier()->store($equipmentUuid);
                        Repository::codeableConcept()->attach($identifier, $usedReferenceData);

                        $usedReferenceIds[] = $identifier->id;
                    }

                    $procedure->usedReferences()->attach($usedReferenceIds);
                }

                if (!empty($datum['focalDevice'])) {
                    $this->storeFocalDevices($procedure, $datum['focalDevice']);
                }

                $procedureId = $procedure->id;
            }

            return $procedureId;
        });
    }

    /**
     * Get data that is related to the encounter.
     *
     * @param  string  $encounterUuid
     * @return array|null
     */
    public function get(string $encounterUuid): ?array
    {
        $results = $this->model::with([
            'basedOn.type.coding',
            'code.type.coding',
            'encounter.type.coding',
            'recordedBy.type.coding',
            'performer.type.coding',
            'reportOrigin.coding',
            'division.type.coding',
            'managingOrganization.type.coding',
            'reasonReferences.type.coding',
            'outcome.coding',
            'complicationDetails.type.coding',
            'category.coding',
            'paperReferral',
            'usedCodes.coding',
            'performedPeriod',
            'usedReferences.type.coding',
            'focalDevices.action.coding',
            'focalDevices.manipulated.type.coding',
        ])
            ->whereHas('encounter', fn(Builder $query) => $query->where('value', $encounterUuid))
            ->get()
            ->toArray();

        // Hide array of relationship data, accessories are used
        return array_map(static fn(array $item) => Arr::except($item, ['performedPeriod']), $results);
    }

    /**
     * Get data that is related to the person.
     *
     * @param  int  $personId
     * @return array
     */
    public function getByPersonId(int $personId): array
    {
        return $this->model
            ->withAllRelations()
            ->where('person_id', $personId)
            ->get()
            ->toArray();
    }

    /**
     * Get procedure by id.
     *
     * @param  int  $procedureId
     * @return Procedure
     */
    public function findById(int $procedureId): Procedure
    {
        return $this->model
            ->withAllRelations()
            ->findOrFail($procedureId);
    }

    /**
     * Get procedure by eHealth uuid.
     *
     * @param  string  $uuid
     * @return Procedure
     */
    public function findByUuid(string $uuid): Procedure
    {
        return $this->model
            ->withAllRelations()
            ->where('uuid', $uuid)
            ->firstOrFail();
    }

    public function markAsEnteredInError(
        Procedure $procedure,
        array $statusReason,
        ?string $explanatoryLetter = null,
    ): void {
        DB::transaction(static function () use ($procedure, $statusReason, $explanatoryLetter): void {
            $procedure->loadMissing(['statusReason.coding']);

            $statusReasonModel = $procedure->statusReason
                ? Repository::codeableConcept()->update($procedure->statusReason, $statusReason)
                : Repository::codeableConcept()->store($statusReason);

            $procedure->update([
                'status' => ProcedureStatus::ENTERED_IN_ERROR->value,
                'status_reason_id' => $statusReasonModel->id,
                'explanatory_letter' => $explanatoryLetter,
            ]);
        });
    }

    /**
     * Get paginated procedures related to the patient.
     *
     * @param  Person|Preperson  $patient
     * @param  int  $page
     * @param  int  $pageSize
     * @return LengthAwarePaginator
     */
    public function getPaginatedByPatient(Person|Preperson $patient, int $page, int $pageSize): LengthAwarePaginator
    {
        [$ownerColumn, $ownerId] = $this->resolveOwner($patient);

        return $this->model
            ->withAllRelations()
            ->where($ownerColumn, $ownerId)
            ->latest()
            ->paginate($pageSize, ['*'], 'page', $page);
    }

    /**
     * Sync procedure data and related data by updating or creating.
     *
     * @param  Person|Preperson  $patient
     * @param  array  $validatedData
     * @return void
     * @throws Throwable
     */
    public function sync(Person|Preperson $patient, array $validatedData): void
    {
        [$ownerColumn, $ownerId] = $this->resolveOwner($patient);

        DB::transaction(function () use ($ownerColumn, $ownerId, $validatedData) {
            $apiUuids = collect($validatedData)->pluck('uuid')->toArray();

            $existingProcedures = $this->model->whereIn('uuid', $apiUuids)
                ->withAllRelations()
                ->get()
                ->keyBy('uuid');

            foreach ($validatedData as $data) {
                $existing = $existingProcedures->get($data['uuid']);

                $basedOn = $this->syncIdentifier($existing, $data['based_on'] ?? null, 'basedOn');
                $statusReason = $this->syncCodeableConcept($existing, $data['status_reason'] ?? null, 'statusReason');
                $code = $this->syncIdentifier($existing, $data['code'], 'code');
                $encounter = $this->syncIdentifier($existing, $data['encounter'] ?? null, 'encounter');
                $originEpisode = $this->syncIdentifier($existing, $data['origin_episode'] ?? null, 'originEpisode');
                $recordedBy = $this->syncIdentifier($existing, $data['recorded_by'], 'recordedBy');
                $performerData = data_get($data, 'performer.0') ?? ($data['performer'] ?? null);
                $performer = $this->syncIdentifier($existing, $performerData, 'performer');
                $reportOrigin = $this->syncCodeableConcept($existing, $data['report_origin'] ?? null, 'reportOrigin');
                $division = $this->syncIdentifier($existing, $data['division'] ?? null, 'division');
                $managingOrganization = $this->syncIdentifier($existing, $data['managing_organization'], 'managingOrganization');
                $outcome = $this->syncCodeableConcept($existing, $data['outcome'] ?? null, 'outcome');
                $category = $this->syncCodeableConcept($existing, $data['category'], 'category');

                $procedureData = [
                    $ownerColumn => $ownerId,
                    'status' => $data['status'],
                    'status_reason_id' => $statusReason?->id,
                    'primary_source' => $data['primary_source'],
                    'note' => $data['note'] ?? null,
                    'explanatory_letter' => $data['explanatory_letter'] ?? null,
                    'based_on_id' => $basedOn?->id,
                    'code_id' => $code->id,
                    'performed_date_time' => $data['performed_date_time'] ?? null,
                    'encounter_id' => $encounter?->id,
                    'origin_episode_id' => $originEpisode?->id,
                    'recorded_by_id' => $recordedBy->id,
                    'performer_id' => $performer?->id,
                    'report_origin_id' => $reportOrigin?->id,
                    'division_id' => $division?->id,
                    'managing_organization_id' => $managingOrganization->id,
                    'outcome_id' => $outcome?->id,
                    'category_id' => $category->id,
                ];

                if ($existing) {
                    $existing->update($procedureData);
                    $procedure = $existing;
                } else {
                    $procedure = $this->model->create(
                        array_merge(['uuid' => $data['uuid']], $procedureData),
                    );
                }

                if (isset($data['paper_referral'])) {
                    Repository::paperReferral()->sync($data['paper_referral'], $procedure, $existing);
                }

                Repository::period()->sync($procedure, $data['performed_period'] ?? [], 'performedPeriod');

                $this->syncPivot(
                    $procedure,
                    'reasonReferences',
                    $this->syncIdentifiers($existing, $data['reason_references'] ?? [], 'reasonReferences'),
                );

                $this->syncPivot(
                    $procedure,
                    'complicationDetails',
                    $this->syncIdentifiers($existing, $data['complication_details'] ?? [], 'complicationDetails'),
                );

                $this->syncPivot(
                    $procedure,
                    'usedReferences',
                    $this->syncIdentifiers($existing, $data['used_references'] ?? [], 'usedReferences'),
                );

                $this->syncPivot(
                    $procedure,
                    'usedCodes',
                    $this->syncCodeableConcepts($existing, $data['used_codes'] ?? [], 'usedCodes'),
                );

                $this->syncFocalDevices(
                    $procedure,
                    $data['focal_device'] ?? [],
                );
            }
        });
    }

    /**
     * Get the episode for the clinical impression based on the provided UUID to display the selected supporting info.
     *
     * @param  array  $uuids
     * @return array
     */
    public function getDetailsMapByUuids(array $uuids): array
    {
        return $this->model->whereIn('uuid', $uuids)
            ->with(['code', 'performedPeriod'])
            ->get()
            ->mapWithKeys(fn(Procedure $procedure) => [
                $procedure->uuid => [
                    'ehealthInsertedAt' => convertToAppDateFormat($procedure->performedDateTime ?? $procedure->performedPeriod?->start),
                    'codeCode' => $procedure->code?->value,
                    'codeDisplayValue' => $procedure->code?->displayValue,
                    'type' => 'procedure',
                ],
            ])
            ->toArray();
    }

    private function storeFocalDevices(Procedure $procedure, array $focalDevices): void
    {
        foreach ($focalDevices as $focalDevice) {
            $manipulated = Repository::identifier()->store($focalDevice['manipulated']['identifier']['value']);
            Repository::codeableConcept()->attach($manipulated, $focalDevice['manipulated']);
            $action = isset($focalDevice['action']) ? Repository::codeableConcept()->store($focalDevice['action']) : null;
            $procedure->focalDevices()->create([
                'action_id' => $action?->id,
                'manipulated_id' => $manipulated->id,
            ]);
        }
    }

    private function syncFocalDevices(Procedure $procedure, array $focalDevices): void
    {
        $existingFocalDevices = $procedure->relationLoaded('focalDevices') ? $procedure->focalDevices : collect();

        if (empty($focalDevices)) {
            $existingFocalDevices->each(fn(FocalDevice $focalDevice) => $focalDevice->delete());

            return;
        }

        foreach ($focalDevices as $index => $focalDevice) {
            $existingFocalDevice = $existingFocalDevices[$index] ?? null;

            if ($existingFocalDevice) {
                $manipulated = $this->syncIdentifier(
                    $existingFocalDevice,
                    $focalDevice['manipulated'],
                    'manipulated',
                );

                $action = isset($focalDevice['action']) ? $this->syncCodeableConcept($existingFocalDevice, $focalDevice['action'], 'action') : null;

                $existingFocalDevice->update([
                    'action_id' => $action?->id,
                    'manipulated_id' => $manipulated->id,
                ]);

                continue;
            }

            $this->storeFocalDevices($procedure, [$focalDevice]);
        }

        foreach ($existingFocalDevices->slice(count($focalDevices)) as $extra) {
            $extra->delete();
        }
    }
}
