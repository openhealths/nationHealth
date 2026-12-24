<?php

declare(strict_types=1);

namespace App\Livewire\Person\Traits;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\Person\Person;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

trait SearchesConfidantPerson
{
    /**
     * Search the registry for the person who is to become the confidant person, by the filled in search fields.
     *
     * @return bool Whether the search was carried out, so that only its own results are shown
     */
    public function searchForPerson(): bool
    {
        if (Auth::user()->cannot('viewAny', Person::class)) {
            Session::flash('error', __('patients.policy.view_any'));

            return false;
        }

        try {
            $validated = $this->form->validate($this->form->rulesForSearch());
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return false;
        }

        try {
            $this->confidantPerson = array_map(
                static fn(array $person): array => [...$person, 'birthDate' => convertToAppDateFormat($person['birthDate'] ?? null)],
                Arr::toCamelCase(EHealth::person()->searchForPersonByParams($validated)->validate()),
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when searching for person');

            return false;
        }

        return true;
    }

    /**
     * Check the person chosen from the search results and show them as the confidant person once accepted.
     *
     * @param  string  $personId
     * @param  bool  $requiresVerification
     * @return array|null The chosen person's data, or null when they are not among the results or are rejected
     */
    protected function chooseFromSearchResults(string $personId, bool $requiresVerification): ?array
    {
        // Drop whatever the previously inspected person left behind, so that a rejection or a failed
        // eligibility check never shows next to the person the user is looking at now
        $this->invalidPersonId = null;
        $this->invalidPersonReason = null;
        $this->selectedConfidantPersonId = null;
        $this->newConfidantPerson = ['documentsRelationship' => $this->newConfidantPerson['documentsRelationship'] ?? []];

        // The checks rely on the person's data as the registry returned it, not as the browser sends it
        $personData = collect($this->confidantPerson)->firstWhere('id', $personId);

        if ($personData === null) {
            return null;
        }

        try {
            $this->invalidPersonReason = $this->form->confidantRejectionReason($personData, $requiresVerification);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when checking the chosen person as a confidant');

            return null;
        }

        if ($this->invalidPersonReason !== null) {
            $this->invalidPersonId = $personData['id'];

            return null;
        }

        $this->selectedConfidantPersonId = $personData['id'];

        $person = Person::whereUuid($personData['id'])->with(['documents', 'phones'])->first();
        $personData['documents'] = $person?->documents->toArray() ?? [];
        $personData['phones'] = $person?->phones->toArray() ?? [];
        // The documents confirm the representation itself, so choosing another person keeps those already entered
        $this->newConfidantPerson = [
            ...$personData,
            'documentsRelationship' => $this->newConfidantPerson['documentsRelationship'] ?? [],
        ];

        return $personData;
    }
}
