<?php

declare(strict_types=1);

namespace App\Repositories\MedicalEvents;

use App\Enums\JobStatus;
use App\Enums\Person\DiagnosticReportStatus;
use App\Enums\Person\ObservationStatus;
use App\Models\EhealthLink;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Observation;
use App\Models\Person\Person;
use App\Models\Preperson;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * @property DiagnosticReport $model
 */
class DiagnosticReportRepository extends BaseRepository
{
    protected ?string $employeeUuid;

    protected ?string $employeeFullName;

    public function __construct(Model $model)
    {
        parent::__construct($model);

        $employee = Auth::user()?->getDiagnosticReportWriterEmployee();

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
     * Store condition in DB.
     *
     * @param  array  $data
     * @param  Person|Preperson  $patient
     * @return int|null
     * @throws Throwable
     */
    public function store(array $data, Person|Preperson $patient): ?int
    {
        [$ownerColumn, $ownerId] = $this->resolveOwner($patient);

        return DB::transaction(function () use ($data, $ownerColumn, $ownerId) {
            foreach ($data as $datum) {
                $codeValue = $datum['code']['identifier']['value'];

                $code = Repository::identifier()->store(
                    $codeValue,
                    $this->getServiceDisplayValue($codeValue),
                );

                Repository::codeableConcept()->attach($code, $datum['code']);

                $recordedByValue = $datum['recordedBy']['identifier']['value'];
                $recordedBy = Repository::identifier()->store(
                    $recordedByValue,
                    $this->getEmployeeDisplayValue($recordedByValue),
                );
                Repository::codeableConcept()->attach($recordedBy, $datum['recordedBy']);

                $encounter = null;

                if (isset($datum['encounter'])) {
                    $encounter = Repository::identifier()->store($datum['encounter']['identifier']['value']);
                    Repository::codeableConcept()->attach($encounter, $datum['encounter']);
                }

                $managingOrganization = Repository::identifier()
                    ->store($datum['managingOrganization']['identifier']['value']);
                Repository::codeableConcept()->attach($managingOrganization, $datum['managingOrganization']);

                $division = null;
                if (isset($datum['division'])) {
                    $division = Repository::identifier()->store($datum['division']['identifier']['value']);
                    Repository::codeableConcept()->attach($division, $datum['division']);
                }

                $basedOn = null;

                if (isset($datum['basedOn'])) {
                    $basedOn = Repository::identifier()->store(data_get($datum, 'basedOn.identifier.value'));

                    Repository::codeableConcept()->attach($basedOn, $datum['basedOn']);
                }

                $diagnosticReport = $this->model->create([
                    'uuid' => $datum['uuid'] ?? $datum['id'],
                    $ownerColumn => $ownerId,
                    'status' => $datum['status'],
                    'code_id' => $code->id,
                    'effective_date_time' => $datum['effectiveDateTime'] ?? null,
                    'issued' => $datum['issued'],
                    'conclusion' => $datum['conclusion'] ?? null,
                    'explanatory_letter' => $datum['explanatoryLetter'] ?? null,
                    'conclusion_code_id' => isset($datum['conclusionCode'])
                        ? Repository::codeableConcept()->store($datum['conclusionCode'])->id
                        : null,
                    'recorded_by_id' => $recordedBy->id,
                    'encounter_id' => $encounter->id ?? null,
                    'primary_source' => $datum['primarySource'],
                    'managing_organization_id' => $managingOrganization->id,
                    'division_id' => $division?->id,
                    'report_origin_id' => isset($datum['reportOrigin'])
                        ? Repository::codeableConcept()->store($datum['reportOrigin'])->id
                        : null,
                    'based_on_id' => $basedOn?->id,
                    'ehealth_inserted_at' => now('UTC'),
                    'ehealth_updated_at' => now('UTC'),
                ]);

                if (isset($datum['paperReferral'])) {
                    Repository::paperReferral()->store($datum['paperReferral'], $diagnosticReport);
                }

                $categoryIds = [];
                foreach ($datum['category'] as $categoryData) {
                    $category = Repository::codeableConcept()->store($categoryData);

                    $categoryIds[] = $category->id;
                }

                $diagnosticReport->category()->attach($categoryIds);

                if (isset($datum['effectivePeriod'])) {
                    $diagnosticReport->effectivePeriod()->create([
                        'start'
                            => $datum['effectivePeriod']['start'],

                        'end'
                            => $datum['effectivePeriod']['end']
                            ?? null,
                    ]);
                }

                foreach ($datum['performer'] ?? [] as $performerData) {
                    $reference = null;

                    if (isset($performerData['reference'])) {
                        $performerValue = data_get($performerData, 'reference.identifier.value');
                        $reference = Repository::identifier()->store($performerValue, $this->getEmployeeDisplayValue($performerValue));

                        Repository::codeableConcept()->attach($reference, $performerData['reference']);
                    }

                    $diagnosticReport->performer()->create([
                        'reference_id' => $reference?->id,
                        'text' => $performerData['text'] ?? null,
                    ]);
                }

                if (!empty($datum['specimens'])) {
                    $specimenIds = [];

                    foreach ($datum['specimens'] as $specimenData) {
                        $specimenUuid = data_get($specimenData, 'identifier.value');

                        if (!$specimenUuid) {
                            continue;
                        }

                        $identifier = Repository::identifier()->store($specimenUuid);
                        Repository::codeableConcept()->attach($identifier, $specimenData);

                        $specimenIds[] = $identifier->id;
                    }

                    $diagnosticReport->specimens()->attach($specimenIds);
                }

                if (isset($datum['resultsInterpreter'])) {
                    $reference = null;
                    if (isset($datum['resultsInterpreter']['reference'])) {
                        $resultsInterpreterValue = data_get($datum, 'resultsInterpreter.reference.identifier.value');

                        $reference = Repository::identifier()->store(
                            $resultsInterpreterValue,
                            $this->getEmployeeDisplayValue($resultsInterpreterValue),
                        );
                        Repository::codeableConcept()->attach(
                            $reference,
                            $datum['resultsInterpreter']['reference'],
                        );
                    }

                    $diagnosticReport
                        ->resultsInterpreter()
                        ->create([
                            'reference_id' => $reference?->id,
                            'text' => $datum['resultsInterpreter']['text'] ?? null,
                        ]);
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

                    $diagnosticReport->usedReferences()->attach($usedReferenceIds);
                }

                $diagnosticReportId = $diagnosticReport->id;
            }

            // Return the ID when creating separately
            return $diagnosticReportId;
        });
    }

    /**
     * Store the result of a cancellation, marking the report and its observations as entered in error once it is processed.
     * Only the first of polling and a manual check can finish it.
     *
     * @param  EhealthLink  $link
     * @param  array  $jobData
     * @return bool Whether this call finished the cancellation.
     * @throws Throwable
     */
    public function finishCancellation(EhealthLink $link, array $jobData): bool
    {
        return DB::transaction(function () use ($link, $jobData): bool {
            // Sync changes the report before its submissions as well, so both lock them in the same order
            $diagnosticReport = $this->model->whereKey($link->linkableId)->lockForUpdate()->firstOrFail();
            $pending = $diagnosticReport->ehealthLinks()
                ->whereKey($link->id)
                ->whereStatus(JobStatus::PENDING->value)
                ->lockForUpdate()
                ->first();

            if ($pending === null) {
                return false;
            }

            $result = $pending->recordSignedResult($jobData);

            if ($result === JobStatus::PROCESSED) {
                $cancellation = $pending->job->request_data['cancellation'];

                $this->markAsEnteredInError($diagnosticReport, $cancellation['reason'], $cancellation['explanatoryLetter']);
            }

            return $result !== null;
        });
    }

    public function markAsEnteredInError(
        DiagnosticReport $diagnosticReport,
        array $cancellationReason,
        ?string $explanatoryLetter = null,
    ): void {
        DB::transaction(static function () use ($diagnosticReport, $cancellationReason, $explanatoryLetter): void {
            $diagnosticReport->loadMissing(['cancellationReason.coding']);

            $cancellationReasonModel = $diagnosticReport->cancellationReason
                ? Repository::codeableConcept()->update($diagnosticReport->cancellationReason, $cancellationReason)
                : Repository::codeableConcept()->store($cancellationReason);

            $diagnosticReport->update([
                'status' => DiagnosticReportStatus::ENTERED_IN_ERROR->value,
                'cancellation_reason_id' => $cancellationReasonModel->id,
                'explanatory_letter' => $explanatoryLetter,
            ]);

            $ownerColumn = $diagnosticReport->prepersonId !== null ? 'preperson_id' : 'person_id';

            Observation::query()
                ->where($ownerColumn, $diagnosticReport->getAttribute($ownerColumn))
                ->whereHas('diagnosticReport', fn(Builder $query) => $query->where('value', $diagnosticReport->uuid))
                ->where('status', '!=', ObservationStatus::ENTERED_IN_ERROR->value)
                ->update([
                    'status' => ObservationStatus::ENTERED_IN_ERROR->value,
                    'explanatory_letter' => $explanatoryLetter,
                ]);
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
        return $this->model::with([
            'basedOn.type.coding',
            'paperReferral',
            'code.type.coding',
            'category.coding',
            'effectivePeriod',
            'conclusionCode.coding',
            'recordedBy.type.coding',
            'encounter.type.coding',
            'managingOrganization.type.coding',
            'division.type.coding',
            'performer.reference.type.coding',
            'reportOrigin.coding',
            'resultsInterpreter.reference.type.coding',
            'usedReferences.type.coding',
            'specimens.type.coding',
        ])
            ->whereHas('encounter', fn(Builder $query) => $query->where('value', $encounterUuid))
            ->get()
            ->toArray();
    }

    /**
     * Get diagnostic reports data that is related to the patient (person or preperson).
     *
     * @param  Person|Preperson  $patient
     * @return array
     */
    public function getByPersonId(Person|Preperson $patient): array
    {
        [$ownerColumn, $ownerId] = $this->resolveOwner($patient);

        return $this->model
            ->withAllRelations()
            ->where($ownerColumn, $ownerId)
            ->get()
            ->toArray();
    }

    /**
     * Get diagnostic report by id.
     *
     * @param  int  $diagnosticReportId
     * @return DiagnosticReport
     */
    public function findById(int $diagnosticReportId): DiagnosticReport
    {
        return $this->model
            ->withAllRelations()
            ->findOrFail($diagnosticReportId);
    }

    /**
     * Get diagnostic report by eHealth UUID.
     *
     * @param  string  $uuid
     * @return DiagnosticReport
     */
    public function findByUuid(string $uuid): DiagnosticReport
    {
        return $this->model
            ->withAllRelations()
            ->where('uuid', $uuid)
            ->firstOrFail();
    }

    /**
     * Get the diagnostic report for the clinical impression based on the provided UUID to display the selected supporting info.
     *
     * @param  array  $uuids
     * @return array
     */
    public function getDetailsMapByUuids(array $uuids): array
    {
        return $this->model->whereIn('uuid', $uuids)
            ->with('code')
            ->get()
            ->mapWithKeys(fn(DiagnosticReport $diagnosticReport) => [
                $diagnosticReport->uuid => [
                    'ehealthInsertedAt' => convertToAppDateFormat($diagnosticReport->ehealthInsertedAt),
                    'codeCode' => $diagnosticReport->code?->value,
                    'codeDisplayValue' => $diagnosticReport->code?->displayValue,
                    'type' => 'diagnostic_report',
                ],
            ])
            ->toArray();
    }

    /**
     * Sync diagnostic report data and related data by deleting and creating.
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

            $existingDiagnosticReports = $this->model->whereIn('uuid', $apiUuids)
                ->withAllRelations()
                ->get()
                ->keyBy('uuid');

            foreach ($validatedData as $data) {
                $existing = $existingDiagnosticReports->get($data['uuid']);

                $basedOn = $this->syncIdentifier($existing, $data['based_on'] ?? null, 'basedOn');
                $codeValue = data_get($data, 'code.identifier.value');
                $data['code']['display_value'] = data_get($data, 'code.display_value') ?: $this->getServiceDisplayValue($codeValue);
                $code = $this->syncIdentifier($existing, $data['code'], 'code');
                $encounter = $this->syncIdentifier($existing, $data['encounter'] ?? null, 'encounter');
                $division = $this->syncIdentifier($existing, $data['division'] ?? null, 'division');
                $conclusionCode = $this->syncCodeableConcept(
                    $existing,
                    $data['conclusion_code'] ?? null,
                    'conclusionCode',
                );
                $recordedByData = $data['recorded_by'];
                $recordedByValue = data_get($recordedByData, 'identifier.value');
                $recordedByData['display_value'] = data_get($recordedByData, 'display_value') ?: $this->getEmployeeDisplayValue($recordedByValue);
                $recordedByValue = data_get($data, 'recorded_by.identifier.value');
                $data['recorded_by']['display_value'] = data_get($data, 'recorded_by.display_value') ?: $this->getEmployeeDisplayValue($recordedByValue);
                $recordedBy = $this->syncIdentifier($existing, $data['recorded_by'], 'recordedBy');
                $managingOrganization = $this->syncIdentifier(
                    $existing,
                    $data['managing_organization'] ?? null,
                    'managingOrganization',
                );
                $reportOrigin = $this->syncCodeableConcept($existing, $data['report_origin'] ?? null, 'reportOrigin');
                $originEpisode = $this->syncIdentifier($existing, $data['origin_episode'] ?? null, 'originEpisode');
                $cancellationReason = $this->syncCodeableConcept(
                    $existing,
                    $data['cancellation_reason'] ?? null,
                    'cancellationReason',
                );

                $diagnosticReportData = [
                    $ownerColumn => $ownerId,
                    'based_on_id' => $basedOn?->id,
                    'code_id' => $code->id,
                    'encounter_id' => $encounter?->id,
                    'division_id' => $division?->id,
                    'conclusion_code_id' => $conclusionCode?->id,
                    'recorded_by_id' => $recordedBy->id,
                    'managing_organization_id' => $managingOrganization?->id,
                    'report_origin_id' => $reportOrigin?->id,
                    'origin_episode_id' => $originEpisode?->id,
                    'cancellation_reason_id' => $cancellationReason?->id,
                    'status' => $data['status'],
                    'effective_date_time' => $data['effective_date_time'] ?? null,
                    'issued' => $data['issued'],
                    'conclusion' => $data['conclusion'] ?? null,
                    'explanatory_letter' => $data['explanatory_letter'] ?? null,
                    'primary_source' => $data['primary_source'],
                    'ehealth_inserted_at' => $data['ehealth_inserted_at'] ?? $existing?->ehealthInsertedAt ?? now(),
                    'ehealth_updated_at' => $data['ehealth_updated_at'] ?? now(),
                ];

                if ($existing) {
                    $existing->update($diagnosticReportData);
                    $diagnosticReport = $existing;
                } else {
                    $diagnosticReport = $this->model->create(
                        array_merge(['uuid' => $data['uuid']], $diagnosticReportData),
                    );
                }

                if (isset($data['paper_referral'])) {
                    Repository::paperReferral()->sync($data['paper_referral'], $diagnosticReport, $existing);
                }

                $this->syncPivot(
                    $diagnosticReport,
                    'category',
                    $this->syncCodeableConcepts($existing, $data['category'], 'category'),
                );

                Repository::period()->sync($diagnosticReport, $data['effective_period'] ?? [], 'effectivePeriod');

                $this->syncPerformers($diagnosticReport, $data['performer'] ?? []);
                $this->syncHasOneReference($diagnosticReport, 'resultsInterpreter', $data['results_interpreter'] ?? []);

                $this->syncPivot(
                    $diagnosticReport,
                    'specimens',
                    $this->syncIdentifiers($existing, $data['specimens'] ?? [], 'specimens'),
                );
                $this->syncPivot(
                    $diagnosticReport,
                    'usedReferences',
                    $this->syncIdentifiers($existing, $data['used_references'] ?? [], 'usedReferences'),
                );
            }

            $this->finishUntrackedCancellations(
                $apiUuids,
                static fn(EhealthLink $submission): bool => $submission->linkable->status === DiagnosticReportStatus::ENTERED_IN_ERROR,
            );
        });
    }

    /**
     * Sync diagnostic report performers.
     *
     * @param  DiagnosticReport  $diagnosticReport
     * @param  array  $performers
     * @return void
     */
    private function syncPerformers(DiagnosticReport $diagnosticReport, array $performers): void
    {
        $existingPerformers = $diagnosticReport
            ->performer()
            ->with('reference.type.coding')
            ->get()
            ->values();

        foreach ($performers as $index => $performerData) {
            $existing = $existingPerformers->get($index);
            $referenceId = null;

            if (isset($performerData['reference'])) {
                $referenceValue = data_get($performerData, 'reference.identifier.value');

                $performerData['reference']['display_value'] = data_get($performerData, 'reference.display_value') ?: $this->getEmployeeDisplayValue($referenceValue);

                if ($existing?->reference) {
                    $this->updateIdentifier($existing->reference, $performerData['reference']);
                    $referenceId = $existing->reference->id;
                } else {
                    $reference = Repository::identifier()->store($referenceValue, data_get($performerData, 'reference.display_value'));
                    Repository::codeableConcept()->attach($reference, $performerData['reference']);
                    $referenceId = $reference->id;
                }
            }

            $attributes = ['reference_id' => $referenceId, 'text' => $performerData['text'] ?? null,];

            if ($existing) {
                $existing->update($attributes);
            } else {
                $diagnosticReport->performer()->create($attributes);
            }
        }

        $existingPerformers
            ->slice(count($performers))
            ->each(static fn($performer) => $performer->delete());
    }

    /**
     * Sync a HasOne reference entity (performer or resultsInterpreter).
     *
     * @param  DiagnosticReport  $diagnosticReport
     * @param  string  $relationName
     * @param  array  $entityData
     * @return void
     */
    private function syncHasOneReference(
        DiagnosticReport $diagnosticReport,
        string $relationName,
        array $entityData,
    ): void {
        $existing = $diagnosticReport->relationLoaded($relationName) ? $diagnosticReport->{$relationName} : null;

        if (empty($entityData)) {
            $existing?->delete();

            return;
        }

        $referenceId = null;
        $text = $entityData['text'] ?? null;

        if (isset($entityData['reference'])) {
            $referenceValue = data_get($entityData, 'reference.identifier.value');

            $entityData['reference']['display_value'] = data_get($entityData, 'reference.display_value')
                ?: $this->getEmployeeDisplayValue($referenceValue);

            if ($existing && $existing->reference) {
                $this->updateIdentifier($existing->reference, $entityData['reference']);
                $referenceId = $existing->reference->id;
            } else {
                $reference = Repository::identifier()->store(
                    $referenceValue,
                    data_get($entityData, 'reference.display_value'),
                );

                Repository::codeableConcept()->attach($reference, $entityData['reference']);
                $referenceId = $reference->id;
            }
        }

        if ($existing) {
            $hasChanged = ($existing->referenceId !== $referenceId) || ($existing->text !== $text);

            if ($hasChanged) {
                $existing->update([
                    'reference_id' => $referenceId,
                    'text' => $text,
                ]);
            }
        } else {
            $diagnosticReport->{$relationName}()->create([
                'reference_id' => $referenceId,
                'text' => $text,
            ]);
        }
    }
}
