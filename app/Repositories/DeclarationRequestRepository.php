<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Arr;
use App\Dto\DeclarationRequest\Model as DeclarationRequestData;
use App\Enums\Declaration\RequestStatus;
use App\Enums\JobStatus;
use App\Enums\Status;
use App\Models\DeclarationRequest;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\License;
use App\Models\Person\Person;
use App\Models\Relations\Address;
use App\Models\Relations\AuthenticationMethod;
use App\Models\Relations\Document;
use App\Models\Relations\Party;
use App\Models\Relations\Phone;
use BackedEnum;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;
use UnexpectedValueException;

class DeclarationRequestRepository
{
    /**
     * Store declaration request data during creation or local saving.
     *
     * @throws Throwable
     */
    public function store(DeclarationRequestData $data): DeclarationRequest
    {
        $declarationRequest = objectMapper()->map($data, DeclarationRequest::class);

        $declarationRequest->saveOrFail();

        return $declarationRequest;
    }

    /**
     * Sync full declaration request data and its related person.
     *
     * @throws Throwable
     */
    public function syncDetails(
        DeclarationRequestData $data,
        DeclarationRequest $declarationRequest,
        ?array $person,
        array $urgentData,
    ): void {
        DB::transaction(function () use ($data, $declarationRequest, $person, $urgentData): void {
            objectMapper()->map($data, $declarationRequest);

            if (!empty($person['id'])) {
                if ($data->personUuid !== null && $data->personUuid !== $person['id']) {
                    throw new UnexpectedValueException('Declaration request person UUID mismatch');
                }

                $this->syncRequestPerson($declarationRequest, $person, $urgentData);
            }

            $declarationRequest->syncStatus = JobStatus::COMPLETED->value;

            $declarationRequest->saveOrFail();
        });
    }

    /**
     * Sync declaration requests returned by the list endpoint.
     *
     * @param  Collection<int, DeclarationRequestData>  $requests
     * @throws Throwable
     */
    public function sync(LegalEntity $legalEntity, Collection $requests): void
    {
        if ($requests->isEmpty()) {
            return;
        }

        DB::transaction(static function () use ($legalEntity, $requests): void {
            $uuids = $requests->pluck('uuid')->unique();

            if (
                DeclarationRequest::whereIn('uuid', $uuids)
                    ->where('legal_entity_id', '!=', $legalEntity->id)
                    ->exists()
            ) {
                throw new UnexpectedValueException(
                    'Declaration request belongs to another legal entity',
                );
            }

            $columns = [
                'uuid',
                'start_date',
                'end_date',
                'status',
                'status_reason',
                'channel',
                'person_id',
                'employee_id',
                'division_id',
                'legal_entity_id',
                'authorize_with',
                'parent_declaration_uuid',
                'system_declaration_limit',
                'current_declaration_count',
                'sync_status',
            ];

            $defaults = array_fill_keys($columns, null);

            $rows = $requests->map(
                static fn(DeclarationRequestData $data): array => array_replace(
                    $defaults,
                    Arr::only(
                        objectMapper()
                            ->map($data, DeclarationRequest::class)
                            ->getAttributes(),
                        $columns,
                    ),
                ),
            )->values()->all();

            DeclarationRequest::upsert(
                $rows,
                uniqueBy: ['uuid'],
                update: array_values(array_diff($columns, ['uuid', 'legal_entity_id'])),
            );

            if (
                DeclarationRequest::filterByLegalEntityId($legalEntity->id)
                    ->whereIn('uuid', $uuids)
                    ->count() !== $uuids->count()
            ) {
                throw new UnexpectedValueException(
                    'Declaration request synchronization legal entity mismatch',
                );
            }
        });
    }

    /**
     * Create a patient who is not in the MIS yet from the person data their request is signed with.
     *
     * @param  array  $personData
     * @return Person
     * @throws Throwable
     */
    public function createPerson(array $personData): Person
    {
        return DB::transaction(function () use ($personData): Person {
            $person = Person::create([
                ...array_intersect_key($personData, array_flip(new Person()->getFillable())),
                'uuid' => $personData['id'],
            ]);

            $this->syncPersonData([...$personData, 'phones' => $personData['phones'] ?? []]);

            if (!empty($personData['confidant_person'])) {
                Repository::confidantPerson()->addConfidantPerson([
                    ...$personData['confidant_person'],
                    'person_id' => $person->id,
                ]);
            }

            return $person;
        });
    }

    /**
     * Update a declaration request with data returned after creation.
     *
     * @throws Throwable
     */
    public function update(
        DeclarationRequest $declarationRequest,
        DeclarationRequestData $data,
    ): void {
        objectMapper()->map($data, $declarationRequest);

        $declarationRequest->syncStatus = JobStatus::PARTIAL->value;

        $declarationRequest->saveOrFail();
    }

    /**
     * Update declaration request after approval.
     *
     * @throws Throwable
     */
    public function updateAfterApprove(
        DeclarationRequest $declarationRequest,
        DeclarationRequestData $data,
    ): void {
        if ($data->uuid !== $declarationRequest->uuid) {
            throw new UnexpectedValueException('Declaration request UUID mismatch');
        }

        $declarationRequest->fill([
            'status' => $data->status,
            'data_to_be_signed' => $data->dataToBeSigned,
            'sync_status' => JobStatus::PARTIAL->value,
        ]);

        $declarationRequest->saveOrFail();
    }

    /**
     * Update status column by provided ID.
     *
     * @param  int  $id
     * @param  string  $status
     * @return void
     */
    public function updateStatus(int $id, string $status): void
    {
        DeclarationRequest::where('id', $id)->update([
            'status' => $status,
            'sync_status' => JobStatus::PARTIAL->value,
        ]);
    }

    /**
     * Cancel the patient's other pending requests, which a newly created request supersedes.
     *
     * @param  int  $personId
     * @param  int  $exceptId  ID of the just created request
     * @return void
     */
    public function cancelPendingRequests(int $personId, int $exceptId): void
    {
        DeclarationRequest::wherePersonId($personId)
            ->whereKeyNot($exceptId)
            ->whereIn('status', [RequestStatus::NEW->value, RequestStatus::APPROVED->value])
            ->update([
                'status' => RequestStatus::CANCELLED->value,
                'sync_status' => JobStatus::PARTIAL->value,
            ]);
    }

    /**
     * Update declaration request after rejection.
     *
     * @throws Throwable
     */
    public function updateAfterReject(
        DeclarationRequest $declarationRequest,
        DeclarationRequestData $data,
    ): void {
        if ($data->uuid !== $declarationRequest->uuid) {
            throw new UnexpectedValueException('Declaration request UUID mismatch');
        }

        $declarationRequest->fill([
            'status' => $data->status,
            'status_reason' => $data->statusReason,
            'sync_status' => JobStatus::PARTIAL->value,
        ]);

        $declarationRequest->saveOrFail();
    }

    /**
     * Sync all persons data with addresses, authentication methods, documents and phones.
     *
     * @param  array  $personData
     * @return bool
     */
    public function syncPersonData(array $personData): bool
    {
        $person = Person::where('uuid', $personData['id'] ?? $personData['uuid'])
            ->with(['names', 'addresses', 'authenticationMethods', 'documents', 'phones', 'confidantPersons'])
            ->firstOrFail();

        $isUpdated = false;

        if (isset($personData['emergency_contact'])) {
            $isUpdated |= $this->syncJsonField($person, 'emergency_contact', $personData['emergency_contact']);
        }

        // Emergency contact has been updated, so delete it.
        unset($personData['emergency_contact']);
        $isUpdated |= $this->syncBasicData($person, $personData);
        $isUpdated |= $this->syncPersonNames($person, $personData);

        $isUpdated |= $this->syncRelatedData($person, 'addresses', $personData['addresses'], Address::class);
        $isUpdated |= $this->syncRelatedData(
            $person,
            'authenticationMethods',
            $personData['authentication_methods'],
            AuthenticationMethod::class,
        );
        $isUpdated |= $this->syncRelatedData($person, 'documents', $personData['documents'], Document::class);
        $isUpdated |= $this->syncRelatedData($person, 'phones', $personData['phones'], Phone::class);

        return (bool) $isUpdated;
    }

    /**
     * Sync the person's uk name group from the flat declaration payload.
     *
     * The declaration endpoint returns names inline (first_name, last_name, second_name)
     * instead of a names[] array, so the single uk name group is rebuilt from those fields.
     *
     * @param  Person  $person
     * @param  array  $personData
     * @return bool
     */
    public function syncPersonNames(Person $person, array $personData): bool
    {
        $incoming = [
            'language' => 'uk',
            'first_name' => $personData['first_name'] ?? null,
            'last_name' => $personData['last_name'] ?? null,
            'second_name' => $personData['second_name'] ?? null,
        ];

        $existing = $person->names->firstWhere('language', 'uk');

        if (!$existing) {
            $person->names()->create($incoming);

            return true;
        }

        $diff = array_diff_assoc($incoming, $existing->only(array_keys($incoming)));

        if (empty($diff)) {
            return false;
        }

        $existing->update($diff);

        return true;
    }

    /**
     * Sync the employee's position.
     *
     * @param  array  $employeeData
     * @return bool
     */
    public function syncEmployeeData(array $employeeData): bool
    {
        $updated = Employee::where('uuid', $employeeData['id'])
            ->where('position', '!=', $employeeData['position'])
            ->update(['position' => $employeeData['position']]);

        return $updated > 0;
    }

    /**
     * Sync party data with phones.
     *
     * @param  array  $partyData
     * @return bool
     */
    public function syncPartyData(array $partyData): bool
    {
        $party = Party::where('uuid', $partyData['id'])
            ->with('phones')
            ->select(['id', 'first_name', 'last_name', 'second_name', 'tax_id'])
            ->firstOrFail();
        $isUpdated = false;

        $isUpdated |= $this->syncBasicData($party, $partyData);

        $isUpdated |= $this->syncRelatedData($party, 'phones', $partyData['phones'], Phone::class);

        return (bool) $isUpdated;
    }

    /**
     * Sync division data with addresses and phones.
     *
     * @param  array  $divisionData
     * @return bool
     */
    public function syncDivisionData(array $divisionData): bool
    {
        if (empty($divisionData['id'])) {
            return false;
        }

        $division = Division::where('uuid', $divisionData['id'])
            ->with(['addresses', 'phones'])
            ->select(['id', 'email', 'external_id', 'name', 'type'])
            ->first();

        if (!$division) {
            return false;
        }

        $isUpdated = false;
        unset($divisionData['legal_entity_id']);

        if (\array_key_exists('name', $divisionData) && $divisionData['name'] === null) {
            unset($divisionData['name']);
        }

        $isUpdated |= $this->syncBasicData($division, $divisionData);

        $isUpdated |= $this->syncRelatedData($division, 'addresses', $divisionData['addresses'] ?? [], Address::class);
        $isUpdated |= $this->syncRelatedData($division, 'phones', $divisionData['phones'] ?? [], Phone::class);

        return (bool) $isUpdated;
    }

    /**
     * Sync legal entity data with addresses, phones and licences.
     *
     * @param  array  $legalEntityData
     * @return bool
     */
    public function syncLegalEntityData(array $legalEntityData): bool
    {
        $legalEntity = LegalEntity::where('uuid', $legalEntityData['id'])
            ->with(['addresses', 'phones', 'licenses'])
            ->firstOrFail();
        $isUpdated = false;

        $isUpdated |= $this->syncBasicData($legalEntity, $legalEntityData);

        $legalEntityData['edr'] = [
            'legal_form' => $legalEntityData['legal_form'],
            'name' => $legalEntityData['name'],
            'public_name' => $legalEntityData['public_name'],
            'short_name' => $legalEntityData['short_name'],
        ];
        $isUpdated |= $this->syncJsonField($legalEntity, 'edr', $legalEntityData['edr']);

        // The legal_entity_id column has been removed to avoid updating it.
        $licenses = collect($legalEntityData['licenses'])
            ->map(function (array $license) use ($legalEntity) {
                $license['legal_entity_id'] = $legalEntity->id;

                return $license;
            })
            ->toArray();
        $isUpdated |= $this->syncRelatedData($legalEntity, 'licenses', $licenses, License::class);
        $isUpdated |= $this->syncRelatedData($legalEntity, 'addresses', $legalEntityData['addresses'], Address::class);
        $isUpdated |= $this->syncRelatedData($legalEntity, 'phones', $legalEntityData['phones'], Phone::class);

        return (bool) $isUpdated;
    }

    /**
     * Update fillable rows if they differ.
     *
     * @param  Model  $model
     * @param  array  $modelData
     * @return bool
     */
    protected function syncBasicData(Model $model, array $modelData): bool
    {
        $fillable = $model->getFillable();

        $attributes = collect($modelData)
            ->only($fillable)
            ->toArray();

        $model->fill($attributes);

        if ($model->isDirty()) {
            $model->save();

            return true;
        }

        return false;
    }

    /**
     * Sync JSON field if they differ.
     *
     * @param  Model  $model
     * @param  string  $field
     * @param  array  $newData
     * @return bool
     */
    protected function syncJsonField(Model $model, string $field, array $newData): bool
    {
        $current = collect($model->{$field} ?? []);
        $incoming = collect($newData);

        $merged = $current->merge($incoming);

        $sortedCurrent = Arr::sortArrayRecursive($model->{$field});
        $sortedMerged = Arr::sortArrayRecursive($merged->toArray());

        if ($sortedMerged !== $sortedCurrent) {
            $model->{$field} = $merged->toArray();
            $model->save();

            return true;
        }

        return false;
    }

    /**
     * Sync related data using fillable for comparison.
     *
     * @param  Model  $model
     * @param  string  $relationName
     * @param  array  $incomingData
     * @param  string  $modelClass  Model to sync with
     * @return bool
     */
    public function syncRelatedData(
        Model $model,
        string $relationName,
        array $incomingData,
        string $modelClass,
    ): bool {
        if (empty($incomingData)) {
            return false;
        }

        $fillable = new $modelClass()->getFillable();
        $changed = false;

        // If the relation data is empty, create it.
        if ($model->{$relationName}->isEmpty()) {
            $attributes = collect($incomingData)
                ->map(function (array $item) use ($fillable) {
                    return collect($item)
                        ->only($fillable)
                        ->toArray();
                })
                ->toArray();

            $model->$relationName()->createMany($attributes);

            return true;
        }

        // Update existing data if a difference is found.
        foreach ($incomingData as $incoming) {
            // Find by type
            $existing = $model->{$relationName}->firstWhere('type', $incoming['type']);

            $data = collect($incoming)
                ->only($fillable)
                ->map(fn(mixed $value) => $value instanceof BackedEnum ? $value->value : $value)
                ->toArray();

            if ($existing) {
                // Convert Carbon object to string, and Enum to string
                $existingData = collect($existing->only($fillable))
                    ->map(function ($value) {
                        if ($value instanceof Carbon) {
                            return $value->toDateString();
                        }

                        if ($value instanceof BackedEnum) {
                            return $value->value;
                        }

                        return $value;
                    })
                    ->toArray();

                $diff = array_diff_assoc($data, $existingData);
                if (!empty($diff)) {
                    $existing->update($diff);
                    $changed = true;
                }
            } else {
                $model->$relationName()->create($data);
                $changed = true;
            }
        }

        return $changed;
    }

    private function syncRequestPerson(
        DeclarationRequest $declarationRequest,
        array $person,
        array $urgentData,
    ): void {
        $personModel = Person::whereUuid($person['id'])->first();

        if ($declarationRequest->personId !== null && $declarationRequest->personId !== $personModel?->id) {
            throw new UnexpectedValueException('Declaration request person mismatch');
        }

        $needsSync = $personModel === null;

        if ($personModel !== null) {
            $declarationRequest->person()->associate($personModel);

            foreach ([
                'no_tax_id',
                'tax_id',
                'email',
                'emergency_contact',
                'secret',
                'unzr',
                'birth_country',
                'birth_settlement',
            ] as $field) {
                if (
                    array_key_exists($field, $person)
                    && $personModel->getAttribute($field) !== $person[$field]
                ) {
                    $needsSync = true;

                    break;
                }
            }
        }

        if (!$needsSync) {
            return;
        }

        $person['addresses'] ??= [];
        $person['documents'] ??= [];
        $person['phones'] ??= [];
        $person['patient_signed'] ??= false;
        $person['process_disclosure_data_consent'] ??= true;
        $person['authentication_methods'] ??= !empty($urgentData['authentication_method_current']) ? [$urgentData['authentication_method_current']] : [];

        if ($personModel === null) {
            $declarationRequest->person()->associate($this->createPerson($person));

            return;
        }

        $this->syncPersonData($person);

        if (!empty($person['confidant_person'])) {
            Repository::confidantPerson()->addConfidantPerson([
                ...$person['confidant_person'],
                'person_id' => $personModel->id,
            ]);
        }
    }
}
