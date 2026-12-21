<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Arr;
use App\Models\Person\Person;
use App\Models\Person\PersonRequest;
use App\Models\Relations\PersonVerificationDetail;
use App\Rules\PhoneNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class PersonRepository
{
    /**
     * Response keys that are stored through relations, so they must never reach the person attributes.
     */
    private const array RELATION_FIELDS = [
        'names',
        'documents',
        'phones',
        'authentication_methods',
        'addresses',
        'confidant_person',
        'confidant_person_relationship',
    ];

    public function getById(int $personId): Person
    {
        return Person::findOrFail($personId);
    }

    /**
     * The registry can show local patients without a UUID. The picker needs an eHealth
     * identifier, so those records must not prevent a remote search.
     *
     * @param  array{person: array, names: array, documents: array, phone: ?string}  $filters
     * @return list<array>
     */
    public function search(array $filters, bool $registeredOnly = false): array
    {
        return Person::with(['phones', 'names', 'documents'])
            ->when($registeredOnly, static fn($query) => $query->whereNotNull('uuid'))
            ->matchingSearch($filters)
            ->get(['id', 'uuid', 'gender', 'birth_country', 'birth_settlement', 'birth_date', 'tax_id', 'verification_status'])
            ->toArray();
    }

    /**
     * Match the selected eHealth result by UUID. Save a new patient, names and phones together.
     * For an existing patient, fill only missing details because the search response can be partial.
     *
     * @param  array<string, mixed>  $result  Validated snake_case search row with the eHealth UUID in id.
     * @throws Throwable If local validation or persistence fails, the transaction is rolled back.
     */
    public function saveSearchResult(array $result): Person
    {
        return DB::transaction(function () use ($result): Person {
            $person = Person::firstOrCreate(
                ['uuid' => $result['id']],
                fn(): array => $this->newPersonAttributes($result),
            );

            if ($person->wasRecentlyCreated) {
                $person->names()->createMany(array_map(
                    static fn(array $name): array => Arr::only(
                        $name,
                        ['language', 'first_name', 'last_name', 'second_name', 'no_last_name'],
                    ),
                    $result['names'],
                ));
                $person->phones()->createMany(array_map(
                    static fn(array $phone): array => Arr::only($phone, ['type', 'number']),
                    $result['phones'] ?? [],
                ));
            } else {
                $this->fillMissingSearchData($person, $result);
            }

            return $person;
        });
    }

    public function searchBySurname(string $surname): array
    {
        return Person::whereHas('names', fn($query) => $query->whereLike('last_name', '%' . $surname . '%'))
            ->whereNotNull('uuid')->with('names')->orderBy('id')->limit(20)->get()
            ->map(fn(Person $person): array => ['id' => $person->id, 'name' => $person->fullName])->all();
    }

    /**
     * Create person.
     *
     * @param  array  $validatedData
     * @param  string  $uuid
     * @return void
     * @throws Throwable
     */
    public function create(array $validatedData, string $uuid): void
    {
        $personData = $validatedData['person'];
        $personFields = Arr::except($personData, self::RELATION_FIELDS);
        $personRequestUuid = $personFields['uuid'];
        // set created person_id as uuid
        Arr::set($personFields, 'uuid', $uuid);

        $person = Person::create($personFields);

        // associate person request with person
        $personRequest = PersonRequest::whereUuid($personRequestUuid)->firstOrFail();
        $personRequest->person()->associate($person)->save();

        $person->names()->createMany($personData['names']);
        $person->documents()->createMany($personData['documents']);
        $person->addresses()->createMany($personData['addresses']);
        $person->authenticationMethods()->createMany($personData['authentication_methods']);

        // Save related data
        if (!empty($personData['phones'])) {
            $person->phones()->createMany($personData['phones']);
        }

        if (!empty($personData['confidant_person'])) {
            $confidant = $person->confidantPersons()->create([
                'uuid' => $personData['uuid'],
                'person_id' => $personData['confidant_person']['person_id'],
                'subject_person_id' => $person->id,
            ]);

            if (!empty($personData['confidant_person']['documents_relationship'])) {
                $confidant->documentsRelationship()->createMany(
                    $personData['confidant_person']['documents_relationship'],
                );
            }
        }
    }

    /**
     * Update person with related relationships.
     *
     * @param  array  $validatedData
     * @param  string  $uuid
     * @return void
     * @throws Throwable
     */
    public function update(array $validatedData, string $uuid): void
    {
        $personData = $validatedData['person'];
        $personFields = Arr::except($personData, self::RELATION_FIELDS);
        $personRequestUuid = $personFields['uuid'];
        // set created person_id as uuid
        Arr::set($personFields, 'uuid', $uuid);

        $person = Person::whereUuid($uuid)->firstOrFail();
        $person->update($personFields);

        // associate person request
        $personRequest = PersonRequest::whereUuid($personRequestUuid)->firstOrFail();
        $personRequest->person()->associate($person)->save();

        $this->syncRelations($person, $personData);
    }

    /**
     * Sync person with related relationships.
     *
     * @param  array  $personData
     * @param  string  $uuid
     * @return void
     * @throws Throwable
     */
    public function sync(array $personData, string $uuid): void
    {
        $personFields = Arr::except($personData, self::RELATION_FIELDS);

        // set created person_id as uuid
        Arr::set($personFields, 'uuid', $uuid);

        $person = Person::whereUuid($uuid)->firstOrFail();
        $person->update($personFields);

        $this->syncRelations($person, $personData);
    }

    /**
     * Run local checks only when firstOrCreate needs to insert a patient. An existing patient
     * may already own the returned tax ID. The local phone format is stricter than eHealth's.
     *
     * @return array<string, mixed> Patient columns only. Names and phones are saved separately.
     * @throws \Illuminate\Validation\ValidationException
     */
    protected function newPersonAttributes(array $result): array
    {
        Validator::make($result, [
            'tax_id' => ['nullable', 'string', Rule::unique(Person::class, 'tax_id')],
            'names.*.no_last_name' => ['sometimes', 'boolean'],
            'phones.*.number' => ['required', new PhoneNumber()],
        ], [], ['phones.*.number' => __('forms.phone_number')])->validate();

        return Arr::only($result, ['birth_date', 'birth_country', 'birth_settlement', 'gender', 'tax_id']);
    }

    /**
     * Fill in the birthdate and last names the person was stored without. The person search leaves out the values
     * that were not searched for or did not match, so a later search may bring the ones missing so far.
     *
     * @param  Person  $person
     * @param  array  $personData
     * @return void
     */
    protected function fillMissingSearchData(Person $person, array $personData): void
    {
        if ($person->birthDate === null && !empty($personData['birth_date'])) {
            $person->update(['birth_date' => $personData['birth_date']]);
        }

        foreach ($personData['names'] ?? [] as $name) {
            if (empty($name['last_name'])) {
                continue;
            }

            $person->names()
                ->whereLanguage($name['language'])
                ->whereNull('last_name')
                ->whereNoLastName(false)
                ->update(['last_name' => $name['last_name']]);
        }
    }

    /**
     * Sync the person relations that both update and sync rebuild from the eHealth response.
     *
     * @param  Person  $person
     * @param  array  $personData
     * @return void
     */
    private function syncRelations(Person $person, array $personData): void
    {
        $this->syncChildren($person->names(), $personData['names']);
        $this->syncChildren($person->documents(), $personData['documents']);
        $this->syncChildren($person->addresses(), $personData['addresses']);

        if (!empty($personData['phones'])) {
            $this->syncChildren($person->phones(), $personData['phones']);
        }
    }

    /**
     * Sync child rows positionally: update the row already sitting at each position, create the missing ones
     * and drop the surplus tail.
     *
     * @param  HasOneOrMany  $relation
     * @param  array  $rows
     * @return void
     */
    private function syncChildren(HasOneOrMany $relation, array $rows): void
    {
        $existingRows = $relation->get();
        $rows = array_values($rows);

        foreach ($rows as $index => $row) {
            $existingRow = $existingRows[$index] ?? null;

            if ($existingRow) {
                $existingRow->update($row);
            } else {
                $relation->create($row);
            }
        }

        $existingRows->slice(count($rows))->each(static fn(Model $extra): ?bool => $extra->delete());
    }

    /**
     * Update verification status.
     *
     * @param  int  $personId
     * @param  string  $verificationStatus
     * @return void
     */
    public function updateVerificationStatusById(int $personId, string $verificationStatus): void
    {
        Person::whereId($personId)->update(['verification_status' => $verificationStatus]);
    }

    /**
     * Store the person verification result of each registry.
     *
     * @param  int  $personId
     * @param  array  $details
     * @return void
     */
    public function syncVerificationDetails(int $personId, array $details): void
    {
        $columns = array_fill_keys(new PersonVerificationDetail()->getFillable(), null);

        $rows = Arr::map($details, static fn(array $detail, string $source): array => [
            ...$columns,
            ...$detail,
            'person_id' => $personId,
            'source' => $source,
        ]);

        PersonVerificationDetail::upsert(array_values($rows), ['person_id', 'source']);
    }

    /**
     * Update synchronization person data status.
     *
     * @param  int  $personId
     * @param  bool  $synchronizationStatus
     * @return void
     */
    public function updateSynchronizationStatusById(int $personId, bool $synchronizationStatus): void
    {
        Person::whereId($personId)->update(['is_syncing' => $synchronizationStatus]);
    }
}
