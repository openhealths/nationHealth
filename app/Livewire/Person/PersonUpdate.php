<?php

declare(strict_types=1);

namespace App\Livewire\Person;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Enums\Person\AuthStep;
use App\Enums\Person\Status;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\Person\Traits\InteractsWithAuthenticationMethods;
use App\Livewire\Person\Traits\ManagesConfidantPersonRelationships;
use App\Models\LegalEntity;
use App\Models\Person\Person;
use App\Models\Person\PersonRequest;
use App\Notifications\NhsVerificationNeededNotification;
use App\Repositories\Repository;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Used for updating person by using person request call
 */
class PersonUpdate extends PersonComponent
{
    use InteractsWithAuthenticationMethods;
    use ManagesConfidantPersonRelationships;

    #[Locked]
    public string $uuid;

    /**
     * List of available auth methods.
     *
     * @var array
     */
    public array $authenticationMethods;

    public bool $showAuthMethodModal = false;

    public AuthStep $authStep = AuthStep::INITIAL;

    /**
     * Current phone number.
     *
     * @var string|null
     */
    public ?string $phoneNumber = null;

    /**
     * Confirmation code that need for 'Complete OTP Verification' endpoint
     *
     * @var int
     */
    public string $code = '';

    /**
     * Phone number that person will be used instead of old one.
     *
     * @var string
     */
    public string $newPhoneNumber;

    /**
     * Code for approving phone number.
     *
     * @var string
     */
    public string $verificationCode = '';

    /**
     * ID that needed for approving auth method.
     *
     * @var string
     */
    #[Locked]
    public string $requestId;

    /**
     * UUID of auth method with which we interact.
     *
     * @var string
     */
    public string $selectedAuthMethodUuid;

    /**
     * Selected auth method type.
     *
     * @var string
     */
    public string $selectedAuthMethodType = '';

    /**
     * Alias name.
     *
     * @var string
     */
    public string $alias = '';

    public string $confidantPersonRelationshipRequestId;

    /**
     * Authentication method the confidant person relationship request is confirmed with.
     *
     * @var array
     */
    #[Locked]
    public array $confidantRequestAuthenticationMethod = [];

    public string $confidantPersonId;

    public array $documentsRelationship = [];

    public bool $showSignatureDrawer = false;

    public bool $showAuthDrawer = false;

    public bool $showConfidantPersonDrawer = false;

    public bool $showDeactivateConfidantPersonDrawer = false;

    /**
     * List of confidant person relationship requests for current person.
     *
     * @var array
     */
    public array $confidantPersonRelationshipRequests;

    /**
     * Data for signing confidant person relationship.
     *
     * @var array
     */
    public array $approvedData;

    /**
     * Show a message about success deactivation.
     *
     * @var bool
     */
    public bool $showTerminateModal = false;

    public function mount(LegalEntity $legalEntity, Person $person, ?PersonRequest $personRequest = null): void
    {
        $this->canManageConfidantRelationships = true;
        $this->personId = $person->id;
        $this->uuid = $person->uuid;
        $this->baseMount();

        // Updating a person sends the request straight from the form, it has no leaflet step to answer this on
        $this->form->processDisclosureDataConsent = true;

        $this->form->person = Arr::toCamelCase(
            $person->load([
                'names',
                'addresses',
                'documents',
                'phones',
                'authenticationMethods',
                'confidantPersons.person:id,uuid,gender,no_tax_id,tax_id,unzr,birth_date,birth_country,birth_settlement',
                'confidantPersons.person.names',
                'confidantPersons.documentsRelationship',
                'confidantPersons.person.phones',
                'confidantPersons.person.documents'
            ])->toArray()
        );
        $this->form->person['confidantPersons'] = $this->loadConfidantPersons($person);

        $uaOnlyTypes = config('ehealth.person_documents.document_types_issuing_country_ua_only');

        // Fix cases where the issuing country is not set for document types that require it to be 'UA'
        foreach ($this->form->person['documents'] as &$document) {
            $document['issuingCountry'] ??= \in_array($document['type'], $uaOnlyTypes, true) ? 'UA' : '';
        }

        $this->addresses = Arr::get($this->form->person, 'addresses') ?: $this->addresses;

        if (empty($this->form->person['phones'])) {
            $this->form->person['phones'] = [['type' => null, 'number' => null]];
        }

        if (empty($this->form->person['emergencyContact'])) {
            $this->form->person['emergencyContact']['phones'] = [['type' => null, 'number' => null]];
        }

        // Initialize confidant person relationship requests for all cases
        $this->confidantPersonRelationshipRequests = $this->loadConfidantPersonRelationshipRequests($person);

        $this->loadAuthenticationMethods($person);

        if ($personRequest !== null) {
            $this->continuePersonRequest($personRequest);
        }
    }

    /**
     * Update data for created person.
     *
     * @return void
     */
    public function update(?string $authorizeWith = null): void
    {
        if (Auth::user()->cannot('create', PersonRequest::class)) {
            Session::flash('error', __('patients.policy.update'));

            return;
        }

        // The OTP method carries its own confirmation step, which fills the property in before getting here
        if ($authorizeWith !== null) {
            $this->form->authorizeWith = $authorizeWith;
        }

        $this->form->person['addresses'] = $this->addresses;
        $this->form->person['id'] = $this->uuid;

        try {
            $validated = $this->form->validate($this->form->rulesForUpdate());
            $this->formKey++;
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setAddressAwareErrorBag($exception);
            $this->formKey++;

            return;
        }

        try {
            // update
            $response = EHealth::personRequest()->create($this->withoutSettlementTypes($validated));
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when updating a person request');

            return;
        }

        // save in DB
        try {
            Repository::personRequest()->update(
                removeEmptyKeys($this->withSettlementTypes($response->map($response->validate()))),
                $this->personId
            );
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to update person request');

            return;
        }

        $urgent = $response->getUrgent();
        $this->form->person['id'] = $response->getData()['id'];
        $this->uploadedDocuments = $urgent['documents'] ?? [];
        $this->authenticationMethodCurrent = $urgent['authentication_method_current'] ?? [];
        $this->viewState = 'new';
        $this->showAuthMethodModal = false;

        if ($this->form->needsNhsVerification()) {
            Auth::user()->notify(new NhsVerificationNeededNotification());
        }
    }

    /**
     * Pick the person request up where it was left: a new one waits for the patient's confirmation, an approved one
     * for the signature. The status is read from eHealth first, as the request may have been signed, rejected or
     * cancelled there since it was last stored here.
     *
     * @param  PersonRequest  $personRequest
     * @return void
     */
    private function continuePersonRequest(PersonRequest $personRequest): void
    {
        try {
            $response = EHealth::personRequest()->getById($personRequest->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when getting person request by ID');
            $this->redirectRoute('persons.index', [legalEntity()], navigate: true);

            return;
        }

        $personRequestData = $response->getData();

        try {
            Repository::personRequest()->updateStatusByUuid($personRequestData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to update person request status');

            return;
        }

        $status = Status::from($personRequestData['status']);

        if (!in_array($status, [Status::NEW, Status::APPROVED], true)) {
            Session::flash('error', __('patients.messages.person_request_cannot_be_continued', [
                'status' => $status->label()
            ]));
            $this->redirectRoute('persons.index', [legalEntity()], navigate: true);

            return;
        }

        $urgent = $response->getUrgent();

        $this->form->person['id'] = $personRequest->uuid;
        // eHealth does not return the settlement type, only the addresses stored with the request keep it
        $this->addresses = Arr::toCamelCase($personRequest->addresses->toArray()) ?: $this->addresses;
        $this->uploadedDocuments = $urgent['documents'] ?? [];
        $this->authenticationMethodCurrent = $urgent['authentication_method_current'] ?? [];
        $this->viewState = 'new';

        if ($status === Status::APPROVED) {
            $this->leafletContent = $personRequestData['content'];
            $this->showLeafletModal = true;
        }
    }

    public function render(): View
    {
        return view('livewire.person.person-edit');
    }
}
