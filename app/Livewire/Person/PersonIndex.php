<?php

declare(strict_types=1);

namespace App\Livewire\Person;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Enums\Person\Status;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\Person\Forms\PersonForm as Form;
use App\Models\LegalEntity;
use App\Models\Person\Person;
use App\Models\Person\PersonRequest;
use App\Repositories\Repository;
use App\Rules\InDictionary;
use App\Rules\PhoneNumber;
use App\Traits\FormTrait;
use Exception;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Validator;

class PersonIndex extends Component
{
    use FormTrait;
    use WithPagination;

    /**
     * List of founded person.
     *
     * @var array
     */
    #[Locked]
    public array $patients = [];

    /**
     * Whether the last search was completed, to tell an empty result apart from no search at all.
     *
     * @var bool
     */
    #[Locked]
    public bool $hasSearched = false;

    public Form $form;

    /**
     * Active filter for patients.
     *
     * @var string
     */
    public string $activeFilter = 'all';

    public bool $showAdditionalParams;

    public array $dictionaryNames = ['DOCUMENT_TYPE', 'LANGUAGE'];

    public function mount(LegalEntity $legalEntity): void
    {
        $this->getDictionary();
    }

    /**
     * Reset all filters to default values.
     *
     * @return void
     */
    public function resetFilters(): void
    {
        $this->activeFilter = 'all';

        // Reset search form fields
        $this->form->language = 'uk';
        $this->form->firstName = '';
        $this->form->lastName = '';
        $this->form->noLastName = false;
        $this->form->birthDate = '';
        $this->form->secondName = '';
        $this->form->taxId = '';
        $this->form->phoneNumber = '';
        $this->form->documentType = '';
        $this->form->documentNumber = '';

        // Clear patients list
        $this->patients = [];
        $this->hasSearched = false;

        // Reset pagination after clearing data
        $this->resetPage();
    }

    /**
     * Get paginated patients with filtering.
     *
     * @return LengthAwarePaginator
     */
    #[Computed]
    public function paginatedPatients(): LengthAwarePaginator
    {
        $collection = collect($this->patients);

        // Filter by active filter
        $collection = match ($this->activeFilter) {
            'all' => $collection,
            'request' => $collection->where('source', 'request'),
            'local' => $collection->where('source', 'local'),
            'ehealth' => $collection->where('source', 'ehealth'),
            default => $collection->where('status', $this->activeFilter),
        };

        return new LengthAwarePaginator(
            $collection->forPage($this->getPage(), config('pagination.per_page')),
            $collection->count(),
            config('pagination.per_page'),
            $this->getPage(),
        );
    }

    /**
     * Search for person with provided filters.
     *
     * @return void
     */
    public function searchForPerson(): void
    {
        if (Auth::user()->cannot('viewAny', Person::class)) {
            Session::flash('error', __('patients.policy.view_any'));

            return;
        }

        // Results of the previous search must not stay on screen if this one fails
        $this->patients = [];
        $this->hasSearched = false;
        $this->resetPage();

        try {
            $validated = $this->form->validate($this->form->rulesForSearch());
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        // Prepare filters for local DB search
        $validated['birthDate'] = convertToYmd($validated['birthDate']);
        $phoneNumber = data_get($validated, 'phoneNumber');
        $filters = Arr::except(removeEmptyKeys(Arr::toSnakeCase($validated)), ['phone_number']);
        $nameFilters = Arr::only($filters, ['language', 'first_name', 'last_name', 'second_name', 'no_last_name']);
        $documentFilters = Arr::whereNotNull([
            'type' => $filters['document_type'] ?? null,
            'number' => $filters['document_number'] ?? null,
        ]);
        $filters = Arr::except(
            $filters,
            ['language', 'first_name', 'last_name', 'second_name', 'no_last_name', 'document_type', 'document_number'],
        );

        // Search for persons in our DB
        $persons = Person::with(['phones', 'names', 'documents'])
            ->where($filters)
            ->forNameFilters($nameFilters)
            ->forDocumentFilters($documentFilters)
            ->when($phoneNumber, static function ($query) use ($phoneNumber) {
                $query->whereHas('phones', static function (Builder $query) use ($phoneNumber) {
                    $query->whereNumber($phoneNumber);
                });
            })
            ->get([
                'id',
                'uuid',
                'gender',
                'birth_country',
                'birth_settlement',
                'birth_date',
                'tax_id',
                'verification_status',
            ])
            ->toArray();

        $persons = $this->setPersonSource($persons, 'local');

        // Search for person_requests
        $personRequests = PersonRequest::with(['phones', 'names', 'documents'])
            ->where($filters)
            ->whereIn('status', [Status::DRAFT, Status::NEW, Status::APPROVED, Status::REJECTED])
            // A change of a person's data can be continued only while it is new or approved, unlike a registration
            ->where(static fn(Builder $query): Builder => $query->whereNull('person_id')
                ->orWhereIn('status', [Status::NEW, Status::APPROVED]))
            ->forNameFilters($nameFilters)
            ->forDocumentFilters($documentFilters)
            ->when($phoneNumber, static function ($query) use ($phoneNumber) {
                $query->whereHas('phones', static function (Builder $query) use ($phoneNumber) {
                    $query->whereNumber($phoneNumber);
                });
            })
            ->get([
                'id',
                'status',
                'person_id',
                'gender',
                'birth_country',
                'birth_settlement',
                'birth_date',
                'tax_id',
            ])
            ->toArray();

        $personRequests = $this->setPersonSource($personRequests, 'request');

        // If found in our DB, show that result
        if (!empty($persons)) {
            $this->patients = array_merge($persons, $personRequests);
        } else {
            // Otherwise search in eHealth
            $buildSearchRequest = removeEmptyKeys($validated);
            try {
                $validatedEhealth = $this->filterByAdditionalParams(
                    EHealth::person()->searchForPersonByParams($buildSearchRequest)->validate(),
                    $validated,
                );
                $validatedEhealth = $this->setPersonSource($validatedEhealth, 'ehealth');
            } catch (EHealthException|EHealthConnectionException $exception) {
                $exception->handle('Error while searching for a person');

                return;
            }

            $this->patients = array_merge($personRequests, Arr::toCamelCase($validatedEhealth));
        }

        $this->hasSearched = true;
    }

    /**
     * Delete person request.
     *
     * @param  int  $id
     * @return void
     */
    public function deleteDraft(int $id): void
    {
        $personRequest = PersonRequest::findOrFail($id);

        if (Auth::user()->cannot('delete', $personRequest)) {
            Session::flash('error', __('patients.policy.delete_draft'));

            return;
        }

        $personRequest->delete();

        // Update list
        $this->patients = collect($this->patients)
            ->reject(static fn(array $patient): bool => $patient['source'] === 'request' && $patient['id'] === $id)
            ->all();

        Session::flash('success', __('patients.messages.draft_deleted'));
    }

    /**
     * Stores patient data in the DB and redirects to route by name.
     *
     * @param  string  $patientId
     * @param  string  $routeName
     * @param  array  $parameters  Extra route parameters, e.g. the query string
     * @return void
     */
    public function redirectTo(string $patientId, string $routeName, array $parameters = []): void
    {
        if (Str::isUuid($patientId)) {
            // IF UUID is valid, then find for it in DB
            $patientData = collect($this->patients)->firstWhere('id', $patientId);
            $person = Person::firstWhere('uuid', $patientId);

            // Crete person in DB if not exist.
            if (!$person) {
                $patientData['uuid'] = $patientData['id'];
                unset($patientData['id'], $patientData['status']);

                $person = $this->storeNewPerson($patientData);

                // If validation failed, don't redirect.
                if (!$person) {
                    return;
                }
            } elseif ($patientData) {
                Repository::person()->fillMissingSearchData($person, Arr::toSnakeCase($patientData));
            }

            $this->redirectRoute($routeName, [legalEntity(), 'person' => $person->id, ...$parameters]);
        } else {
            $this->redirectRoute($routeName, [legalEntity(), 'person' => $patientId, ...$parameters]);
        }
    }

    /**
     * Store new person from eHealth in DB.
     *
     * @param  array  $patientData
     * @return Person|null
     */
    private function storeNewPerson(array $patientData): ?Person
    {
        // Validate incoming data
        $validator = Validator::make($patientData, [
            'uuid' => ['required', 'uuid'],
            'names' => ['required', 'array', 'min:1'],
            'names.*.language' => ['required', 'string', 'max:255'],
            'names.*.firstName' => ['required', 'string', 'max:255'],
            'names.*.lastName' => ['nullable', 'string', 'max:255'],
            'names.*.secondName' => ['nullable', 'string', 'max:255'],
            'names.*.noLastName' => ['sometimes', 'boolean'],
            // Left out of the search response when it differs from the searched one
            'birthDate' => ['nullable', 'date'],
            'birthCountry' => ['required', 'string', 'max:255'],
            'birthSettlement' => ['required', 'string', 'max:255'],
            'gender' => ['required', new InDictionary('GENDER')],
            'taxId' => ['nullable', 'string', 'size:10', Rule::unique('persons', 'tax_id')],
        ]);

        $phoneValidator = Validator::make($patientData['phones'] ?? [], [
            '*.type' => ['required', 'string', new InDictionary('PHONE_TYPE')],
            '*.number' => ['required', 'string', new PhoneNumber()],
        ], [], [
            '*.type' => __('forms.phone_type'),
            '*.number' => __('forms.phone_number'),
        ]);

        if ($validator->fails() || $phoneValidator->fails()) {
            Session::flash('error', __('patients.messages.incorrect_patient_data', [
                'errors' => implode(' ', [...$validator->errors()->all(), ...$phoneValidator->errors()->all()]),
            ]));

            return null;
        }

        $validated = $validator->validated();
        $validatedPhones = $phoneValidator->validated();

        try {
            $person = Person::firstOrCreate(
                ['uuid' => $validated['uuid']],
                Arr::toSnakeCase(Arr::except($validated, ['names'])),
            );

            if ($person->wasRecentlyCreated) {
                $person->names()->createMany(Arr::toSnakeCase($validated['names']));
            }

            if (!empty($validatedPhones)) {
                $person->phones()->createMany($validatedPhones);
            }

            return $person;
        } catch (Exception $exception) {
            $this->handleDatabaseErrors($exception, 'Error while creating new person');

            return null;
        }
    }

    /**
     * Keep only the persons matching every additional search parameter the user entered, since the search response
     * also contains persons matched by the mandatory parameters alone.
     *
     * @param  array  $persons
     * @param  array  $searchParams
     * @return array
     */
    private function filterByAdditionalParams(array $persons, array $searchParams): array
    {
        $documentType = $searchParams['documentType'] ?? null;
        $language = $searchParams['language'];

        return collect($persons)
            ->when(
                $searchParams['taxId'] ?? null,
                static fn(Collection $persons, string $taxId): Collection => $persons->where('tax_id', $taxId),
            )
            ->when(
                $searchParams['phoneNumber'] ?? null,
                static fn(Collection $persons, string $phoneNumber): Collection => $persons->filter(
                    static fn(array $person): bool => collect($person['phones'] ?? [])->contains('number', $phoneNumber),
                ),
            )
            ->when(
                $searchParams['documentNumber'] ?? null,
                static fn(Collection $persons, string $documentNumber): Collection => $persons->filter(
                    static fn(array $person): bool => collect($person['documents'] ?? [])->contains(
                        static fn(array $document): bool => $document['type'] === $documentType
                            && mb_strtolower($document['number']) === mb_strtolower($documentNumber),
                    ),
                ),
            )
            ->when(
                $searchParams['secondName'] ?? null,
                static fn(Collection $persons, string $secondName): Collection => $persons->filter(
                    static fn(array $person): bool => collect($person['names'])->contains(
                        static fn(array $name): bool => $name['language'] === $language
                            && mb_strtolower($name['second_name'] ?? '') === mb_strtolower($secondName),
                    ),
                ),
            )
            ->values()
            ->all();
    }

    /**
     * Add the source where patients were founded.
     *
     * @param  array  $persons
     * @param  string  $source
     * @return array
     */
    private function setPersonSource(array $persons, string $source): array
    {
        return array_map(static function ($patient) use ($source) {
            $patient['source'] = $source;

            return $patient;
        }, $persons);
    }

    public function render(): View
    {
        return view('livewire.person.person-index', [
            'paginatedPatients' => $this->paginatedPatients,
            'activeFilter' => $this->activeFilter,
        ]);
    }
}
