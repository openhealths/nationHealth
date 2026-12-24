<?php

declare(strict_types=1);

namespace App\Livewire\Person;

use App\Core\Arr;
use App\Enums\Person\Status;
use App\Models\LegalEntity;
use App\Models\Person\PersonRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;

/**
 * Used for editing draft
 */
class PersonRequestEdit extends PersonComponent
{
    public function mount(LegalEntity $legalEntity, PersonRequest $personRequest): void
    {
        $this->baseMount();

        $this->personId = $personRequest->id;
        $this->isIncapacitated = PersonRequest::whereId($this->personId)->whereHas('confidantPersons')->exists();

        if ($this->isIncapacitated) {
            $confidant = $personRequest->confidantPersons->first()->person->load(['names', 'phones']);

            // Shaped like a person search result, which names the person by their eHealth ID
            $this->selectedConfidantPersonId = $confidant->uuid;
            $this->confidantPerson = [
                [...Arr::toCamelCase(Arr::except($confidant->toArray(), ['id', 'uuid'])), 'id' => $confidant->uuid],
            ];
        }

        $this->form->person = Arr::toCamelCase(
            $personRequest->load([
                'names',
                'addresses',
                'documents',
                'phones',
                'authenticationMethods',
                'confidantPersons.documentsRelationship',
            ])->toArray(),
        );

        $this->addresses = $this->form->person['addresses'] ?: $this->addresses;

        if (empty($this->form->person['phones'])) {
            $this->form->person['phones'] = [['type' => null, 'number' => null]];
        }

        if (empty($this->form->person['authenticationMethods'])) {
            $this->form->person['authenticationMethods'] = [['type' => null]];
        }

        if ($this->form->person['confidantPersons']) {
            // Get the confidant person relationship data (contains documentsRelationship)
            $confidantPersonRelation = $this->form->person['confidantPersons'][0];
            $this->form->person['confidantPerson'] = $confidantPersonRelation;
            unset($this->form->person['confidantPersons']);

            // Get the actual person data and merge it with relationship data
            $personData = $personRequest->confidantPersons->first()->person->load('phones', 'documents')->toArray();

            // Merge person data into newConfidantPerson for the blade template
            $this->newConfidantPerson = array_merge($personData, [
                'personId' => $personData['uuid'],
                'documentsRelationship' => $confidantPersonRelation['documentsRelationship'] ?? [],
            ]);

            $this->form->person['confidantPerson']['personId'] = $personData['uuid'];
        } else {
            $this->form->person['confidantPerson']['documentsRelationship'] = [];
            $this->newConfidantPerson = ['documentsRelationship' => []];
        }

        // A request already sent to eHealth is continued, so that another user can confirm or sign it
        if (in_array($personRequest->status, [Status::NEW, Status::APPROVED], true)) {
            $this->continuePersonRequest($personRequest);
        }
    }

    /**
     * Send the corrected person request, unless it was signed after the page had been opened.
     *
     * @return void
     */
    public function create(): void
    {
        if ($this->deniesEditing()) {
            return;
        }

        parent::create();
    }

    /**
     * Store the corrected person request as a draft, unless it was signed after the page had been opened.
     *
     * @return void
     */
    public function createLocally(): void
    {
        if ($this->deniesEditing()) {
            return;
        }

        parent::createLocally();
    }

    public function render(): View
    {
        return view('livewire.person.person-edit');
    }

    /**
     * Tell the user when the person request can no longer be changed.
     *
     * @return bool
     */
    protected function deniesEditing(): bool
    {
        if (Auth::user()->cannot('edit', PersonRequest::findOrFail($this->personId))) {
            Session::flash('error', __('patients.policy.edit_request'));

            return true;
        }

        return false;
    }
}
