<?php

declare(strict_types=1);

namespace App\Livewire\Person;

use App\Livewire\Person\Traits\SearchesPersons;
use App\Models\LegalEntity;
use App\Models\Person\Person;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class PersonPicker extends Component
{
    use SearchesPersons;

    /**
     * Load the active languages and document types when the search drawer opens.
     */
    public function mount(LegalEntity $legalEntity): void
    {
        $this->getDictionary();
    }

    /**
     * Offer only registered patients. A registration request cannot identify a mother or caregiver.
     */
    public function searchForPerson(): void
    {
        $results = $this->searchPersons(registeredOnly: true);
        if ($results !== null) {
            $this->patients = [...$results['local'], ...$results['remote']];
        }
    }

    /**
     * Start a fresh search inside the drawer without resetting the parent form.
     */
    public function resetFilters(): void
    {
        $this->resetPersonSearch();
    }

    /**
     * Send the local patient ID to the parent form through the person-selected event.
     * A failed import leaves the drawer open so the user can choose again.
     */
    public function select(string $id): void
    {
        if ($personId = $this->resolvePersonId($id)) {
            $this->dispatch('person-selected', id: $personId);
        }
    }

    /**
     * Discard results if the user lost permission while the drawer was open.
     */
    public function render(): View
    {
        if (Auth::user()->cannot('viewAny', Person::class)) {
            $this->reset('patients', 'hasSearched');
        }

        return view('livewire.person.person-picker', ['results' => $this->paginatePatients(collect($this->patients))]);
    }
}
