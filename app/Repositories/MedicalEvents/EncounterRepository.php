<?php

declare(strict_types=1);

namespace App\Repositories\MedicalEvents;

use App\Enums\ClinicalImpression\Status as ClinicalImpressionStatus;
use App\Enums\DetectedIssue\Status as DetectedIssueStatus;
use App\Enums\Device\Status as DeviceStatus;
use App\Enums\DeviceAssociation\Status as DeviceAssociationStatus;
use App\Enums\DeviceDispense\Status as DeviceDispenseStatus;
use App\Enums\Episode\Status as EpisodeStatus;
use App\Enums\JobStatus;
use App\Enums\Person\ConditionVerificationStatus;
use App\Enums\Person\DiagnosticReportStatus;
use App\Enums\Person\EncounterStatus;
use App\Enums\Person\ImmunizationStatus;
use App\Enums\Person\ObservationStatus;
use App\Enums\Person\ProcedureStatus;
use App\Enums\Specimen\Status as SpecimenStatus;
use App\Models\EhealthLink;
use App\Models\MedicalEvents\Sql\ClinicalImpression;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\DetectedIssue;
use App\Models\MedicalEvents\Sql\Device;
use App\Models\MedicalEvents\Sql\DeviceAssociation;
use App\Models\MedicalEvents\Sql\DeviceDispense;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Encounter as EncounterSql;
use App\Models\MedicalEvents\Sql\EncounterDiagnose;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Immunization;
use App\Models\MedicalEvents\Sql\Observation;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Models\MedicalEvents\Sql\Specimen;
use App\Models\Person\Person;
use App\Models\Preperson;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * @property Encounter $model
 */
class EncounterRepository extends BaseRepository
{
    public function findUuidForPatient(int $id, Person|Preperson $patient): ?string
    {
        return Encounter::forPatient($patient)->whereKey($id)->value('uuid');
    }

    public function findForComposition(Person|Preperson $patient, string $uuid): ?Encounter
    {
        return Encounter::forPatient($patient)->whereUuid($uuid)->with('class')->first(['class_id', 'ehealth_inserted_at']);
    }

    public function findForStandaloneDocument(int $id, Person|Preperson $patient): Encounter
    {
        return Encounter::forPatient($patient)
            ->with(['episode', 'class', 'performer', 'hospitalization.dischargeDisposition', 'hospitalization.destination'])
            ->findOrFail($id);
    }

    /** @return Collection<int, Condition> */
    public function primaryDiagnosisConditions(Encounter $encounter): Collection
    {
        $encounter->loadMissing(['diagnoses.role.coding']);
        $primaryDiagnoses = $encounter->diagnoses->filter(
            static fn(EncounterDiagnose $diagnosis): bool => $diagnosis->role?->coding->contains('code', 'primary') === true,
        );
        if ($primaryDiagnoses->count() !== 1) {
            return collect();
        }

        $diagnosis = $primaryDiagnoses->first();
        if ($diagnosis->relationLoaded('conditionModel')) {
            $condition = $diagnosis->getRelation('conditionModel');
        } else {
            $diagnosis->loadMissing('condition');
            $conditionUuid = $diagnosis->getRelation('condition')?->value;
            if (!is_string($conditionUuid) || !Str::isUuid($conditionUuid)) {
                return collect();
            }

            // Identifier values are varchar; resolve the UUID without a mixed-type join.
            $condition = Condition::with('code.coding')
                ->whereUuid($conditionUuid)
                ->wherePersonId($encounter->person_id)
                ->first();
        }
        if (!$condition instanceof Condition || (int) $condition->personId !== (int) $encounter->person_id) {
            return collect();
        }
        $condition->loadMissing('code.coding');
        $diagnosis->setRelation('conditionModel', $condition);

        return collect([$condition]);
    }

    /**
     * Create encounter in DB for the patient (person or preperson) with related data.
     *
     * @param  array  $data
     * @param  Person|Preperson  $patient
     * @return false|int
     * @throws Throwable
     */
    public function store(array $data, Person|Preperson $patient): false|int
    {
        [$ownerColumn, $ownerId] = $this->resolveOwner($patient);

        return DB::transaction(function () use ($data, $ownerColumn, $ownerId) {
            $visit = Repository::identifier()->store($data['visit']['identifier']['value']);
            Repository::codeableConcept()->attach($visit, $data['visit']);

            $episode = Repository::identifier()->store($data['episode']['identifier']['value']);
            Repository::codeableConcept()->attach($episode, $data['episode']);

            $class = Repository::coding()->store($data['class']);

            $type = Repository::codeableConcept()->store($data['type']);

            if (isset($data['priority'])) {
                $priority = Repository::codeableConcept()->store($data['priority']);
            }

            $performer = Repository::identifier()->store($data['performer']['identifier']['value']);
            Repository::codeableConcept()->attach($performer, $data['performer']);

            if (isset($data['division'])) {
                $division = Repository::identifier()->store($data['division']['identifier']['value']);
                Repository::codeableConcept()->attach($division, $data['division']);
            }

            if (isset($data['incomingReferral'])) {
                $incomingReferral = Repository::identifier()->store(
                    $data['incomingReferral']['identifier']['value'],
                    $data['incomingReferral']['display_value'] ?? $data['incomingReferral']['displayValue'] ?? null,
                );
                Repository::codeableConcept()->attach($incomingReferral, $data['incomingReferral']);
            }

            $encounter = $this->model->create([
                $ownerColumn => $ownerId,
                'uuid' => $data['uuid'] ?? $data['id'],
                'status' => $data['status'],
                'visit_id' => $visit->id,
                'episode_id' => $episode->id,
                'class_id' => $class->id,
                'type_id' => $type->id,
                'priority_id' => $priority->id ?? null,
                'performer_id' => $performer->id,
                'division_id' => $division->id ?? null,
                'incoming_referral_id' => $incomingReferral->id ?? null,
                'prescriptions' => $data['prescriptions'] ?? null,
            ]);

            $encounter->period()->create([
                'start' => $data['period']['start'],
                'end' => $data['period']['end'],
            ]);

            if (!empty($data['paperReferral'])) {
                Repository::paperReferral()->store($data['paperReferral'], $encounter);
            }

            if (!empty($data['reasons'])) {
                $encounter->reasons()->attach(
                    collect($data['reasons'])
                        ->map(static fn(array $reasonData) => Repository::codeableConcept()->store($reasonData)->id)
                        ->all(),
                );
            }

            foreach ($data['diagnoses'] as $diagnoseData) {
                $condition = Repository::identifier()->store($diagnoseData['condition']['identifier']['value']);
                Repository::codeableConcept()->attach($condition, $diagnoseData['condition']);

                $role = Repository::codeableConcept()->store($diagnoseData['role']);

                $encounter->diagnoses()->create([
                    'condition_id' => $condition->id,
                    'role_id' => $role->id,
                    'rank' => $diagnoseData['rank'] ?? null,
                ]);
            }

            if (!empty($data['actions'])) {
                $encounter->actions()->attach(
                    collect($data['actions'])
                        ->map(static fn(array $actionData) => Repository::codeableConcept()->store($actionData)->id)
                        ->all(),
                );
            }

            if (isset($data['actionReferences'])) {
                foreach ($data['actionReferences'] as $actionReference) {
                    $identifier = Repository::identifier()->store(
                        $actionReference['identifier']['value'],
                        $actionReference['display_value'] ?? null,
                    );
                    Repository::codeableConcept()->attach($identifier, $actionReference);
                    $encounter->actionReferences()->attach($identifier->id);
                }
            }

            if (isset($data['participant'])) {
                foreach ($data['participant'] as $participant) {
                    $identifier = Repository::identifier()->store(
                        $participant['identifier']['value'],
                        $participant['display_value'] ?? null,
                    );
                    Repository::codeableConcept()->attach($identifier, $participant);
                    $encounter->participants()->attach($identifier->id);
                }
            }

            if (isset($data['supportingInfo'])) {
                foreach ($data['supportingInfo'] as $supporting) {
                    $identifier = Repository::identifier()->store(
                        $supporting['identifier']['value'],
                        $supporting['display_value'] ?? null,
                    );
                    Repository::codeableConcept()->attach($identifier, $supporting);
                    $encounter->supportingInfo()->attach($identifier->id);
                }
            }

            if (isset($data['hospitalization'])) {
                $hospitalization = $data['hospitalization'];

                if (isset($hospitalization['destination'])) {
                    $destination = Repository::identifier()->store($hospitalization['destination']['identifier']['value']);
                    Repository::codeableConcept()->attach($destination, $hospitalization['destination']);
                }

                $encounter->hospitalization()->create([
                    'pre_admission_identifier' => $hospitalization['preAdmissionIdentifier'] ?? null,
                    'admit_source_id' => isset($hospitalization['admitSource'])
                        ? Repository::coding()->store($hospitalization['admitSource']['coding'][0])->id
                        : null,
                    're_admission_id' => isset($hospitalization['reAdmission'])
                        ? Repository::coding()->store($hospitalization['reAdmission']['coding'][0])->id
                        : null,
                    'destination_id' => $destination->id ?? null,
                    'discharge_disposition_id' => isset($hospitalization['dischargeDisposition'])
                        ? Repository::coding()->store($hospitalization['dischargeDisposition']['coding'][0])->id
                        : null,
                    'discharge_department_id' => isset($hospitalization['dischargeDepartment'])
                        ? Repository::coding()->store($hospitalization['dischargeDepartment']['coding'][0])->id
                        : null,
                ]);
            }

            return $encounter->id;
        });
    }

    /**
     * The field each kind of record of the encounter package carries its status in, and the cancelled status.
     *
     * @var array
     */
    private const array CANCELLED_STATUSES = [
        Condition::class => ['verification_status', ConditionVerificationStatus::ENTERED_IN_ERROR],
        Observation::class => ['status', ObservationStatus::ENTERED_IN_ERROR],
        Immunization::class => ['status', ImmunizationStatus::ENTERED_IN_ERROR],
        DiagnosticReport::class => ['status', DiagnosticReportStatus::ENTERED_IN_ERROR],
        Procedure::class => ['status', ProcedureStatus::ENTERED_IN_ERROR],
        ClinicalImpression::class => ['status', ClinicalImpressionStatus::ENTERED_IN_ERROR],
        Device::class => ['status', DeviceStatus::ENTERED_IN_ERROR],
        DeviceAssociation::class => ['status', DeviceAssociationStatus::ENTERED_IN_ERROR],
        DetectedIssue::class => ['status', DetectedIssueStatus::ENTERED_IN_ERROR],
        Specimen::class => ['status', SpecimenStatus::ENTERED_IN_ERROR],
    ];

    /**
     * The same for the records that may be marked as entered in error on their own, keyed by the package section
     * they arrive in. Conditions are left out on purpose: a diagnosis only goes with the whole encounter.
     *
     * @var array
     */
    private const array SEPARATELY_CANCELLED_STATUSES = [
        'observations' => [Observation::class, 'status', ObservationStatus::ENTERED_IN_ERROR],
        'immunizations' => [Immunization::class, 'status', ImmunizationStatus::ENTERED_IN_ERROR],
        'diagnosticReports' => [DiagnosticReport::class, 'status', DiagnosticReportStatus::ENTERED_IN_ERROR],
        'procedures' => [Procedure::class, 'status', ProcedureStatus::ENTERED_IN_ERROR],
        'clinicalImpressions' => [ClinicalImpression::class, 'status', ClinicalImpressionStatus::ENTERED_IN_ERROR],
        'devices' => [Device::class, 'status', DeviceStatus::ENTERED_IN_ERROR],
        'deviceAssociations' => [DeviceAssociation::class, 'status', DeviceAssociationStatus::ENTERED_IN_ERROR],
        'detectedIssues' => [DetectedIssue::class, 'status', DetectedIssueStatus::ENTERED_IN_ERROR],
        'specimens' => [Specimen::class, 'status', SpecimenStatus::ENTERED_IN_ERROR],
        'deviceDispenses' => [DeviceDispense::class, 'status', DeviceDispenseStatus::ENTERED_IN_ERROR],
    ];

    /**
     * Package sections eHealth only accepts as entered in error together: a device cannot be marked while an
     * association or a detected issue of the same encounter stays active, and neither of those two can be
     * marked while a device of that encounter stays active.
     */
    private const array DEVICE_GROUP_SECTIONS = ['devices', 'deviceAssociations', 'detectedIssues'];

    /**
     * The relation each kind of record of the package holds the identifier of its encounter in.
     */
    private const array ENCOUNTER_RELATIONS = [
        'observations' => 'context',
        'immunizations' => 'context',
        'diagnosticReports' => 'encounter',
        'procedures' => 'encounter',
        'clinicalImpressions' => 'encounter',
        'devices' => 'context',
        'deviceAssociations' => 'context',
        'detectedIssues' => 'encounter',
        'specimens' => 'context',
        'deviceDispenses' => 'encounter',
    ];

    /**
     * Get the eHealth ID of the encounter a record of the package was created in, or `null` when the record is not
     * stored locally, which is the case for one found through a search in eHealth and never synchronised.
     *
     * @param  string  $section  Package section the record belongs to, e.g. `observations`
     * @param  string  $recordId  eHealth ID of the record
     * @param  Person|Preperson  $patient
     * @return string|null
     */
    public function encounterIdOfRecord(string $section, string $recordId, Person|Preperson $patient): ?string
    {
        $relation = self::ENCOUNTER_RELATIONS[$section] ?? null;

        if ($relation === null) {
            return null;
        }

        [$model] = self::SEPARATELY_CANCELLED_STATUSES[$section];

        return $model::forPatient($patient)
            ->with($relation)
            ->whereUuid($recordId)
            ->first()
            ?->{$relation}
            ?->value;
    }

    /**
     * Widen a pick of records to the whole device group as soon as it touches any of it, so that a partial
     * group cannot reach eHealth no matter which page the pick was made on. The records the encounter still
     * holds are read here rather than taken from the caller, which may have only part of the package at hand.
     *
     * @param  string  $encounterId  eHealth ID of the encounter the records belong to
     * @param  array  $recordIds  eHealth IDs of the picked records, keyed by package section
     * @return array
     */
    public function withWholeDeviceGroup(string $encounterId, array $recordIds): array
    {
        if (array_intersect_key($recordIds, array_flip(self::DEVICE_GROUP_SECTIONS)) === []) {
            return $recordIds;
        }

        foreach (self::DEVICE_GROUP_SECTIONS as $section) {
            [$model, $statusField, $status] = self::SEPARATELY_CANCELLED_STATUSES[$section];

            $recordIds[$section] = $model::forEncounter($encounterId)
                ->where($statusField, '!=', $status->value)
                ->pluck('uuid')
                ->all();
        }

        return array_filter($recordIds);
    }

    /**
     * Store the result of a cancellation, marking the records it was sent for as entered in error once it is processed.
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
            // Sync changes the encounter before its submissions as well, so both lock them in the same order
            $encounter = $this->model->whereKey($link->linkableId)->lockForUpdate()->firstOrFail();
            $pending = $encounter->ehealthLinks()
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

                if ($cancellation['records'] === []) {
                    $this->markAsEnteredInError($encounter, $cancellation['reason'], $cancellation['explanatoryLetter']);
                } else {
                    $this->markRecordsAsEnteredInError(
                        $encounter->uuid,
                        $cancellation['records'],
                        $cancellation['explanatoryLetter'],
                        $cancellation['statusReasons'],
                    );
                }
            }

            return $result !== null;
        });
    }

    /**
     * Mark the given records of the encounter package as entered in error, leaving the encounter and every
     * record left out as they are.
     *
     * @param  string  $encounterId  eHealth ID of the encounter the records belong to
     * @param  array  $recordIds  eHealth IDs of the records, keyed by package section
     * @param  string  $explanatoryLetter
     * @param  array  $statusReasons  Optional status reasons keyed by package section
     * @return void
     * @throws Throwable
     */
    public function markRecordsAsEnteredInError(
        string $encounterId,
        array $recordIds,
        string $explanatoryLetter,
        array $statusReasons = [],
    ): void {
        DB::transaction(static function () use ($encounterId, $recordIds, $explanatoryLetter, $statusReasons): void {
            foreach (self::SEPARATELY_CANCELLED_STATUSES as $packageKey => [$model, $statusField, $status]) {
                $uuids = $recordIds[$packageKey] ?? [];

                if ($uuids === []) {
                    continue;
                }

                $attributes = [
                    $statusField => $status->value,
                    'explanatory_letter' => $explanatoryLetter,
                ];

                if (isset($statusReasons[$packageKey]) && $packageKey === 'deviceDispenses') {
                    $attributes['status_reason_id'] = Repository::codeableConcept()
                        ->store($statusReasons[$packageKey])->id;
                }

                $model::forEncounter($encounterId)
                    ->whereIn('uuid', $uuids)
                    ->where($statusField, '!=', $status->value)
                    ->update($attributes);
            }
        });
    }

    /**
     * eHealth IDs of the package records already marked as entered in error, keyed by package section.
     *
     * @param  string  $encounterId  eHealth ID of the encounter
     * @return array
     */
    public function cancelledRecordIds(string $encounterId): array
    {
        $cancelled = [];

        foreach (self::SEPARATELY_CANCELLED_STATUSES as $packageKey => [$model, $statusField, $status]) {
            $cancelled[$packageKey] = $model::forEncounter($encounterId)
                ->where($statusField, $status->value)
                ->pluck('uuid')
                ->toArray();
        }

        return $cancelled;
    }

    /**
     * Mark the encounter and every record created alongside it as entered in error.
     *
     * @param  Encounter  $encounter
     * @param  array  $cancellationReason
     * @param  string  $explanatoryLetter
     * @return void
     * @throws Throwable
     */
    public function markAsEnteredInError(
        Encounter $encounter,
        array $cancellationReason,
        string $explanatoryLetter,
    ): void {
        DB::transaction(static function () use ($encounter, $cancellationReason, $explanatoryLetter): void {
            $encounter->loadMissing(['cancellationReason.coding']);

            $cancellationReasonModel = $encounter->cancellationReason
                ? Repository::codeableConcept()->update($encounter->cancellationReason, $cancellationReason)
                : Repository::codeableConcept()->store($cancellationReason);

            $encounter->update([
                'status' => EncounterStatus::ENTERED_IN_ERROR->value,
                'cancellation_reason_id' => $cancellationReasonModel->id,
                'explanatory_letter' => $explanatoryLetter,
            ]);

            foreach (self::CANCELLED_STATUSES as $model => [$statusField, $cancelledStatus]) {
                $model::forEncounter($encounter->uuid)
                    ->where($statusField, '!=', $cancelledStatus->value)
                    ->update([
                        $statusField => $cancelledStatus->value,
                        'explanatory_letter' => $explanatoryLetter,
                    ]);
            }
        });
    }

    /**
     * Delete a draft encounter with the records of its package and the draft episode opened along with it, together
     * with every row they refer to: identifiers, codeable concepts, codings, quantities, periods and eHealth jobs.
     * The draft never reached eHealth, so none of these records exists there.
     *
     * @param  Encounter  $encounter
     * @return void
     * @throws Throwable
     */
    public function deleteDraft(Encounter $encounter): void
    {
        DB::transaction(function () use ($encounter): void {
            $rows = collect([
                Condition::forEncounter($encounter->uuid)->withAllRelations()->get(),
                Immunization::forEncounter($encounter->uuid)->withAllRelations()->get(),
                DiagnosticReport::forEncounter($encounter->uuid)->withAllRelations()->get(),
                Observation::forEncounter($encounter->uuid)->withAllRelations()->get(),
                Procedure::forEncounter($encounter->uuid)->withAllRelations()->get(),
                Device::forEncounter($encounter->uuid)->withAllRelations()->get(),
                DeviceAssociation::forEncounter($encounter->uuid)->withAllRelations()->get(),
                DetectedIssue::forEncounter($encounter->uuid)->withAllRelations()->get(),
                DeviceDispense::forEncounter($encounter->uuid)->withAllRelations()->get(),
                Specimen::forEncounter($encounter->uuid)->withAllRelations()->get(),
                ClinicalImpression::forEncounter($encounter->uuid)->withAllRelations()->get(),
                Episode::whereEncounterId($encounter->id)->whereStatus(EpisodeStatus::DRAFT)->withRelationships()->get(),
            ])
                ->collapse()
                ->push(
                    Encounter::withRelationships()
                        ->with(['ehealthLinks.job', 'ehealthLinks.processingData'])
                        ->findOrFail($encounter->id),
                );

            // An episode eHealth accepted while rejecting the package stays, only its link to the draft goes
            Episode::whereEncounterId($encounter->id)->update(['encounter_id' => null]);

            $this->deleteWithLoadedRows($rows);
        });
    }

    /**
     * Delete the given records together with every row loaded under them, each of which belongs to its record alone.
     * The rows go level by level, from the records down to the rows they refer to: a row refers to the level below
     * by a foreign key, while the level below refers back to it only by a cascading foreign key or by a morph link
     * without one.
     *
     * @param  Collection  $rows  Records loaded with the relations that are deleted along with them
     * @return void
     */
    public function deleteWithLoadedRows(Collection $rows): void
    {
        while ($rows->isNotEmpty()) {
            foreach ($rows->groupBy(static fn(Model $row): string => $row::class) as $levelRows) {
                new EloquentCollection($levelRows)->toQuery()->delete();
            }

            $rows = $rows->flatMap(static fn(Model $row): array => array_values(Arr::except($row->getRelations(), 'pivot')))
                ->flatMap(static fn(mixed $related): Collection => Collection::wrap($related))
                ->filter();
        }
    }

    /**
     * Get the condition UUIDs of the encounters' primary diagnoses.
     *
     * @param  array  $uuids  Encounter UUIDs
     * @return array
     */
    public function primaryConditionUuids(array $uuids): array
    {
        return EncounterSql::whereIn('uuid', $uuids)
            ->with('diagnoses')
            ->get()
            ->map($this->primaryConditionUuid(...))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Get the encounter for the clinical impression based on the provided UUID to display the selected supporting info.
     *
     * @param  array  $uuids
     * @return array
     */
    public function getDetailsMapByUuids(array $uuids): array
    {
        $encounters = EncounterSql::whereIn('uuid', $uuids)
            ->with(['period', 'diagnoses'])
            ->get();

        // An encounter is named by its primary diagnosis, whose code is kept in the condition
        $conditions = Condition::whereIn('uuid', $encounters->map($this->primaryConditionUuid(...))->filter()->values())
            ->with('code.coding')
            ->get()
            ->keyBy('uuid');

        return $encounters
            ->mapWithKeys(function (EncounterSql $encounter) use ($conditions): array {
                $condition = $conditions->get($this->primaryConditionUuid($encounter));
                $coding = $condition?->code?->coding->first();

                // The date shown is the start of the encounter, while the code is worded as it was when the diagnosis was created
                return [
                    $encounter->uuid => [
                        'ehealthInsertedAt' => convertToAppDateFormat($encounter->period?->start),
                        'codeCode' => $coding?->code,
                        'codeSystem' => $coding?->system,
                        'codeInsertedAt' => $condition?->ehealthInsertedAt,
                        'type' => 'encounter',
                    ],
                ];
            })
            ->toArray();
    }

    /**
     * Get encounter data that is related to the patient (person or preperson).
     * Every record carries a readable `name` built from the start of its period, its class and its first action,
     * so it can label a filter option. When the patient access flag is given, only the encounters the user may read
     * are returned.
     *
     * @param  Person|Preperson  $patient
     * @param  bool|null  $hasPatientAccess
     * @return array
     */
    public function getByPersonId(Person|Preperson $patient, ?bool $hasPatientAccess = null): array
    {
        [$ownerColumn, $ownerId] = $this->resolveOwner($patient);

        $dictionaries = dictionary()->basics()
            ->getMultipleFormatted(['eHealth/encounter_classes', 'eHealth/ICPC2/actions'])
            ->toArray();

        $query = $hasPatientAccess === null
            ? $this->model->where($ownerColumn, $ownerId)
            : $this->model->readableFor($patient, $hasPatientAccess);

        return $query->withRelationships()
            ->get()
            ->map(static function (Encounter $encounter) use ($dictionaries): array {
                $data = $encounter->toArray();
                $actionCode = data_get($data, 'actions.0.coding.0.code');
                $actionName = $dictionaries['eHealth/ICPC2/actions'][(string) $actionCode] ?? null;

                $label = collect([
                    data_get($data, 'period.start'),
                    $dictionaries['eHealth/encounter_classes'][(string) data_get($data, 'class.code')] ?? null,
                    $actionName ? "$actionCode $actionName" : null,
                ])->filter()->implode(' · ');

                $data['name'] = $label ?: $encounter->uuid;

                return $data;
            })
            ->toArray();
    }

    /**
     * Sync encounter data and related data by comparing existing data with API data.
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

            $existingEncounters = $this->model->whereIn('uuid', $apiUuids)
                ->withRelationships()
                ->get()
                ->keyBy('uuid');

            foreach ($validatedData as $data) {
                $existing = $existingEncounters->get($data['uuid']);

                $class = $this->syncCoding($existing, $data['class'], 'class');
                $type = $this->syncCodeableConcept($existing, $data['type'], 'type');
                $priority = $this->syncCodeableConcept($existing, $data['priority'] ?? null, 'priority');
                $cancellationReason = $this->syncCodeableConcept(
                    $existing,
                    $data['cancellation_reason'] ?? null,
                    'cancellationReason',
                );
                $performerSpeciality = $this->syncCodeableConcept(
                    $existing,
                    $data['performer_speciality'] ?? null,
                    'performerSpeciality',
                );

                $visit = $this->syncIdentifier($existing, $data['visit'] ?? null, 'visit');
                $episode = $this->syncIdentifier($existing, $data['episode'], 'episode');
                $incomingReferralData = $data['incoming_referral'] ?? null;

                if ($incomingReferralData && $existing?->incomingReferral?->displayValue) {
                    $incomingReferralData['display_value'] = $existing->incomingReferral->displayValue;
                }

                $incomingReferral = $this->syncIdentifier(
                    $existing,
                    $incomingReferralData,
                    'incomingReferral',
                );
                $originEpisode = $this->syncIdentifier(
                    $existing,
                    $data['origin_episode'] ?? null,
                    'originEpisode',
                );
                $performer = $this->syncIdentifier($existing, $data['performer'] ?? null, 'performer');
                $division = $this->syncIdentifier($existing, $data['division'] ?? null, 'division');

                $encounterData = [
                    $ownerColumn => $ownerId,
                    'status' => $data['status'],
                    'cancellation_reason_id' => $cancellationReason?->id,
                    'explanatory_letter' => $data['explanatory_letter'] ?? null,
                    'prescriptions' => $data['prescriptions'] ?? null,
                    'class_id' => $class->id,
                    'type_id' => $type->id,
                    'priority_id' => $priority?->id,
                    'performer_speciality_id' => $performerSpeciality?->id,
                    'visit_id' => $visit?->id,
                    'episode_id' => $episode->id,
                    'incoming_referral_id' => $incomingReferral?->id,
                    'origin_episode_id' => $originEpisode?->id,
                    'performer_id' => $performer?->id,
                    'division_id' => $division?->id,
                    'ehealth_inserted_at' => $data['ehealth_inserted_at'] ?? null,
                    'ehealth_updated_at' => $data['ehealth_updated_at'] ?? null,
                ];

                if ($existing) {
                    $existing->update($encounterData);
                    $encounter = $existing;
                } else {
                    $encounter = $this->model->create(
                        array_merge(['uuid' => $data['uuid']], $encounterData),
                    );
                }

                Repository::period()->sync($encounter, $data['period']);

                $this->syncPivot(
                    $encounter,
                    'reasons',
                    $this->syncCodeableConcepts($existing, $data['reasons'] ?? null, 'reasons'),
                );
                $this->syncPivot(
                    $encounter,
                    'actions',
                    $this->syncCodeableConcepts($existing, $data['actions'] ?? null, 'actions'),
                );
                $this->syncPivot(
                    $encounter,
                    'actionReferences',
                    $this->syncIdentifiers($existing, $data['action_references'] ?? null, 'actionReferences'),
                );
                $this->syncPivot(
                    $encounter,
                    'participants',
                    $this->syncIdentifiers($existing, $data['participant'] ?? null, 'participants'),
                );
                $this->syncPivot(
                    $encounter,
                    'supportingInfo',
                    $this->syncIdentifiers($existing, $data['supporting_info'] ?? null, 'supportingInfo'),
                );

                $this->syncDiagnoses($encounter, $data['diagnoses'] ?? []);
                $this->syncHospitalization($encounter, $data['hospitalization'] ?? null);

                if (!empty($data['paper_referral'])) {
                    Repository::paperReferral()->sync($data['paper_referral'], $encounter, $existing);
                } else {
                    $encounter->paperReferral?->delete();
                }
            }

            $this->finishUntrackedCancellations($apiUuids, $this->isCancellationSynced(...));
        });
    }

    /**
     * Whether the synced statuses show the cancellation as processed: the status of the encounter when it was cancelled
     * as a whole, or the statuses of the selected records, since the encounter itself then stays finished.
     *
     * @param  EhealthLink  $submission
     * @return bool
     */
    protected function isCancellationSynced(EhealthLink $submission): bool
    {
        $encounter = $submission->linkable;
        $records = $submission->job->request_data['cancellation']['records'];

        if ($records === []) {
            return $encounter->status === EncounterStatus::ENTERED_IN_ERROR;
        }

        $cancelledRecords = $this->cancelledRecordIds($encounter->uuid);

        return array_all(
            $records,
            static fn(array $recordIds, string $section): bool => array_diff($recordIds, $cancelledRecords[$section]) === [],
        );
    }

    /**
     * Sync encounters of the patient summary, which carries only part of the encounter fields. An encounter stored
     * before keeps every field the summary leaves out.
     *
     * @param  Person|Preperson  $patient
     * @param  array  $validatedData
     * @return void
     * @throws Throwable
     */
    public function syncShort(Person|Preperson $patient, array $validatedData): void
    {
        [$ownerColumn, $ownerId] = $this->resolveOwner($patient);

        DB::transaction(function () use ($ownerColumn, $ownerId, $validatedData): void {
            $apiUuids = collect($validatedData)->pluck('uuid')->toArray();

            $existingEncounters = $this->model->whereIn('uuid', $apiUuids)
                ->withRelationships()
                ->get()
                ->keyBy('uuid');

            foreach ($validatedData as $data) {
                $existing = $existingEncounters->get($data['uuid']);

                $class = $this->syncCoding($existing, $data['class'], 'class');
                $type = $this->syncCodeableConcept($existing, $data['type'], 'type');
                $performerSpeciality = $this->syncCodeableConcept(
                    $existing,
                    $data['performer_speciality'],
                    'performerSpeciality',
                );
                $episode = $this->syncIdentifier($existing, $data['episode'], 'episode');

                $encounterData = [
                    $ownerColumn => $ownerId,
                    'status' => $data['status'],
                    'class_id' => $class->id,
                    'type_id' => $type->id,
                    'performer_speciality_id' => $performerSpeciality->id,
                    'episode_id' => $episode->id,
                ];

                if ($existing) {
                    $existing->update($encounterData);
                    $encounter = $existing;
                } else {
                    $encounter = $this->model->create(
                        array_merge(['uuid' => $data['uuid']], $encounterData),
                    );
                }

                Repository::period()->sync($encounter, $data['period']);
            }
        });
    }

    /**
     * Sync encounter diagnoses (HasMany) with nested condition identifiers and role codeable concepts.
     *
     * @param  Encounter  $encounter
     * @param  array  $diagnosesData
     * @return void
     */
    protected function syncDiagnoses(Encounter $encounter, array $diagnosesData): void
    {
        $existingDiagnoses = $encounter->relationLoaded('diagnoses') ? $encounter->diagnoses : collect();

        if (empty($diagnosesData)) {
            $existingDiagnoses->each(fn(EncounterDiagnose $diagnose) => $diagnose->delete());

            return;
        }

        $existingByConditionValue = $existingDiagnoses->keyBy(
            fn(EncounterDiagnose $diagnose) => $diagnose->condition?->value,
        );

        $newConditionValues = collect($diagnosesData)
            ->pluck('condition.identifier.value')
            ->filter()
            ->toArray();

        $existingDiagnoses->filter(
            fn(EncounterDiagnose $diagnose) => !in_array($diagnose->condition->value, $newConditionValues, true),
        )
            ->each(fn(EncounterDiagnose $diagnose) => $diagnose->delete());

        foreach ($diagnosesData as $diagnoseData) {
            $conditionValue = $diagnoseData['condition']['identifier']['value'];
            /** @var EncounterDiagnose|null $existingDiagnose */
            $existingDiagnose = $existingByConditionValue->get($conditionValue);

            if ($existingDiagnose) {
                $this->updateIdentifier($existingDiagnose->condition, $diagnoseData['condition']);
                $this->updateCodeableConcept($existingDiagnose->role, $diagnoseData['role']);
                $existingDiagnose->update(['rank' => $diagnoseData['rank'] ?? null]);
            } else {
                $condition = Repository::identifier()->store($conditionValue);
                Repository::codeableConcept()->attach($condition, $diagnoseData['condition']);

                $role = Repository::codeableConcept()->store($diagnoseData['role']);

                $encounter->diagnoses()->create([
                    'condition_id' => $condition->id,
                    'role_id' => $role->id,
                    'rank' => $diagnoseData['rank'] ?? null,
                ]);
            }
        }
    }

    /**
     * Sync encounter hospitalization (HasOne) with nested codings and destination identifier.
     *
     * @param  Encounter  $encounter
     * @param  array|null  $hospitalization
     * @return void
     */
    protected function syncHospitalization(Encounter $encounter, ?array $hospitalization): void
    {
        if (empty($hospitalization)) {
            $encounter->hospitalization?->delete();

            return;
        }

        $existingHospitalization = $encounter->wasRecentlyCreated ? null : $encounter->hospitalization;

        $admitSource = $this->syncCoding(
            $existingHospitalization,
            $hospitalization['admit_source']['coding'][0] ?? null,
            'admitSource',
        );
        $reAdmission = $this->syncCoding(
            $existingHospitalization,
            $hospitalization['re_admission']['coding'][0] ?? null,
            'reAdmission',
        );
        $dischargeDisposition = $this->syncCoding(
            $existingHospitalization,
            $hospitalization['discharge_disposition']['coding'][0] ?? null,
            'dischargeDisposition',
        );
        $dischargeDepartment = $this->syncCoding(
            $existingHospitalization,
            $hospitalization['discharge_department']['coding'][0] ?? null,
            'dischargeDepartment',
        );
        $destination = $this->syncIdentifier($existingHospitalization, $hospitalization['destination'] ?? null, 'destination');

        $hospitalizationData = [
            'pre_admission_identifier' => $hospitalization['pre_admission_identifier'] ?? null,
            'admit_source_id' => $admitSource?->id,
            're_admission_id' => $reAdmission?->id,
            'destination_id' => $destination?->id,
            'discharge_disposition_id' => $dischargeDisposition?->id,
            'discharge_department_id' => $dischargeDepartment?->id,
        ];

        if ($existingHospitalization) {
            $existingHospitalization->update($hospitalizationData);
        } else {
            $encounter->hospitalization()->create($hospitalizationData);
        }
    }

    /**
     * Get the condition UUID of the encounter's primary diagnosis, with the diagnoses loaded.
     *
     * @param  Encounter  $encounter
     * @return string|null
     */
    private function primaryConditionUuid(Encounter $encounter): ?string
    {
        return $encounter->diagnoses
            ->first(static fn(EncounterDiagnose $diagnosis): bool => $diagnosis->role->coding->first()?->code === 'primary')
            ?->condition
            ->value;
    }
}
