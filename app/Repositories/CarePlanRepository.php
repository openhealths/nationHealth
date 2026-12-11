<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Repositories\Repository;
use App\Dto\CarePlan\Model as CarePlanData;
use App\Dto\Identifier\Model as IdentifierData;
use App\Enums\CarePlanStatusFilter;
use App\Enums\CarePlanCompletenessFilter;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\Builder;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Enums\JobStatus;
use App\Models\EhealthLink;
use App\Models\CarePlanActivity;
use App\Enums\CarePlanStatus;
use App\Models\CarePlan;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use App\Models\Employee\Employee;
use App\Enums\Person\EncounterStatus;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\Person\Person;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Illuminate\Support\Str;
use App\Services\MedicalEvents\Fhir;
use App\Core\Arr;
use Throwable;
use Carbon\CarbonImmutable;
use App\Repositories\MedicalEvents\BaseRepository as MedicalEventsBaseRepository;
use App\Services\MedicalEvents\FhirResource;
use App\Models\Icd10;
use App\Services\Dictionary\Collections\BasicDictionaryCollection;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Observation;
use App\Enums\CarePlanActivityKind;
use App\Enums\Person\ObservationStatus;
use App\Enums\User\Role;
use App\Enums\Status;
use App\Models\EmployeeRole;
use App\Enums\EmployeeRole\Status as EmployeeRoleStatus;
use App\Models\User;
use App\Models\Declaration;
use App\Enums\Person\ApprovalStatus;
use Illuminate\Support\Facades\Bus;
use App\Models\LegalEntity;
use App\Jobs\CarePlanInpatientApprovalProcessing;
use Illuminate\Support\Facades\Crypt;

class CarePlanRepository extends MedicalEventsBaseRepository
{
    public function __construct(CarePlan $model)
    {
        parent::__construct($model);
    }

    private const array FHIR_RELATIONS = ['subjectReference.type.coding', 'statusReasonConcept.coding', 'categoryConcept.coding', 'termsOfServiceConcept.coding', 'authorReference.type.coding', 'basedOn.type.coding', 'partOf.type.coding', 'encounterIdentifier.type.coding', 'careManager.type.coding', 'managingOrganization.type.coding', 'effectivePeriod', 'supportingInfoReferences.type.coding', 'contributors.type.coding'];

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    private function uiRelations(): array
    {
        return [...self::FHIR_RELATIONS, 'person.names', 'author.party', 'encounter.episode', 'encounter.diagnoses.condition.type.coding', 'approvals.grantedTo.type.coding', ...array_map(static fn (string $relation): string => 'activities.'.$relation, CarePlanActivityRepository::FHIR_RELATIONS), 'activities.author.party'];
    }

    /**
     * Store a new care plan with its concepts, identifiers, period and references in one transaction.
     * Everything is built by the CarePlanData mapping, so the values are only stored here.
     *
     * @param  CarePlanData  $data  Care plan mapped from the validated form
     * @param  CarePlan  $carePlan  New model with the local IDs of the patient, legal entity, author and encounter
     * @return CarePlan
     * @throws Throwable  When the care plan is not stored; a query failure is rethrown as ClinicalStorageException
     */
    public function save(CarePlanData $data, CarePlan $carePlan): CarePlan
    {
        return $this->storageTransaction(function () use ($data, $carePlan): CarePlan {
            objectMapper()->map($data, $carePlan);
            foreach (['categoryConcept', 'termsOfServiceConcept'] as $relation) {
                $carePlan->{$relation}()->associate(MedicalEventsRepository::codeableConcept()->store($data->{$relation}));
            }
            foreach (['authorReference', 'subjectReference', 'encounterIdentifier', 'managingOrganization'] as $relation) {
                $carePlan->{$relation}()->associate(MedicalEventsRepository::identifier()->store($data->{$relation}));
            }

            // Stored with all its details, unlike a summary imported from an eHealth list (see CarePlan::requiresFhirImport())
            $carePlan->detailsSyncedAt = now();
            $carePlan->saveOrFail();
            MedicalEventsRepository::period()->sync(
                $carePlan,
                ['start' => $data->periodStart, 'end' => $data->periodEnd ?: null],
                'effectivePeriod'
            );

            $this->syncPivot($carePlan, 'supportingInfoReferences', $data->supportingInfoReferences->map(
                static fn (IdentifierData $reference): int => MedicalEventsRepository::identifier()->store($reference)->id
            )->all());
            $this->syncPivot($carePlan, 'contributors', $data->contributors->map(
                static fn (IdentifierData $reference): int => MedicalEventsRepository::identifier()->store($reference)->id
            )->all());

            return $carePlan;
        });
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function formContext(array $form, ?int $localId = null): array
    {
        unset($form['keyContainer'], $form['key_container'], $form['password'], $form['knedp']);
        $data = Arr::toCamelCase($form);
        foreach (['basedOn', 'partOf'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] === null) {
                unset($data[$field]);
            }
        }
        $resource = $localId === null ? [] : $this->getResource($localId);
        $authorUuid = $data['author'] ?? null;
        if (isset($data['authorId'])) {
            $authorUuid = Employee::whereKey($data['authorId'])->value('uuid');
        }
        $encounterUuid = $data['encounter'] ?? null;
        if (isset($data['encounterId'])) {
            $encounterUuid = Encounter::whereKey($data['encounterId'])->value('uuid');
        }
        $data['uuid'] = $data['uuid'] ?? $resource['id'] ?? Str::uuid()->toString();
        if ($authorUuid !== null) {
            $data['author'] = $authorUuid;
        }
        if ($encounterUuid !== null) {
            $data['encounter'] = $encounterUuid;
        }
        if (isset($data['supportingInfo']['episodes'])) {
            $data['episodes'] = $data['supportingInfo']['episodes'];
            $data['medicalRecords'] = $data['supportingInfo']['medicalRecords'] ?? [];
            unset($data['supportingInfo']);
        }
        foreach ($data['medicalRecords'] ?? [] as $index => $reference) {
            if (isset($reference['identifier'])) {
                continue;
            }
            $type = $reference['type'] ?? null;
            if (!in_array($type, ['procedure', 'diagnostic_report'], true) || !isset($reference['uuid'])) {
                throw new InvalidArgumentException('A medical record requires its resource type and UUID.');
            }
            $data['medicalRecords'][$index] = FhirResource::make()->coding('eHealth/resources', $type)->toIdentifier($reference['uuid']);
        }

        return ['data' => $data, 'context' => ['resource' => $resource, 'timezone' => config('app.timezone'), 'dateFormat' => config('app.date_format')]];
    }

    /**
     * @deprecated Used only by the legacy care plan components. Storage of the legacy components; a care plan is stored with save().
     *  TODO: remove together with the legacy care plan components.
     */
    public function saveForm(array $form, int $personId, int $legalEntityId, ?int $localId = null): CarePlan
    {
        return $this->storageTransaction(function () use ($form, $personId, $legalEntityId, $localId): CarePlan {
            if ($localId !== null) {
                $record = CarePlan::whereKey($localId)->lockForUpdate()->firstOrFail();
                if ($this->hasPendingSubmission($record)) {
                    throw ValidationException::withMessages(['submission' => __('care-plan.submission_pending')]);
                }
            }

            $input = $this->formContext($form, $localId);
            $resource = Fhir::carePlan()->toFhir($input['data'], $input['context']);

            return $this->present($this->storeResource($resource, $personId, $legalEntityId, $localId));
        });
    }

    /**
     * Compatibility projection for the existing UI; the historical columns are not written.
     *
     * @deprecated Used only by the legacy care plan components. Transformations belong to the DTOs mapped with objectMapper().
     *  TODO: remove together with the legacy care plan components.
     */
    private function present(CarePlan $plan, bool $forListing = false): CarePlan
    {
        if ($plan->detailsSyncedAt === null) {
            return $plan;
        }
        $resource = $this->getResource($plan);
        $form = Fhir::carePlan()->fromFhir($resource, ['timezone' => config('app.timezone')]);
        $plan->forceFill([
            'category' => $form['category'], 'termsOfService' => $form['termsOfService'],
            'context' => $resource['context'] ?? null,
            'periodStart' => data_get($resource, 'period.start'), 'periodEnd' => data_get($resource, 'period.end'),
            'informWith' => $form['informWith'] ?? null,
            'supportingInfo' => ['episodes' => $this->resolveEpisodeLabels($form['episodes'], $plan->personId), 'medical_records' => $form['medicalRecords']],
        ]);
        $plan->syncOriginal();
        if (!$forListing && $plan->relationLoaded('activities')) {
            $repository = Repository::carePlanActivity();
            $plan->setRelation('activities', $plan->activities->map(fn ($activity) => $repository->presentForUi($activity)));
        }

        return $plan;
    }

    /**
     * Display data only: keep the canonical supporting references unchanged.
     *
     * @deprecated Used only by the legacy care plan components. Transformations belong to the DTOs mapped with objectMapper().
     *  TODO: remove together with the legacy care plan components.
     */
    public function resolveEpisodeLabels(array $references, int $personId): array
    {
        $episodes = Episode::wherePersonId($personId)
            ->whereIn('uuid', array_column($references, 'uuid'))->with('period')->get()->keyBy('uuid');

        return array_map(static function (array $reference) use ($episodes): array {
            $episode = $episodes->get($reference['uuid']);

            return array_replace($reference, [
                'name' => $episode?->name ?: $reference['uuid'],
                'date' => $episode?->period?->start ? CarbonImmutable::parse($episode->period->start)->format(config('app.date_format')) : '—',
            ]);
        }, $references);
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function addressConditions(CarePlan $plan): Collection
    {
        $uuids = collect($plan->addresses ?? [])->map(static function (array $address): ?string {
            $reference = $address['reference'] ?? null;

            return is_array($reference) ? data_get($reference, 'identifier.value') : (is_string($reference) ? basename($reference) : null);
        })->filter()->all();

        return Condition::wherePersonId($plan->personId)
            ->whereIn('uuid', $uuids)->with('code.coding')->get()->keyBy('uuid');
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function resolvePatientContext(?int $personId, ?string $patientUuid): array
    {
        $query = Person::query();
        $person = $personId === null ? $query->whereUuid($patientUuid)->firstOrFail() : $query->findOrFail($personId);
        if ($patientUuid !== null && $person->uuid !== $patientUuid) {
            throw new InvalidArgumentException('Patient identity does not match the synchronization context.');
        }

        return ['id' => $person->id, 'uuid' => $person->uuid];
    }

    /**
     * Save list entries without treating a summary as a complete clinical resource.
     *
     * @deprecated Used only by the legacy care plan components. Synchronization of the care plans with eHealth does not belong to the storage of a care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    public function storeSummaries(array $summaries, int $personId, int $legalEntityId): void
    {
        foreach ($summaries as $summary) {
            $summary = Arr::toCamelCase($summary);
            $plan = CarePlan::firstOrCreate([
                'person_id' => $personId,
                'legal_entity_id' => $legalEntityId,
                'uuid' => $summary['id'],
            ], [
                'title' => $summary['title'] ?? $summary['id'],
                'status' => $summary['status'],
                'requisition' => $summary['requisition'] ?? null,
            ]);
            if (!$plan->wasRecentlyCreated) {
                CarePlan::whereKey($plan->id)->update(['status' => $summary['status']]);
                CarePlan::whereKey($plan->id)->whereNull('details_synced_at')->update([
                    'title' => $summary['title'] ?? $plan->title,
                    'requisition' => $summary['requisition'] ?? $plan->requisition,
                ]);
            }
        }
    }

    /**
     * @deprecated Used only by the legacy care plan components. Synchronization of the care plans with eHealth does not belong to the storage of a care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    public function storeAggregate(array $resource, array $activities, int $personId, int $legalEntityId): CarePlan
    {
        return $this->storageTransaction(function () use ($resource, $activities, $personId, $legalEntityId): CarePlan {
            $plan = $this->storeResource($resource, $personId, $legalEntityId);
            $activityRepository = Repository::carePlanActivity();
            foreach ($activities as $activityResource) {
                $activity = $activityRepository->storeResource($activityResource, $plan);
                $this->reconcileSubmissionFromResource($activity, $activityResource, 'detail.status');
            }
            $this->reconcileSubmissionFromResource($plan, $resource);

            return $plan->unsetRelations();
        });
    }

    /**
     * Registered legacy resources require a full remote sync, not a guess from lossy columns.
     *
     * @deprecated Used only by the legacy care plan components. Synchronization of the care plans with eHealth does not belong to the storage of a care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    public function backfillResources(int $legalEntityId, bool $write = false): array
    {
        $report = ['plans' => 0, 'activities' => 0, 'converted' => 0, 'needsRemoteSync' => [], 'errors' => []];
        CarePlan::whereLegalEntityId($legalEntityId)->with('activities')->chunkById(100, function ($plans) use (&$report): void {
            foreach ($plans as $plan) {
                $report['plans']++;
                $report['activities'] += $plan->activities->count();
                if (CarePlanActivity::whereCarePlanId($plan->id)->whereNotNull('uuid')->select('uuid')->groupBy('uuid')->havingRaw('COUNT(*) > 1')->exists()) {
                    $report['errors'][] = ['type' => 'duplicateActivity', 'localId' => $plan->id, 'reason' => 'Duplicate activity UUIDs must be reconciled before schema migration.'];
                }
                if ($plan->detailsSyncedAt === null && $plan->uuid !== null && $plan->status !== CarePlanStatus::DRAFT->value) {
                    $report['needsRemoteSync'][] = ['type' => 'carePlan', 'localId' => $plan->id];
                    continue;
                }
                try {
                    if ($plan->detailsSyncedAt === null) {
                        $this->legacyDraftResource($plan);
                    }
                    foreach ($plan->activities as $activity) {
                        if ($activity->detailsSyncedAt !== null) {
                            continue;
                        }
                        if ($activity->uuid !== null && $activity->status !== 'draft') {
                            $report['needsRemoteSync'][] = ['type' => 'activity', 'localId' => $activity->id];
                        } else {
                            Repository::carePlanActivity()->legacyDraftResource($activity, $plan);
                        }
                    }
                } catch (Throwable $exception) {
                    $report['errors'][] = ['type' => 'carePlan', 'localId' => $plan->id, 'reason' => $exception->getMessage()];
                }
            }
        });
        if (CarePlan::whereLegalEntityId($legalEntityId)->whereNotNull('uuid')->select('person_id', 'uuid')->groupBy('person_id', 'uuid')->havingRaw('COUNT(*) > 1')->exists()) {
            $report['errors'][] = ['type' => 'duplicateCarePlan', 'reason' => 'Duplicate resource UUIDs must be reconciled before schema migration.'];
        }
        if (!$write || $report['errors'] !== [] || $report['needsRemoteSync'] !== []) {
            return $report;
        }
        CarePlan::whereLegalEntityId($legalEntityId)->chunkById(100, function ($plans) use (&$report, $legalEntityId): void {
            foreach ($plans as $plan) {
                $this->storageTransaction(function () use ($plan, $legalEntityId, &$report): void {
                    $plan = CarePlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
                    if ($plan->detailsSyncedAt === null) {
                        $plan = $this->storeResource($this->legacyDraftResource($plan), $plan->personId, $legalEntityId, $plan->id);
                        $report['converted']++;
                    }
                    $repository = Repository::carePlanActivity();
                    foreach ($plan->activities()->get() as $activity) {
                        if ($activity->detailsSyncedAt === null) {
                            $repository->storeResource($repository->legacyDraftResource($activity, $plan), $plan, $activity->id);
                            $report['converted']++;
                        }
                    }
                });
            }
        });

        return $report;
    }

    /**
     * @deprecated Used only by the legacy care plan components. Transformations belong to the DTOs mapped with objectMapper().
     *  TODO: remove together with the legacy care plan components.
     */
    private function legacyDraftResource(CarePlan $plan): array
    {
        $plan->loadMissing(['author', 'encounter', 'effectivePeriod', 'categoryConcept.coding', 'basedOn.type.coding', 'partOf.type.coding', 'encounterIdentifier.type.coding', 'supportingInfoReferences.type.coding']);
        $data = Arr::toCamelCase($plan->getAttributes());
        $data['uuid'] = $plan->uuid ?? Str::uuid()->toString();
        $data['category'] = $plan->categoryConcept ? MedicalEventsRepository::codeableConcept()->toResource($plan->categoryConcept) : $plan->category;
        $data['author'] = $plan->author?->uuid;
        if (!$data['author']) {
            throw new InvalidArgumentException('Draft author cannot be resolved.');
        }
        $data['addresses'] = $plan->addresses ?? [];
        $data['basedOn'] = MedicalEventsRepository::identifier()->toReference($plan->basedOn);
        $data['partOf'] = MedicalEventsRepository::identifier()->toReference($plan->partOf);
        $data['supportingInfo'] = $plan->supportingInfoReferences->map(fn ($reference): array => MedicalEventsRepository::identifier()->toReference($reference))->all();
        if ($data['supportingInfo'] === [] && !empty($plan->supportingInfo)) {
            throw new InvalidArgumentException('Legacy supporting info requires explicit reconciliation.');
        }
        if ($plan->encounterIdentifier) {
            $data['encounter'] = MedicalEventsRepository::identifier()->toReference($plan->encounterIdentifier);
        } elseif ($plan->encounter?->uuid) {
            $data['encounter'] = $plan->encounter->uuid;
        } elseif ($plan->encounterId !== null) {
            throw new InvalidArgumentException('Draft encounter cannot be resolved.');
        }
        if ($plan->effectivePeriod) {
            $data['period'] = MedicalEventsRepository::period()->toResource($plan->effectivePeriod);
        }

        return Fhir::carePlan()->toFhir($data, ['timezone' => config('app.timezone')]);
    }

    /**
     * @deprecated Used only by the legacy care plan components. Validation belongs to CarePlanForm and access checks to the policies.
     *  TODO: remove together with the legacy care plan components.
     */
    public function assertFhirStorageReady(bool $beforeSubmission = false): void
    {
        $this->assertStorageSchema([
            'care_plans' => ['author_reference_id', 'terms_of_service_concept_id', 'subject_reference_id', 'status_reason_id', 'details_synced_at', 'based_on_id', 'part_of_id'],
            'care_plan_activities' => ['care_plan_reference_id', 'details_synced_at'],
            'care_plan_contributors' => ['care_plan_id', 'identifier_id', 'position'],
            'care_plan_activity_authors' => ['activity_id', 'identifier_id', 'position'],
            'care_plan_activity_reason_codes' => ['activity_id', 'concept_id', 'position'],
            'care_plan_activity_goal_concepts' => ['activity_id', 'concept_id', 'position'],
            'care_plan_activity_outcome_concepts' => ['activity_id', 'concept_id', 'position'],
        ], $beforeSubmission ? 'clinical-storage.submission_update_required' : 'clinical-storage.update_required');
    }

    /**
     * Store a complete, normalized resource. This method performs no remote requests.
     *
     * @deprecated Used only by the legacy care plan components. Transformations belong to the DTOs mapped with objectMapper().
     *  TODO: remove together with the legacy care plan components.
     */
    public function storeResource(array $resource, int $personId, int $legalEntityId, ?int $localId = null): CarePlan
    {
        if (!isset($resource['id'], $resource['title'], $resource['status'], $resource['period']['start'])) {
            throw new InvalidArgumentException('A complete Care Plan requires id, title, status and period.start.');
        }

        return $this->storageTransaction(function () use ($resource, $personId, $legalEntityId, $localId): CarePlan {
            $query = CarePlan::wherePersonId($personId)->whereLegalEntityId($legalEntityId)->lockForUpdate();
            $plan = $localId === null ? $query->whereUuid($resource['id'])->first() : $query->findOrFail($localId);
            if ($plan?->uuid !== null && $plan->uuid !== $resource['id']) {
                throw new InvalidArgumentException('Cannot replace an existing Care Plan identity.');
            }
            $plan ??= new CarePlan();
            $plan->personId = $personId;
            $plan->legalEntityId = $legalEntityId;
            $authorUuid = data_get($resource, 'author.identifier.value');
            $encounterUuid = data_get($resource, 'encounter.identifier.value');
            $attributes = [
                'uuid' => $resource['id'],
                'status' => $resource['status'],
                'title' => $resource['title'],
                'intent' => $resource['intent'] ?? null,
                'context' => $resource['context'] ?? null,
                'informWith' => data_get($resource, 'informWith.authMethodId'),
                'statusReasonId' => isset($resource['statusReason']) ? $this->syncCodeableConcept($plan->exists ? $plan : null, $resource['statusReason'], 'statusReasonConcept')->id : null,
                'description' => $resource['description'] ?? null,
                'note' => $resource['note'] ?? null,
                'addresses' => $resource['addresses'] ?? [],
                'requisition' => $resource['requisition'] ?? null,
                'authorId' => $authorUuid ? Employee::whereUuid($authorUuid)->whereLegalEntityId($legalEntityId)->value('id') : null,
                'encounterId' => $encounterUuid ? Encounter::whereUuid($encounterUuid)->value('id') : null,
                'detailsSyncedAt' => now(),
            ];
            foreach (['category' => ['categoryConcept', 'categoryId'], 'termsOfService' => ['termsOfServiceConcept', 'termsOfServiceConceptId']] as $field => [$relation, $attribute]) {
                $attributes[$attribute] = isset($resource[$field]) ? $this->syncCodeableConcept($plan->exists ? $plan : null, $resource[$field], $relation)?->id : null;
            }
            foreach (['author' => ['authorReference', 'authorReferenceId'], 'basedOn' => ['basedOn', 'basedOnId'], 'partOf' => ['partOf', 'partOfId'], 'encounter' => ['encounterIdentifier', 'encounterIdentifierId'], 'careManager' => ['careManager', 'careManagerId'], 'managingOrganization' => ['managingOrganization', 'managingOrganizationId'], 'subject' => ['subjectReference', 'subjectReferenceId']] as $field => [$relation, $attribute]) {
                $attributes[$attribute] = isset($resource[$field]) ? $this->syncIdentifier($plan->exists ? $plan : null, $resource[$field], $relation)?->id : null;
            }
            $plan->forceFill($attributes)->save();
            MedicalEventsRepository::period()->sync($plan, !empty($resource['period']) ? $resource['period'] + ['start' => null] : null, 'effectivePeriod');
            $this->syncPivot($plan, 'supportingInfoReferences', $this->syncIdentifiers($plan, $resource['supportingInfo'] ?? [], 'supportingInfoReferences'));
            $this->syncPivot($plan, 'contributors', $this->syncIdentifiers($plan, $resource['contributor'] ?? [], 'contributors'));

            return $plan->unsetRelations();
        });
    }

    /**
     * @deprecated Used only by the legacy care plan components. Transformations belong to the DTOs mapped with objectMapper().
     *  TODO: remove together with the legacy care plan components.
     */
    public function getResource(int|CarePlan $id): array
    {
        $plan = $id instanceof CarePlan ? $id->loadMissing(self::FHIR_RELATIONS) : CarePlan::with(self::FHIR_RELATIONS)->findOrFail($id);
        if ($plan->detailsSyncedAt === null) {
            throw new InvalidArgumentException('Care Plan must pass the FHIR backfill before use.');
        }
        $resource = [
            'id' => $plan->uuid,
            'status' => $plan->status,
            'title' => $plan->title,
            'intent' => $plan->intent,
            'context' => $plan->context,
            'informWith' => $plan->informWith ? ['authMethodId' => $plan->informWith] : null,
            'statusReason' => MedicalEventsRepository::codeableConcept()->toResource($plan->statusReasonConcept),
            'description' => $plan->description,
            'note' => $plan->note,
            'addresses' => $plan->addresses ?? [],
            'requisition' => $plan->requisition,
            'period' => $plan->effectivePeriod ? MedicalEventsRepository::period()->toResource($plan->effectivePeriod) : null,
            'supportingInfo' => $plan->supportingInfoReferences->map(fn ($reference): array => MedicalEventsRepository::identifier()->toReference($reference))->all(),
            'contributor' => $plan->contributors->map(fn ($reference): array => MedicalEventsRepository::identifier()->toReference($reference))->all(),
        ];
        foreach (['category' => 'categoryConcept', 'termsOfService' => 'termsOfServiceConcept'] as $field => $relation) {
            $resource[$field] = MedicalEventsRepository::codeableConcept()->toResource($plan->{$relation});
        }
        foreach (['author' => 'authorReference', 'basedOn' => 'basedOn', 'partOf' => 'partOf', 'encounter' => 'encounterIdentifier', 'careManager' => 'careManager', 'managingOrganization' => 'managingOrganization', 'subject' => 'subjectReference'] as $field => $relation) {
            $resource[$field] = MedicalEventsRepository::identifier()->toReference($plan->{$relation});
        }

        return array_filter($resource, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function getByLegalEntity(int $legalEntityId): Collection
    {
        return CarePlan::whereLegalEntityId($legalEntityId)
            ->with($this->uiRelations())
            ->tap(fn ($query) => $this->orderForDisplay($query))
            ->get()->map(fn (CarePlan $plan): CarePlan => $this->present($plan, forListing: true));
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function getByPersonId(int $personId, array $filters = [], ?int $legalEntityId = null): Collection
    {
        $query = CarePlan::wherePersonId($personId)
            ->with($this->uiRelations());
        if ($legalEntityId !== null) {
            $query->whereLegalEntityId($legalEntityId);
        }

        $this->filterCompleteness($query, $filters['completeness'] ?? CarePlanCompletenessFilter::ALL->value);

        if (!empty($filters['name'])) {
            $query->where('title', 'like', "%{$filters['name']}%");
        }

        $this->filterStatus($query, $filters['status'] ?? CarePlanStatusFilter::ALL->value);

        if (!empty($filters['start_date'])) {
            $query->whereHas('effectivePeriod', fn ($period) => $period->where('start', '>=', CarbonImmutable::parse($filters['start_date'], config('app.timezone'))->startOfDay()->utc()));
        }

        if (!empty($filters['end_date'])) {
            $query->whereHas('effectivePeriod', fn ($period) => $period->where('end', '<=', CarbonImmutable::parse($filters['end_date'], config('app.timezone'))->setTime(23, 59, 59)->utc()));
        }

        if (!empty($filters['encounter_id'])) {
            $castType = $query->getConnection()->getDriverName() === 'mysql' ? 'CHAR' : 'TEXT';
            $query->whereRaw('CAST(encounter_id AS '.$castType.') LIKE ?', ['%'.$filters['encounter_id'].'%']);
        }

        return $this->orderForDisplay($query)->get()->map(fn (CarePlan $plan): CarePlan => $this->present($plan, forListing: true));
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function findById(int $id): ?CarePlan
    {
        $plan = CarePlan::with($this->uiRelations())->find($id);

        return $plan ? $this->present($plan) : null;
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function submissionForDisplay(int $id): array
    {
        $record = new CarePlan();
        $record->id = $id;
        $submission = $this->submissionState($record);
        $link = $submission['id'] !== null ? EhealthLink::find($submission['id']) : null;

        return [
            'plan' => $this->findById($id),
            'submission' => $submission,
            'jobId' => filled($link?->href) ? basename($link->href) : null,
        ];
    }

    /**
     * Persist display values in Livewire without rehydrating Eloquent records on each poll.
     *
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function patientListing(int $personId, array $filters, int $legalEntityId): array
    {
        return $this->getByPersonId($personId, $filters, $legalEntityId)->map(fn (CarePlan $plan): array => [
            'id' => $plan->id,
            'title' => $plan->displayTitle(),
            'status' => $plan->status,
            'requiresFhirImport' => $plan->requiresFhirImport(),
            'createdAt' => $plan->createdAt?->format(config('app.date_format')) ?? '-',
            'periodStart' => $plan->periodStart?->format(config('app.date_format')) ?? '-',
            'periodEnd' => $plan->periodEnd?->format(config('app.date_format')) ?? '-',
            'authorName' => $plan->authorName,
            'careProvisionConditions' => $plan->careProvisionConditions,
            'medicalCondition' => $plan->medicalCondition,
            'extendedDescription' => $plan->extendedDescription,
            'additionalInfo' => $plan->additionalInfo,
            'notes' => $plan->notes,
            'ehealthId' => $plan->ehealthId,
            'episodeUuid' => $this->episodeUuid($plan) ?? '-',
        ])->all();
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function findByUuid(string $uuid, ?int $legalEntityId = null, ?int $personId = null): ?CarePlan
    {
        $query = CarePlan::with($this->uiRelations())->whereUuid($uuid);
        if ($legalEntityId !== null) {
            $query->whereLegalEntityId($legalEntityId);
        }
        if ($personId !== null) {
            $query->wherePersonId($personId);
        }
        $plan = $query->first();

        return $plan ? $this->present($plan) : null;
    }

    /**
     * @deprecated Used only by the legacy care plan components. Storage of the legacy components; a care plan is stored with save().
     *  TODO: remove together with the legacy care plan components.
     */
    public function create(array $data): CarePlan
    {
        $input = Arr::toCamelCase($data);

        return $this->saveForm($input, (int) $input['personId'], (int) $input['legalEntityId']);
    }

    /**
     * @deprecated Used only by the legacy care plan components. Storage of the legacy components; a care plan is stored with save().
     *  TODO: remove together with the legacy care plan components.
     */
    public function update(CarePlan $carePlan, array $data): bool
    {
        $this->saveForm($data, $carePlan->personId, $carePlan->legalEntityId, $carePlan->id);

        return true;
    }

    /**
     * @deprecated Used only by the legacy care plan components. Storage of the legacy components; a care plan is stored with save().
     *  TODO: remove together with the legacy care plan components.
     */
    public function updateById(int $id, array $data): bool
    {
        $carePlan = CarePlan::find($id);
        if (!$carePlan) {
            return false;
        }

        return $this->update($carePlan, $data);
    }

    /**
     * @deprecated Used only by the legacy care plan components. Transformations belong to the DTOs mapped with objectMapper().
     *  TODO: remove together with the legacy care plan components.
     */
    public function resolveEHealthPeriodBounds(CarePlan $carePlan): array
    {
        $period = $this->getResource($carePlan->id)['period'] ?? [];

        return ['start' => isset($period['start']) ? CarbonImmutable::parse($period['start'], 'UTC') : null, 'end' => isset($period['end']) ? CarbonImmutable::parse($period['end'], 'UTC') : null];
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function availableGrounds(int $personId): array
    {
        // Fetch patient conditions for outcomeReference selection
        $conditions = Condition::wherePersonId($personId)->with('code.coding')->get();
        $icdDescriptions = Icd10::whereIn('code', $conditions->pluck('code.coding')->flatten()->where('system', 'eHealth/ICD10_AM/condition_codes')->pluck('code'))->pluck('description', 'code');
        $icpcDescriptions = collect();
        if ($conditions->pluck('code.coding')->flatten()->contains('system', 'eHealth/ICPC2/condition_codes')) {
            try {
                $icpcDictionary = dictionary()->basics()->firstWhere('name', 'eHealth/ICPC2/condition_codes');
                $icpcDescriptions = (new BasicDictionaryCollection($icpcDictionary['values'] ?? []))->asCodeDescription();
            } catch (InvalidArgumentException $exception) {
                Log::warning('Care plan diagnosis labels unavailable', ['exceptionType' => $exception::class]);
            }
        }
        $conditions = $conditions->map(function ($condition) use ($icdDescriptions, $icpcDescriptions): array {
            $coding = $condition->code?->coding?->first();
            $description = match ($coding?->system) {
                'eHealth/ICD10_AM/condition_codes' => $icdDescriptions[$coding->code] ?? null,
                'eHealth/ICPC2/condition_codes' => $icpcDescriptions[$coding->code] ?? null,
                default => null,
            };

            return [
                'uuid' => $condition->uuid,
                'name' => $description ?: $condition->code?->text ?: $coding?->code ?: __('care-plan.ground_name_unavailable'),
                'date' => $condition->onsetDate ? Carbon::parse($condition->onsetDate)->format('d.m.Y') : '-',
            ];
        })->toArray();

        // Fetch patient diagnostic reports for justifications (grounds)
        $reports = DiagnosticReport::wherePersonId($personId)
            ->with('code')
            ->get()->map(fn ($dr) => [
                'uuid' => $dr->uuid,
                'name' => $dr->code?->displayValue ?: $dr->code?->value ?: 'Diagnostic Report',
                'date' => $dr->issued ? Carbon::parse($dr->issued)->format('d.m.Y') : '-',
            ])->toArray();

        // Fetch patient observations for justifications (grounds)
        $observations = Observation::wherePersonId($personId)
            ->with('code.coding')->get()->map(fn ($obs) => [
                'uuid' => $obs->uuid,
                'name' => $obs->code?->text ?: 'Observation',
                'date' => $obs->issued ? Carbon::parse($obs->issued)->format('d.m.Y') : '-',
            ])->toArray();

        return compact('conditions', 'reports', 'observations');
    }

    /**
     * @deprecated Used only by the legacy care plan components. Storage of the legacy components; a care plan is stored with save().
     *  TODO: remove together with the legacy care plan components.
     */
    public function deleteDraft(int $id): bool
    {
        return $this->storageTransaction(function () use ($id): bool {
            $plan = CarePlan::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($plan->status !== CarePlanStatus::DRAFT->value || $this->hasPendingSubmission($plan)) {
                return false;
            }
            $activities = $plan->activities()->lockForUpdate()->get();
            if ($activities->contains(fn (CarePlanActivity $activity): bool => $this->hasPendingSubmission($activity))) {
                return false;
            }
            $repository = Repository::carePlanActivity();
            foreach (CarePlanActivityKind::cases() as $kind) {
                if ($repository->linkedDocuments($activities->pluck('uuid')->all(), $kind->value)->isNotEmpty()) {
                    return false;
                }
            }

            return (bool) $plan->delete();
        });
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function findEncounter(int|string $key, ?int $personId = null): ?Encounter
    {
        $query = Encounter::with(['period', 'episode', 'diagnoses.condition']);
        $person = $personId !== null ? Person::find($personId) : null;
        if ($personId !== null) {
            if ($person === null) {
                return null;
            }
            $person->filterRecordsWithMerged($query);
        }

        $encounter = Str::isUuid((string) $key) ? $query->whereUuid($key)->first() : $query->find((int) $key);
        if ($encounter !== null && $person !== null && (int) $encounter->getAttribute('person_id') !== $person->id) {
            // Merging preserves the original owner. Resolve the same eligible, readable record as the selector.
            if (Auth::user() === null || Auth::user()->cannot('view', [$encounter, $person])
                || !$this->mergedEncounterIsEligible($encounter, $person)) {
                return null;
            }
        }

        return $encounter;
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function encounterTermsOfService(string $uuid, int $personId): string
    {
        $encounter = $this->findEncounter($uuid, $personId);
        if ($encounter === null) {
            return '';
        }
        $encounter->loadMissing('class');

        return $encounter->class?->code === 'INPATIENT' ? 'INPATIENT' : 'OUTPATIENT';
    }

    /**
     * @deprecated Used only by the legacy care plan components. Validation belongs to CarePlanForm and access checks to the policies.
     *  TODO: remove together with the legacy care plan components.
     */
    public function hasRehabilitationObservation(CarePlan $plan, array $references): bool
    {
        $episodeUuid = $this->episodeUuid($plan);
        if ($episodeUuid === null) {
            return false;
        }
        $uuids = collect($references)->map(static function (mixed $reference): ?string {
            if (is_string($reference)) {
                return str_starts_with($reference, 'Observation/') ? substr($reference, 12) : null;
            }
            if (!is_array($reference)) {
                return null;
            }
            $type = $reference['type'] ?? data_get($reference, 'identifier.type.coding.0.code');

            return strtolower((string) $type) === 'observation'
                ? ($reference['uuid'] ?? data_get($reference, 'identifier.value')) : null;
        })->filter(static fn (?string $uuid): bool => $uuid !== null && Str::isUuid($uuid))->unique()->all();
        if ($uuids === []) {
            return false;
        }
        $encounterUuids = Encounter::wherePersonId($plan->personId)
            ->whereHas('episode', static fn ($query) => $query->whereValue($episodeUuid))->pluck('uuid')->all();

        return Observation::wherePersonId($plan->personId)
            ->whereIn('uuid', $uuids)->whereStatus(ObservationStatus::VALID->value)
            ->whereHas('context', static fn ($query) => $query->whereIn('value', $encounterUuids))
            ->whereHas('categories.coding', static fn ($query) => $query->whereSystem('eHealth/ICF/observation_categories'))
            ->exists();
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function findPatient(int $id): ?Person
    {
        return Person::with(['names', 'declarations' => fn ($query) => $query->active()->latest()->take(1)])->find($id);
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function nextDisplayNumber(): string
    {
        return (string) ((CarePlan::max('id') ?? 0) + 1);
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function findEpisode(string $uuid): ?Episode
    {
        return Episode::with('period')->whereUuid($uuid)->first();
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function activeEpisodes(Person $person): array
    {
        return Episode::forPatient($person)->whereStatus('active')->with('period')->get()
            ->map(fn ($episode): array => ['uuid' => $episode->uuid, 'name' => $episode->name, 'date' => $episode->period?->start ? Carbon::parse($episode->period->start)->format('d.m.Y') : ''])->all();
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function findCondition(string $uuid, ?int $personId = null): ?Condition
    {
        $query = Condition::with('code.coding')->whereUuid($uuid);
        $person = $personId !== null ? Person::find($personId) : null;
        if ($personId !== null) {
            if ($person === null) {
                return null;
            }
            $person->filterRecordsWithMerged($query);
        }

        $condition = $query->first();
        if ($condition !== null && $person !== null && (int) $condition->personId !== $person->id
            && (Auth::user() === null || Auth::user()->cannot('view', [$condition, $person]))) {
            return null;
        }

        return $condition;
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function encounterChoices(int $personId): array
    {
        $person = Person::find($personId);
        if ($person === null) {
            return [];
        }

        $legalEntityUuid = legalEntity()?->uuid;
        // Include only confirmed MPI merges; medical records keep their original person/preperson owner.
        $eligibleEpisodes = $person->filterRecordsWithMerged(Episode::query())
            ->whereHas('managingOrganization', fn ($query) => $query->whereValue($legalEntityUuid))
            ->selectRaw(DB::getDriverName() === 'mysql' || DB::getDriverName() === 'mariadb' ? 'CAST(uuid AS CHAR)' : 'CAST(uuid AS TEXT)');
        $encounters = $person->filterRecordsWithMerged(Encounter::query())->whereStatus('finished')
            ->when($legalEntityUuid !== null, fn ($query) => $query->whereHas(
                'episode',
                fn ($episode) => $episode->whereIn('value', $eligibleEpisodes)
            ))
            ->with(['period', 'episode'])->orderByDesc('ehealth_inserted_at')
            ->get(['id', 'uuid', 'person_id', 'preperson_id', 'status', 'performer_id', 'episode_id', 'ehealth_inserted_at'])
            ->reject(fn (Encounter $encounter): bool => (int) $encounter->getAttribute('person_id') !== $person->id
                && (Auth::user() === null || Auth::user()->cannot('view', [$encounter, $person])
                    || !$this->mergedEncounterIsEligible($encounter, $person)))
            ->values();
        $episodeUuids = $encounters->pluck('episode.value')
            ->filter(static fn ($uuid): bool => is_string($uuid) && Str::isUuid($uuid))
            ->unique()->values()->all();
        $episodeNames = $episodeUuids === [] ? collect() : $person->filterRecordsWithMerged(Episode::query())
            ->whereIn('uuid', $episodeUuids)->pluck('name', 'uuid');

        return $encounters->map(function (Encounter $encounter) use ($episodeNames): array {
            $occurredAt = $encounter->period === null
                ? $encounter->getRawOriginal('ehealth_inserted_at')
                : $encounter->period->getRawOriginal('start');
            $date = $occurredAt
                ? Carbon::parse($occurredAt, 'UTC')->setTimezone(config('app.timezone'))->format('d.m.Y')
                : '-';
            $episodeName = $episodeNames->get($encounter->episode?->value);
            $label = __('Взаємодія #').$encounter->id.' ('.$date.')';
            if (filled($episodeName)) {
                $label .= ' — '.$episodeName;
            }

            return ['uuid' => $encounter->uuid, 'label' => $label];
        })->all();
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    private function mergedEncounterIsEligible(Encounter $encounter, Person $person): bool
    {
        return legalEntity()?->uuid !== null
            && $encounter->status === EncounterStatus::FINISHED
            && $person->filterRecordsWithMerged(Episode::query())
                ->whereUuid($encounter->episode?->value)
                ->whereStatus('active')
                ->whereHas('managingOrganization', static fn ($query) => $query->whereValue(legalEntity()->uuid))
                ->exists();
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function doctors(int $legalEntityId): array
    {
        return Employee::whereLegalEntityId($legalEntityId)->whereIn('employee_type', [Role::DOCTOR, Role::SPECIALIST])->whereStatus(Status::APPROVED)->whereIsActive(true)->with('party')->get()
            ->filter(fn ($employee): bool => $employee->party !== null)->map(fn ($employee): array => ['uuid' => $employee->uuid, 'name' => ($employee->party->fullName ?? 'Unknown').' ('.($employee->position ?? '').')'])->values()->all();
    }

    /**
     * Exact diagnosis allowlists from the official Care Plan configuration, version 3 (2026-05-27).
     * https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/19626885125
     *
     * @return list<string>
     *
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function categoryCodesForEncounter(string $uuid, int $personId): array
    {
        $addresses = $this->encounterData($uuid, $personId)['addresses'];
        $rules = json_decode(file_get_contents(resource_path('care-plan-category-conditions.json')), true, 512, JSON_THROW_ON_ERROR);
        $categories = [];
        foreach ($addresses as $address) {
            foreach ($address['coding'] ?? [] as $coding) {
                foreach ($rules[$coding['system'] ?? ''] ?? [] as $category => $codes) {
                    if (in_array($coding['code'] ?? null, $codes, true)) {
                        $categories[] = $category;
                    }
                }
            }
        }

        return array_values(array_unique($categories));
    }

    /**
     * @deprecated Used only by the legacy care plan components. Validation belongs to CarePlanForm and access checks to the policies.
     *  TODO: remove together with the legacy care plan components.
     */
    public function assertCategoryForEncounter(string $category, string $encounterUuid, int $personId): void
    {
        $allowedCategories = $this->categoryCodesForEncounter($encounterUuid, $personId);
        if ($allowedCategories === []) {
            throw ValidationException::withMessages(['form.category' => __('care-plan.category_diagnosis_unavailable')]);
        }
        if (!in_array($category, $allowedCategories, true)) {
            throw ValidationException::withMessages(['form.category' => __('errors.ehealth.messages.care_plan_category_diagnosis_mismatch')]);
        }
    }

    /**
     * @deprecated Used only by the legacy care plan components. Validation belongs to CarePlanForm and access checks to the policies.
     *  TODO: remove together with the legacy care plan components.
     */
    public function assertDraftSubmissionAllowed(CarePlan $plan): void
    {
        $current = CarePlan::whereKey($plan->id)->firstOrFail();
        if ($this->hasPendingSubmission($current)) {
            throw ValidationException::withMessages(['submission' => __('care-plan.submission_pending')]);
        }
        if ($current->status !== CarePlanStatus::DRAFT->value) {
            throw ValidationException::withMessages(['submission' => __('care-plan.cannot_edit_non_draft')]);
        }
    }

    /**
     * @deprecated Used only by the legacy care plan components. Validation belongs to CarePlanForm and access checks to the policies.
     *  TODO: remove together with the legacy care plan components.
     */
    public function assertDraftSigningReady(CarePlan $plan): void
    {
        $this->assertDraftSubmissionAllowed($plan);
        $resource = $this->getResource($plan->id);
        $this->assertCategoryForEncounter(
            (string) data_get($resource, 'category.coding.0.code', ''),
            (string) data_get($resource, 'encounter.identifier.value', ''),
            (int) $plan->personId
        );
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function encounterData(string $uuid, int $personId, ?string $conditionUuid = null): array
    {
        $encounter = $this->findEncounter($uuid, $personId);
        $data = ['id' => $encounter?->id, 'addresses' => [], 'period_start' => $encounter?->period?->getRawOriginal('start')];
        $conditions = $encounter ? MedicalEventsRepository::encounter()->primaryDiagnosisConditions($encounter) : collect();
        foreach ($conditions as $condition) {
            // A merged preperson's diagnosis must retain the same original owner as its encounter.
            if ((int) $condition->prepersonId !== (int) $encounter->getAttribute('preperson_id')) {
                continue;
            }
            if ($conditionUuid && $conditionUuid !== $condition->uuid) {
                continue;
            }
            $concept = $condition?->code ? MedicalEventsRepository::codeableConcept()->toResource($condition->code) : null;
            if ($concept && !in_array($concept, $data['addresses'], true)) {
                $data['addresses'][] = $concept;
            }
        }

        return $data;
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function loadEncounter(Encounter $encounter): void
    {
        $encounter->loadMissing(['period', 'episode', 'diagnoses.condition']);
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function searchPatients(string $firstName, string $lastName, string $birthDate): array
    {
        $firstName = trim($firstName);
        $lastName = trim($lastName);

        return Person::query()
            ->where('birth_date', $birthDate)
            ->where(function ($query) use ($firstName, $lastName) {
                $query->whereHas('names', function ($nameQuery) use ($firstName, $lastName) {
                    $nameQuery->whereLike('first_name', $firstName)
                        ->whereLike('last_name', $lastName);
                })->orWhereHas('names', function ($nameQuery) use ($firstName, $lastName) {
                    $nameQuery->whereLike('first_name', $lastName)
                        ->whereLike('last_name', $firstName);
                });
            })
            ->with('names') // Eager load names so fullName works!
            ->get(['id', 'uuid', 'birth_date'])
            ->map(fn (Person $person) => [
                'id' => $person->id,
                'uuid' => $person->uuid,
                'name' => trim(($person->primary_name?->last_name . ' ' . $person->primary_name?->first_name . ' ' . $person->primary_name?->second_name) ?? ''),
                'birthDate' => $person->birth_date
                    ? Carbon::parse($person->birth_date)->format(config('app.date_format'))
                    : '-',
            ])
            ->values()
            ->toArray();
    }

    /**
     * eHealth requires the care plan author (SPECIALIST/DOCTOR) to have an active employee_role
     * whose healthcare_service.providing_condition matches care_plan.terms_of_service.
     *
     * @see https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/19686719489/AR+Create+Care+Plan
     *
     * @deprecated Used only by the legacy care plan components. Validation belongs to CarePlanForm and access checks to the policies.
     *  TODO: remove together with the legacy care plan components.
     */
    public function authorHasActiveRoleForTermsOfService(Employee $author, string $termsOfService): bool
    {
        return EmployeeRole::query()
            ->whereEmployeeId($author->id)
            ->whereStatus(EmployeeRoleStatus::ACTIVE)
            ->whereIsActive(true)
            ->whereHas(
                'healthcareService',
                fn ($query) => $query
                    ->whereProvidingCondition($termsOfService)
                    ->whereIsActive(true)
            )
            ->exists();
    }

    /**
     * @deprecated Used only by the legacy care plan components. Synchronization of the care plans with eHealth does not belong to the storage of a care plan.
     *  TODO: remove together with the legacy care plan components.
     */
    public function patientsForSync(int $legalEntityId, User $user): Collection
    {
        $query = Declaration::active()->filterByLegalEntityId($legalEntityId);
        if (!$user->hasAllowedRole(Role::OWNER)) {
            $employeeIds = $user->party->employees()->whereLegalEntityId($legalEntityId)->pluck('id')->all();
            $query->forEmployees($employeeIds);
        }
        $ids = $query->pluck('person_id')->merge(CarePlan::whereLegalEntityId($legalEntityId)->pluck('person_id'))->unique()->all();

        return Person::whereIn('id', $ids)->get();
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function listing(int $legalEntityId, array $filters): Collection
    {
        $query = CarePlan::whereLegalEntityId($legalEntityId)->with($this->uiRelations());
        $this->filterCompleteness($query, $filters['completeness'] ?? CarePlanCompletenessFilter::ALL->value);
        $this->filterStatus($query, $filters['status'] ?? CarePlanStatusFilter::ALL->value);
        foreach (['title' => 'name', 'requisition' => 'requisition'] as $column => $filter) {
            if (!empty($filters[$filter])) {
                $query->whereLike($column, '%'.$filters[$filter].'%');
            }
        }
        if (!empty($filters['encounterId'])) {
            $castType = $query->getConnection()->getDriverName() === 'mysql' ? 'CHAR' : 'TEXT';
            $query->whereRaw('CAST(encounter_id AS '.$castType.') LIKE ?', ['%'.$filters['encounterId'].'%']);
        }
        foreach (['start' => 'startDate', 'end' => 'endDate'] as $boundary => $field) {
            if (!empty($filters[$field])) {
                $date = CarbonImmutable::parse($filters[$field], config('app.timezone'));
                $date = $boundary === 'start' ? $date->startOfDay() : $date->endOfDay();
                $query->whereHas('effectivePeriod', fn ($period) => $period->where($boundary, $boundary === 'start' ? '>=' : '<=', $date->utc()));
            }
        }

        return $this->orderForDisplay($query)->get()->map(fn (CarePlan $plan): CarePlan => $this->present($plan, forListing: true));
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    private function filterStatus(Builder $query, string $status): void
    {
        if ($status === CarePlanStatusFilter::CURRENT->value) {
            $query->whereRaw('LOWER(status) IN (?, ?, ?, ?)', [
                CarePlanStatus::ACTIVE->value,
                CarePlanStatus::PENDING->value,
                CarePlanStatus::DRAFT->value,
                CarePlanStatus::ON_HOLD->value,
            ]);
        } elseif ($status !== '') {
            $query->whereRaw('LOWER(status) = ?', [CarePlanStatus::normalize($status)]);
        }
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function approvalQuery(int $personId, int $legalEntityId): Builder
    {
        return CarePlan::wherePersonId($personId)->whereLegalEntityId($legalEntityId)->whereNotNull('uuid');
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function incompleteApprovalUuids(int $personId, int $legalEntityId): array
    {
        $query = $this->approvalQuery($personId, $legalEntityId);
        $this->filterCompleteness($query, CarePlanCompletenessFilter::INCOMPLETE->value);

        return $query->pluck('uuid')->unique()->values()->all();
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    private function filterCompleteness(Builder $query, string $completeness): void
    {
        if ($completeness === CarePlanCompletenessFilter::COMPLETE->value) {
            $query->where(static fn (Builder $plans) => $plans
                ->whereRaw('LOWER(status) = ?', [CarePlanStatus::DRAFT->value])
                ->orWhere(static fn (Builder $complete) => $complete->whereNotNull('details_synced_at')
                    ->whereDoesntHave('activities', static fn (Builder $activities) => $activities->whereNull('details_synced_at'))));
        } elseif ($completeness === CarePlanCompletenessFilter::INCOMPLETE->value) {
            $query->whereRaw('LOWER(status) <> ?', [CarePlanStatus::DRAFT->value])
                ->where(static fn (Builder $plans) => $plans->whereNull('details_synced_at')
                    ->orWhereHas('activities', static fn (Builder $activities) => $activities->whereNull('details_synced_at')));
        }
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    private function orderForDisplay(Builder $query): Builder
    {
        return $query->orderByRaw("CASE
                WHEN LOWER(care_plans.status) = 'draft' THEN 0
                WHEN care_plans.details_synced_at IS NULL OR EXISTS (
                    SELECT 1 FROM care_plan_activities
                    WHERE care_plan_activities.care_plan_id = care_plans.id AND care_plan_activities.details_synced_at IS NULL
                ) THEN 1 ELSE 0 END")
            ->orderByRaw("CASE LOWER(care_plans.status) WHEN 'active' THEN 0 WHEN 'new' THEN 1 WHEN 'draft' THEN 2 WHEN 'on-hold' THEN 3
                WHEN 'cancelled' THEN 5 WHEN 'canceled' THEN 5 WHEN 'completed' THEN 5 WHEN 'terminated' THEN 5
                WHEN 'revoked' THEN 5 WHEN 'entered-in-error' THEN 5 ELSE 4 END")
            ->orderByRaw('COALESCE((SELECT start FROM periods WHERE periodable_id = care_plans.id AND periodable_type = ? LIMIT 1), care_plans.created_at) DESC', [(new CarePlan())->getMorphClass()])
            ->orderByDesc('care_plans.created_at')->orderByDesc('care_plans.id');
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function episodeUuid(CarePlan $plan): ?string
    {
        $plan->loadMissing('encounter.episode');

        return $plan->encounter?->episode?->value;
    }

    /**
     * @deprecated Used only by the legacy care plan components. Validation belongs to CarePlanForm and access checks to the policies.
     *  TODO: remove together with the legacy care plan components.
     */
    public function hasGrantedApproval(CarePlan $plan, ?string $employeeUuid): bool
    {
        if (!$employeeUuid) {
            return false;
        }
        $plan->loadMissing('approvals.grantedTo');

        // getAttribute('is_verified') avoids the camelCase collision with Approval::isVerified().
        return $plan->approvals->contains(fn ($approval): bool => $approval->grantedTo?->value === $employeeUuid
            && $approval->getAttribute('is_verified') && $approval->accessLevel === 'write'
            && $approval->expiresAt !== null && $approval->expiresAt->isFuture()
            && ApprovalStatus::resolve($approval->status)?->isGranted() === true);
    }

    /**
     * @deprecated Used only by the legacy care plan components. Transformations belong to the DTOs mapped with objectMapper().
     *  TODO: remove together with the legacy care plan components.
     */
    public function displayedDetails(CarePlan $plan, array $dictionaries): array
    {
        $resource = $this->getResource($plan);
        $conceptLabel = static function (?array $concept, string $dictionary) use ($dictionaries): string {
            $labels = collect($concept['coding'] ?? [])->map(
                fn (array $coding): ?string =>
                $dictionaries[$dictionary][$coding['code'] ?? ''] ?? $coding['display'] ?? null
            )->filter()->unique()->all();

            return implode(', ', $labels) ?: ($concept['text'] ?? '—');
        };
        $formatDate = static function (?string $date): string {
            if (!$date) {
                return __('care-plan.no_end_date');
            }
            $format = config('app.date_format').(str_contains($date, 'T') ? ' H:i' : '');

            return CarbonImmutable::parse($date, 'UTC')->setTimezone(config('app.timezone'))->format($format);
        };
        $encounterUuid = data_get($resource, 'encounter.identifier.value');
        $encounter = $encounterUuid ? $this->findEncounter($encounterUuid, $plan->personId) : null;
        $references = collect($resource['supportingInfo'] ?? []);
        $episodeUuids = $references->pluck('identifier.value')->filter()->all();
        $episodes = Episode::wherePersonId($plan->personId)->whereIn('uuid', $episodeUuids)->pluck('name', 'uuid');
        $diagnoses = [];
        $conditions = $this->addressConditions($plan);
        $diagnosisCodes = collect($resource['addresses'] ?? [])->flatMap(function (array $address) use ($conditions): array {
            $condition = $conditions->get(data_get($address, 'reference.identifier.value'));

            return $condition?->code ? MedicalEventsRepository::codeableConcept()->toResource($condition->code)['coding'] ?? [] : ($address['coding'] ?? []);
        })
            ->where('system', 'eHealth/ICD10_AM/condition_codes')->pluck('code')->all();
        $diagnosisNames = Icd10::whereIn('code', $diagnosisCodes)->pluck('description', 'code');
        foreach ($resource['addresses'] ?? [] as $address) {
            $condition = $conditions->get(data_get($address, 'reference.identifier.value'));
            $concept = $condition?->code ? MedicalEventsRepository::codeableConcept()->toResource($condition->code) : $address;
            foreach ($concept['coding'] ?? [] as $coding) {
                $code = $coding['code'] ?? '';
                $name = $diagnosisNames[$code] ?? $dictionaries['icpc2_codes'][$code] ?? $coding['display'] ?? $concept['text'] ?? '';
                $diagnoses[] = trim($code.($name && $name !== $code ? ' — '.$name : ''));
            }
        }

        return [
            'requisition' => $resource['requisition'] ?? '—',
            'status' => CarePlanStatus::labelFor($resource['status'] ?? null),
            'category' => $conceptLabel($resource['category'] ?? null, 'care_plan_categories'),
            'title' => $resource['title'] ?? '—',
            'period' => $formatDate(data_get($resource, 'period.start')).' — '.$formatDate(data_get($resource, 'period.end')),
            'encounter' => $encounter ? __('care-plan.encounter').' №'.$encounter->id : __('care-plan.reference_unavailable'),
            'supporting_info' => $references->map(fn (array $reference): string => $episodes->get(data_get($reference, 'identifier.value')) ?: $reference['displayValue'] ?? __('care-plan.reference_unavailable'))->all(),
            'addresses' => array_values(array_unique($diagnoses)),
            'description' => $resource['description'] ?? '—',
            'status_reason' => $conceptLabel($resource['statusReason'] ?? null, match (CarePlanStatus::fromStored($resource['status'] ?? null)) {
                CarePlanStatus::COMPLETED => 'care_plan_complete_reasons',
                default => 'care_plan_cancel_reasons',
            }),
            'note' => $resource['note'] ?? '—',
        ];
    }

    /**
     * @deprecated Used only by the legacy care plan components. Storage of the legacy components; a care plan is stored with save().
     *  TODO: remove together with the legacy care plan components.
     */
    public function removeApproval(CarePlan $plan, string $uuid): void
    {
        $plan->approvals()->whereUuid($uuid)->delete();
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function approvalEmployees(int $legalEntityId): array
    {
        return Employee::whereLegalEntityId($legalEntityId)->whereStatus('APPROVED')->whereIsActive(true)->whereIn('employee_type', [Role::DOCTOR->value, Role::SPECIALIST->value])->with('party')->get()
            ->map(fn ($employee): array => ['uuid' => $employee->uuid, 'label' => trim($employee->fullName).' ('.$employee->positionLabel().')'])->all();
    }

    /**
     * @deprecated Used only by the legacy care plan components. Validation belongs to CarePlanForm and access checks to the policies.
     *  TODO: remove together with the legacy care plan components.
     */
    public function assertApprovalCreationReady(CarePlan $plan): void
    {
        $plan = CarePlan::whereKey($plan->id)->firstOrFail();
        if ($this->hasPendingSubmission($plan)) {
            throw ValidationException::withMessages(['submission' => __('care-plan.submission_pending')]);
        }
        if ($plan->status === CarePlanStatus::DRAFT->value || blank($plan->uuid)) {
            throw ValidationException::withMessages(['submission' => __('care-plan.cannot_grant_unregistered')]);
        }
    }

    /**
     * @deprecated Used only by the legacy care plan components. Validation belongs to CarePlanForm and access checks to the policies.
     *  TODO: remove together with the legacy care plan components.
     */
    public function assertApprovalRecipient(string $employeeUuid, int $legalEntityId): void
    {
        if (!Employee::whereUuid($employeeUuid)->whereLegalEntityId($legalEntityId)->whereStatus('APPROVED')->whereIsActive(true)->exists()) {
            throw ValidationException::withMessages(['newApproval.employee_uuid' => __('care-plan.employee_not_found')]);
        }
    }

    public function hasPendingSubmission(CarePlan|CarePlanActivity $record): bool
    {
        return $record->ehealthLinks()->where('status', JobStatus::PENDING->value)->exists();
    }

    /**
     * @deprecated Used only by the legacy care plan components. Storage of the legacy components; a care plan is stored with save().
     *  TODO: remove together with the legacy care plan components.
     */
    public function setInpatientApprovalProgress(EhealthLink $submission, string $status, ?int $linkId = null): void
    {
        $this->storageTransaction(function () use ($submission, $status, $linkId): void {
            $job = $submission->job()->lockForUpdate()->firstOrFail();
            $requestData = $job->request_data;
            $requestData['inpatientApproval'] = array_replace($requestData['inpatientApproval'] ?? [], ['status' => $status, 'linkId' => $linkId]);
            $job->update(['request_data' => $requestData]);
        });
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function inpatientApprovalProgress(CarePlan $plan): array
    {
        $submission = $this->latestSubmissionLink($plan);
        $progress = data_get($submission?->job?->request_data, 'inpatientApproval', []);
        if (($progress['status'] ?? null) !== 'queued') {
            return $progress;
        }
        $batchId = $progress['batchId'] ?? null;
        if ($batchId !== null) {
            $batch = Bus::findBatch($batchId);
            if ($batch === null || $batch->cancelled() || $batch->finished()) {
                $progress['status'] = 'failed';
            }
        } elseif ($submission->job->updated_at->lte(now()->subMinutes(2))) {
            // Older code could store "queued" before the job class loaded, without ever dispatching it.
            $progress['status'] = 'failed';
        }

        return $progress;
    }

    /**
     * @deprecated Used only by the legacy care plan components. Data selection belongs to model scopes and relations, and preparing the form to the component.
     *  TODO: remove together with the legacy care plan components.
     */
    public function latestSubmissionLink(CarePlan $plan): ?EhealthLink
    {
        return $plan->ehealthLinks()->with('job')->latest('id')->first();
    }

    /**
     * Persist the queue receipt and its batch together, so the page never waits for an untracked job.
     *
     * @deprecated Used only by the legacy care plan components. Storage of the legacy components; a care plan is stored with save().
     *  TODO: remove together with the legacy care plan components.
     */
    public function queueInpatientApproval(EhealthLink $submission, LegalEntity $legalEntity, User $user, string $bearerToken, ?string $employeeUuid = null): void
    {
        $this->storageTransaction(function () use ($submission, $legalEntity, $user, $bearerToken, $employeeUuid): void {
            $job = $submission->job()->lockForUpdate()->firstOrFail();
            $requestData = $job->request_data;
            $progress = $requestData['inpatientApproval'] ?? [];
            if (in_array($progress['status'] ?? null, ['queued', 'pending'], true) && !empty($progress['batchId'])) {
                $existingBatch = Bus::findBatch($progress['batchId']);
                if ($existingBatch !== null && !$existingBatch->finished() && !$existingBatch->cancelled()) {
                    return;
                }
            }
            $batch = Bus::batch([
                (new CarePlanInpatientApprovalProcessing($submission, $legalEntity, $employeeUuid))->afterCommit(),
            ])->withOption('legal_entity_id', $legalEntity->id)
                ->withOption('token', Crypt::encryptString($bearerToken))
                ->withOption('user', $user)
                ->name(CarePlanInpatientApprovalProcessing::BATCH_NAME)->onQueue('sync')->dispatch();
            $requestData['inpatientApproval'] = ['status' => 'queued', 'linkId' => null, 'batchId' => $batch->id];
            $job->update(['request_data' => $requestData]);
        });
    }

    public function beginSubmission(CarePlan|CarePlanActivity $record, array $changes): EhealthLink
    {
        return $this->storageTransaction(function () use ($record, $changes) {
            $record = $record->newQuery()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($this->hasPendingSubmission($record)) {
                throw ValidationException::withMessages(['submission' => __('care-plan.submission_pending')]);
            }

            $resource = $record instanceof CarePlan ? $this->getResource($record->id) : Repository::carePlanActivity()->getResource($record->id);

            return RemoteEHealthLinksProcessing::startSubmission($record, ['changes' => $changes, 'resource' => $resource]);
        });
    }

    /**
     * Apply only a confirmed response; the request is never evidence that eHealth accepted it.
     *
     * @deprecated Used only by the legacy care plan components. Transformations belong to the DTOs mapped with objectMapper().
     *  TODO: remove together with the legacy care plan components.
     */
    public function applySubmissionResult(EhealthLink $link, array $jobData): void
    {
        $record = $link->linkable;
        $data = $jobData['response_data'] ?? $jobData['result'] ?? $jobData['data'] ?? [];
        $data = $data[0] ?? $data;
        $data = $data['response_data'] ?? $data['result'] ?? $data['data'] ?? $data;
        $data = $data[0] ?? $data;
        $data = $data['data'] ?? $data;
        $data = Arr::toCamelCase($data);
        if (isset($data['id']) && $data['id'] !== $record->uuid) {
            throw ValidationException::withMessages(['id' => 'The processed resource does not match the submitted record.']);
        }
        if (isset($data['status']) && in_array(strtolower($data['status']), ['processed', 'pending', 'processing', 'success', 'failed', 'accepted', 'queued'], true)) {
            unset($data['status']);
            $data = array_diff_key($data, array_flip(['links', 'eta', 'jobId', 'statusCode']));
        }
        $changes = $link->job->request_data['changes'];
        $original = $link->job->request_data['resource'];
        if ($record instanceof CarePlan) {
            $resource = array_replace($original, $changes, $data);
            $this->storeResource($resource, $record->personId, $record->legalEntityId, $record->id);
        } else {
            $repository = Repository::carePlanActivity();
            $resource = $original;
            $resource['detail'] = array_replace($resource['detail'], $changes);
            foreach (['outcomeCodeableConcept', 'outcomeReference'] as $field) {
                if (array_key_exists($field, $changes)) {
                    $resource[$field] = $changes[$field];
                    unset($resource['detail'][$field]);
                }
            }
            $detail = array_replace($resource['detail'], $data['detail'] ?? []);
            $resource = array_replace($resource, $data);
            $resource['detail'] = $detail;
            $repository->storeResource($resource, $record->carePlan, $record->id);
        }
    }

    public function finishSubmission(EhealthLink $link, array $jobData, bool $queueInpatientApproval = false): bool
    {
        return $this->storageTransaction(function () use ($link, $jobData, $queueInpatientApproval): bool {
            $link = EhealthLink::whereKey($link->id)->lockForUpdate()->firstOrFail();
            if ($link->status !== JobStatus::PENDING->value) {
                return false;
            }
            $processed = strtolower((string) ($jobData['status'] ?? '')) === 'processed';
            if ($processed) {
                $this->applySubmissionResult($link, $jobData);
                if ($link->linkable instanceof CarePlanActivity && isset($jobData['carePlanResource'])) {
                    $plan = $link->linkable->carePlan;
                    $this->storeResource($jobData['carePlanResource'], $plan->personId, $plan->legalEntityId, $plan->id);
                }
            }
            $status = $processed ? JobStatus::PROCESSED->value : JobStatus::FAILED->value;
            if ($processed && $queueInpatientApproval && $link->linkable instanceof CarePlan) {
                $requestData = $link->job->request_data;
                $requestData['inpatientApproval'] = ['status' => 'queued', 'linkId' => null];
                $link->job()->update(['request_data' => $requestData]);
            }
            $link->job()->update(['status' => $status, 'response_data' => $jobData]);
            $link->update([
                'status' => $status,
                'error' => $processed ? null : (is_array($jobData['error'] ?? null) ? $jobData['error'] : ['message' => $jobData['error'] ?? __('errors.ehealth.messages.request_error')]),
                'error_code' => $processed ? null : ($jobData['status_code'] ?? null),
            ]);

            return true;
        });
    }
}
