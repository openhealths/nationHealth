<?php

declare(strict_types=1);

namespace App\Livewire\Person;

use App\Enums\Person\Status;
use App\Livewire\Person\Traits\SearchesPersons;
use App\Models\LegalEntity;
use App\Models\Person\PersonRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Component;

class PersonIndex extends Component
{
    use SearchesPersons;

    public string $activeFilter = 'all';

    /**
     * Load the active languages and document types for the registry filters.
     */
    public function mount(LegalEntity $legalEntity): void
    {
        $this->getDictionary();
    }

    /**
     * Show registration requests after local patients and before eHealth matches.
     * A matching request alone must not prevent the lookup in eHealth.
     */
    public function searchForPerson(): void
    {
        $results = $this->searchPersons();
        if ($results === null) {
            return;
        }

        $this->patients = [
            ...$results['local'],
            ...$this->matchingRequests($results['filters']),
            ...$results['remote'],
        ];
    }

    /**
     * Restore all sources and statuses so a previous filter cannot hide the next search results.
     */
    public function resetFilters(): void
    {
        $this->reset('activeFilter');
        $this->resetPersonSearch();
    }

    /**
     * Remove the authorized draft from storage and the displayed results. Keep any patient
     * with the same numeric ID.
     */
    public function deleteDraft(int $id): void
    {
        $personRequest = PersonRequest::findOrFail($id);

        if (Auth::user()->cannot('delete', $personRequest)) {
            Session::flash('error', __('patients.policy.delete_draft'));

            return;
        }

        $personRequest->delete();
        $this->patients = collect($this->patients)
            ->reject(static fn(array $patient): bool => $patient['source'] === 'request' && $patient['id'] === $id)
            ->all();

        Session::flash('success', __('patients.messages.draft_deleted'));
    }

    /**
     * Open the requested patient page only after the selected result has a local ID.
     * Stay on the registry page if the import fails.
     */
    public function redirectTo(string $patientId, string $routeName, array $parameters = []): void
    {
        if ($id = $this->resolvePersonId($patientId)) {
            $this->redirectRoute($routeName, [legalEntity(), 'person' => $id, ...$parameters]);
        }
    }

    /**
     * Filter by source or request status before pagination so the page count reflects visible rows.
     */
    public function render(): View
    {
        $patients = collect($this->patients);
        $filtered = match ($this->activeFilter) {
            'all' => $patients,
            'request', 'local', 'ehealth' => $patients->where('source', $this->activeFilter),
            default => $patients->where('status', $this->activeFilter),
        };

        return view('livewire.person.person-index', [
            'paginatedPatients' => $this->paginatePatients($filtered),
        ]);
    }

    /**
     * Include drafts and rejected requests only for new registrations. Updates to existing
     * patients can be continued only when the request is new or approved.
     *
     * @param  array{person: array, names: array, documents: array, phone: ?string}  $filters
     * @return list<array>
     */
    protected function matchingRequests(array $filters): array
    {
        $requests = PersonRequest::with(['phones', 'names', 'documents'])
            ->matchingSearch($filters)
            ->whereIn('status', [Status::DRAFT, Status::NEW, Status::APPROVED, Status::REJECTED])
            ->where(static fn(Builder $query): Builder => $query->whereNull('person_id')
                ->orWhereIn('status', [Status::NEW, Status::APPROVED]))
            ->get(['id', 'status', 'person_id', 'gender', 'birth_country', 'birth_settlement', 'birth_date', 'tax_id'])
            ->toArray();

        return $this->withSource($requests, 'request');
    }
}
