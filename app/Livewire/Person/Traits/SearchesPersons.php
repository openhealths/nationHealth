<?php

declare(strict_types=1);

namespace App\Livewire\Person\Traits;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\Person\Forms\PersonSearchForm;
use App\Models\Person\Person;
use App\Repositories\Repository;
use App\Traits\FormTrait;
use Exception;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;

trait SearchesPersons
{
    use FormTrait;
    use WithPagination;

    public PersonSearchForm $form;
    public bool $showAdditionalParams = false;
    public array $dictionaryNames = ['DOCUMENT_TYPE', 'LANGUAGE'];

    #[Locked]
    public array $patients = [];

    #[Locked]
    public bool $hasSearched = false;

    /**
     * Search locally first. Query eHealth only when no eligible patient matches.
     * Return the local filters so the registry can also find registration requests.
     * A denied or failed search returns null. A successful search can return two empty lists.
     *
     * @return array{filters: array, local: list<array>, remote: list<array>}|null
     */
    protected function searchPersons(bool $registeredOnly = false): ?array
    {
        // A failed search must not leave previous results available for selection.
        $this->reset('patients', 'hasSearched');
        $this->resetPage();

        if (Auth::user()->cannot('viewAny', Person::class)) {
            Session::flash('error', __('patients.policy.view_any'));

            return null;
        }

        try {
            $parameters = $this->form->searchParameters();
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return null;
        }

        $filters = $this->form->localFilters($parameters);
        $local = Repository::person()->search($filters, $registeredOnly);
        $remote = [];

        if (!$local) {
            try {
                $results = EHealth::person()->searchForPersonByParams($parameters)->validate();
            } catch (EHealthException|EHealthConnectionException $exception) {
                $exception->handle('Error while searching for a person');

                return null;
            }

            $remote = Arr::toCamelCase($this->form->filterByAdditionalParams($results, $parameters));
        }

        $this->hasSearched = true;

        return [
            'filters' => $filters,
            'local' => $this->withSource($local, 'local'),
            'remote' => $this->withSource($remote, 'ehealth'),
        ];
    }

    /**
     * Clear the fields, errors and results so an earlier match can no longer be selected.
     * The registry resets its own source and status filter separately.
     */
    protected function resetPersonSearch(): void
    {
        $this->reset('patients', 'hasSearched', 'showAdditionalParams');
        $this->form->reset();
        $this->resetValidation();
        $this->resetPage();
    }

    /**
     * Page through the filtered results without repeating the search on each page change.
     *
     * @param  Collection<int, array>  $patients
     * @return LengthAwarePaginator<int, array>
     */
    protected function paginatePatients(Collection $patients): LengthAwarePaginator
    {
        $perPage = max(1, (int) (config('pagination.per_page') ?: 10));
        $page = $this->getPage();

        return new LengthAwarePaginator($patients->forPage($page, $perPage), $patients->count(), $perPage, $page);
    }

    /**
     * Tag each row before merging results. A patient and a registration request can share a numeric ID.
     *
     * @param  list<array>  $patients
     * @param  'local'|'request'|'ehealth'  $source
     * @return list<array>
     */
    protected function withSource(array $patients, string $source): array
    {
        return array_map(static fn(array $patient): array => [...$patient, 'source' => $source], $patients);
    }

    /**
     * Resolve a selection against the locked results after checking current search permission.
     * Reject stale or request-only IDs with a 404. Import only the selected eHealth match.
     *
     * @param  string  $patientId  A local patient ID or an eHealth UUID.
     * @return int|null Local patient ID, or null if the import failed and an error was shown.
     */
    protected function resolvePersonId(string $patientId): ?int
    {
        $this->authorize('viewAny', Person::class);
        $result = collect($this->patients)
            ->whereInStrict('source', ['local', 'ehealth'])
            ->first(static fn(array $row): bool => (string) $row['id'] === $patientId);
        abort_unless($result, 404);

        if ($result['source'] === 'local') {
            return (int) $result['id'];
        }

        try {
            return Repository::person()->saveSearchResult(Arr::toSnakeCase($result))->id;
        } catch (ValidationException $exception) {
            Session::flash('error', __('patients.messages.incorrect_patient_data', [
                'errors' => implode(' ', $exception->validator->errors()->all()),
            ]));
        } catch (Exception $exception) {
            $this->handleDatabaseErrors($exception, 'Error while saving a person search result');
        }

        return null;
    }
}
