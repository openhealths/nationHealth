<?php

declare(strict_types=1);

namespace App\Livewire\Person\Records;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Enums\Person\ApprovalStatus;
use App\Enums\Person\AuthenticationMethod;
use App\Enums\Person\AuthStep;
use App\Enums\Status;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\MedicalEvents\ApprovalVerificationException;
use App\Livewire\Person\Forms\PersonForm as Form;
use App\Livewire\Person\Traits\InteractsWithAuthenticationMethods;
use App\Livewire\Person\Traits\InteractsWithEmergencyContact;
use App\Livewire\Person\Traits\InteractsWithMergedPersons;
use App\Livewire\Person\Traits\ManagesConfidantPersonRelationships;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\Person\Person;
use App\Models\Relations\ConfidantPerson;
use App\Repositories\MedicalEvents\Repository as MERepository;
use App\Repositories\Repository;
use App\Traits\FormTrait;
use App\Traits\HasApproval;
use Auth;
use DB;
use Exception;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;
use Throwable;

class PersonalData extends BasePatientComponent
{
    use FormTrait;
    use HasApproval;
    use InteractsWithAuthenticationMethods;
    use InteractsWithEmergencyContact;
    use InteractsWithMergedPersons;
    use ManagesConfidantPersonRelationships;
    use WithFileUploads;

    public Form $form;

    public string $firstName;

    public string $lastName;

    public array $phones = [];

    public bool $isSyncing = false;

    public bool $canManageConfidantRelationships = true;

    public bool $isIncapacitated = false;

    /**
     * Persons the search for a confidant person found. A person is checked and chosen by what the registry returned,
     * so the list cannot be changed in the browser.
     *
     * @var array
     */
    #[Locked]
    public array $confidantPerson = [];

    /**
     * ID of the chosen confidant person, set only once the person passed the checks.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $selectedConfidantPersonId = null;

    public ?string $invalidPersonId = null;

    /**
     * Why the person found by the search may not be chosen as a legal representative.
     *
     * @var string|null
     */
    public ?string $invalidPersonReason = null;

    public array $newConfidantPerson = ['documentsRelationship' => []];

    /**
     * List of patient authentication methods.
     *
     * @var array
     */
    public array $authenticationMethods = [];

    public bool $showAuthMethodModal = false;

    public AuthStep $authStep = AuthStep::INITIAL;

    public ?string $phoneNumber = null;

    public string $code = '';

    public string $newPhoneNumber = '';

    public string $verificationCode = '';

    public string $requestId = '';

    public string $selectedAuthMethodUuid;

    public string $selectedAuthMethodType = '';

    public string $alias = '';

    public string $confidantPersonId;

    #[Locked]
    public string $confidantPersonRelationshipRequestId;

    public array $documentsRelationship = [];

    public bool $showSignatureDrawer = false;

    public bool $showAuthDrawer = false;

    public bool $showConfidantPersonDrawer = false;

    public bool $showDeactivateConfidantPersonDrawer = false;

    public array $confidantPersonRelationshipRequests = [];

    public bool $showTerminateModal = false;

    public bool $showSignatureModal = false;

    public bool $showAdditionalParams = false;

    #[Locked]
    public array $uploadedDocuments = [];

    #[Locked]
    public array $confidantRequestAuthenticationMethod = [];

    public array $uploadedFiles = [];

    public array $dictionaryNames = [
        'DOCUMENT_TYPE',
        'DOCUMENT_RELATIONSHIP_TYPE',
        'DOCUMENT_RELATIONSHIP_RECORD_TYPE',
        'GENDER',
        'LANGUAGE',
        'PERSONS_RELATIONSHIP_VERIFICATION_REASONS',
        'PERSONS_RELATIONSHIP_VERIFICATION_STATUSES',
        'PHONE_TYPE',
        'SETTLEMENT_TYPE',
        'STREET_TYPE',
    ];

    public bool $showConfirmationUpdateModal = false;

    /**
     * Status of sync person data with eHealth.
     * {true}: when we get person data from eHealth and update local person data,
     * {false}: when we didn't do it yet or sync isn't needed.
     *
     * @var array
     */
    public array $forbiddenGroups = [];

    /**
     * Whether the documents of the patient prove their own legal capacity, kept apart from the documents themselves
     * since those are not sent to a user who may not view the passport data.
     *
     * @var bool
     */
    #[Locked]
    public bool $holdsLegalCapacityDocument = false;

    /**
     * Whether the user may see the personal data of the patient stored locally.
     *
     * @return bool
     */
    #[Computed]
    public function canViewPersonalData(): bool
    {
        return Auth::user()->can('viewPersonalData', $this->patient());
    }

    protected function initializeComponent(): void
    {
        $this->forbiddenGroups = dictionary()->forbiddenGroups()->toArray();
        $this->getDictionary();

        // The patient and its names are already read by the parent, only the rest of the card is missing
        $patient = $this->patient()->load([
            'documents',
            'authenticationMethods',
            'confidantPersons.person.names',
            'confidantPersons.person.documents',
            'confidantPersons.person.phones',
            'confidantPersons.documentsRelationship',
            ...($this->canViewPersonalData ? ['addresses', 'phones'] : []),
        ]);

        $this->firstName = $patient->primaryName?->firstName ?? '';
        $this->lastName = $patient->primaryName?->lastName ?? '';
        $this->form->person = Arr::toCamelCase($patient->toArray());
        $this->form->person['confidantPersons'] = Auth::user()->can('view', ConfidantPerson::class)
            ? $this->loadConfidantPersons($patient)
            : [];
        $this->holdsLegalCapacityDocument = $this->form->hasLegalCapacityDocument();

        // Everything in the form reaches the browser, so hiding the sections alone would not keep the data from it
        if ($this->canViewPersonalData) {
            $this->phones = $patient->phones->toArray();
        } else {
            $this->form->person = Arr::only($this->form->person, [
                'names',
                'birthDate',
                'birthCountry',
                'birthSettlement',
                'gender',
                'confidantPersons',
            ]);
        }

        $this->confidantPersonRelationshipRequests = $this->loadConfidantPersonRelationshipRequests($patient);
        $this->form->uploadedDocuments = [];
        $this->loadAuthenticationMethods($patient);

        // Anyone who may open the summary finds the merged persons there
        if (Auth::user()->cannot('view', Person::class)) {
            $this->loadMergedPersons();
        }

        if (($this->isSyncing = $patient->isSyncing)) {
            $existingApproval = Approval::getByModel($patient)
                ->whereNot('status', Status::EXPIRED->value)
                ->where('is_verified', true)
                ->whereNotNull('uuid')
                ->first();

            if ($existingApproval && !$existingApproval->isAlive($patient)->exists()) {
                $existingApproval->update(['status' => Status::EXPIRED->value]);

                $patient->isSyncing = false;
                $patient->save();

                $this->isSyncing = false;
            }
        }
    }

    /**
     * Whether the documents of the patient prove their own legal capacity.
     *
     * @return bool
     */
    public function hasLegalCapacityDocument(): bool
    {
        return $this->holdsLegalCapacityDocument;
    }

    /**
     * Initiate or resume the person data synchronisation flow with eHealth.
     *
     * Reuses an unexpired approval for this patient and the current doctor:
     * - Active and verified → proceeds immediately to {@see syncPersonDataAfterGetApproval()}.
     * - Awaiting verification → re-opens confirmation and re-sends the OTP if its window has closed.
     * - Creation still pending without a UUID → waits without sending another request.
     *
     * When no suitable approval exists, a new approval is created using the best available authentication method
     * (OTP → THIRD_PERSON → OFFLINE). On success, {@see $isSyncing} is set to `true`,
     * persisted, and the confirmation modal is opened so the user can enter the OTP.
     *
     * @return void
     */
    public function syncPersonDataFromEHealth(): void
    {
        if (Auth::user()->cannot('syncPersonData', Person::class)) {
            Session::flash('error', __('patients.policy.personal_data_update'));

            return;
        }

        $person = Person::find($this->personId);

        // If there is a active verified approval for this person, proceed immediately.
        if (MERepository::approval()->hasVerifiedPersonApproval($person, Auth::user(), legalEntity())) {
            $this->syncPersonDataAfterGetApproval();

            return;
        }

        if (Auth::user()->cannot('create', Approval::class)) {
            Session::flash('error', __('patients.policy.approval'));

            return;
        }

        try {
            // A combined token's scopes do not make every employee eligible to create an approval.
            $employee = Repository::employee()->forApproval(Auth::user(), legalEntity());
        } catch (ApprovalVerificationException $exception) {
            Session::flash('error', $exception->getMessage());

            return;
        }

        $existingApprovals = Approval::getByModel($person)
            ->whereHas('grantedTo', fn($query) => $query->whereValue($employee?->uuid))
            ->whereNotNull('uuid')
            ->whereFuture('expires_at');

        // Resume confirmation of the latest unverified approval instead of creating a duplicate.
        $pendingApproval = $existingApprovals
            ->whereIn('status', [ApprovalStatus::PENDING->value, ApprovalStatus::NEW->value, ApprovalStatus::ACTIVE->value, ApprovalStatus::APPROVED->value])
            ->where('is_verified', false)
            ->latest('id')
            ->first();

        if ($pendingApproval) {
            if (!MERepository::approval()->isSmsCodeAlive($pendingApproval)) {
                $this->resendApprovalSms($pendingApproval);
            }

            $this->showConfirmationUpdateModal = true;

            return;
        }

        // The lookup above excludes approvals that have not received a UUID from eHealth yet.
        // Wait for background creation to finish to avoid duplicate approval requests, jobs, and SMS codes.
        if (MERepository::approval()->hasPendingCreation($person, $employee?->uuid)) {
            Session::flash('info', __('patients.errors.approval_creation_pending'));
            $this->showConfirmationUpdateModal = false;

            return;
        }

        if (empty($this->authenticationMethods)) {
            try {
                $authenticationMethods = EHealth::person()->getAuthMethods($person->uuid)->validate();

                Repository::authenticationMethod()->sync($person, $authenticationMethods);
                $this->loadAuthenticationMethods($person->fresh());
            } catch (EHealthException|EHealthConnectionException $exception) {
                $exception->handle(__('patients.errors.person_auth_methods_sync_error'));

                return;
            }
        }

        $authorizeWith = collect($this->authenticationMethods)->firstWhere('type', AuthenticationMethod::OTP->value)
            ?? collect($this->authenticationMethods)->firstWhere('type', AuthenticationMethod::THIRD_PERSON->value)
            ?? collect($this->authenticationMethods)->firstWhere('type', AuthenticationMethod::OFFLINE->value) ?? null;

        if (!$authorizeWith) {
            Session::flash('error', __('patients.errors.authMethod.not_found'));

            return;
        }

        if ($authorizeWith['type'] === AuthenticationMethod::OFFLINE->value) {
            Session::flash('error', __('patients.errors.authMethod.personal_data_requires_otp'));

            return;
        }

        $payloadData = [
            'granted_to' => ['value' => $employee->uuid, 'type' => ['coding' => [['code' => 'employee']]]],
            'created_by' => ['value' => $employee->uuid, 'type' => ['coding' => [['code' => 'employee']]]],
            'person' => ['value' => $this->uuid, 'type' => ['coding' => [['code' => 'person']]]],
            'authorize_with' => $authorizeWith,
        ];

        Session::forget('error');

        try {
            $this->createApproval($person, $payloadData);
        } catch (Throwable $error) {
            Session::flash('error', __('patients.errors.approval_creation_failed') . ': ' . Session::get('error', __('messages.database_error')));

            Log::error('Approval creation failed', [
                'person_uuid' => $person->uuid,
                'employee_uuid' => $employee->uuid,
                'payload_data' => $payloadData,
                'error' => $error->getMessage(),
            ]);

            return;
        }

        $this->isSyncing = true;

        Repository::person()->updateSynchronizationStatusById($this->personId, $this->isSyncing);

        $this->showConfirmationUpdateModal = true;
    }

    /**
     * Resend the SMS verification code for the current person's data update approval.
     *
     * Resolves the {@see Person} model for the current component by {@see $personId} and
     * delegates to {@see HasApproval::resendApprovalSms()}, which looks up the most recent
     * approval awaiting confirmation and re-sends the OTP via eHealth.
     *
     * @return void
     */
    public function resendApprovalSmsCode(): void
    {
        $person = Person::find($this->personId);

        $this->resendApprovalSms($person);
    }

    /**
     * Validate the SMS verification code and approve the personal data update request.
     *
     * Closes the confirmation modal, validates the submitted verification code via
     * {@see Form::rulesForApprove()}, then calls {@see HasApproval::verifyApproval()} to
     * confirm the approval with eHealth.
     *
     * On success, proceeds to sync the person's data via {@see syncPersonDataAfterGetApproval()};
     * on failure, flashes an error message.
     *
     * @return void
     */
    public function approvePersonalDataUpdate(): void
    {
        $this->showConfirmationUpdateModal = false;
        Session::forget('error');

        try {
            $validated = $this->form->validate($this->form->rulesForApprove());
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());

            return;
        }

        $person = Person::find($this->personId);

        if ($this->verifyApproval($person, $validated['verificationCode'])) {
            $this->syncPersonDataAfterGetApproval();
        } elseif (!Session::has('error')) {
            Session::flash('error', __('patients.errors.approval_verification_failed'));
        }
    }

    /**
     * Upload the scanned copies eHealth asked for and report whether every one of them reached the storage.
     *
     * @return bool
     */
    protected function uploadDocuments(): bool
    {
        if (count($this->form->uploadedDocuments) !== count($this->uploadedDocuments)) {
            Session::flash('error', __('patients.messages.upload_all_files'));

            return false;
        }

        // Results of an earlier upload, possibly for another request, must not decide this one
        $this->uploadedFiles = [];

        foreach ($this->form->uploadedDocuments as $key => $document) {
            try {
                $mimeType = $document->getMimeType();
                $response = Http::withHeaders(['Content-Type' => $mimeType])
                    ->withBody(file_get_contents($document->getRealPath()), $mimeType)
                    ->put(trim($this->uploadedDocuments[$key]['url']));

                $this->uploadedFiles[$key] = $response->successful();
            } catch (Throwable) {
                $this->uploadedFiles[$key] = false;
            }
        }

        if (in_array(false, $this->uploadedFiles, true)) {
            Session::flash('error', __('messages.database_error'));

            return false;
        }

        return true;
    }

    /**
     * Sync person data from eHealth after a successful approval.
     *
     * Fetches the patient's personal data from eHealth using the current person UUID,
     * persists it locally via a database transaction, resets the syncing flag, and
     * re-initializes the component via {@see initializeComponent()} so that all public
     * properties (name, phones, authentication methods, etc.) reflect the updated data
     * and the component re-renders.
     *
     * Aborts early if the authenticated user lacks the {@see \App\Policies\PersonPolicy::syncPersonData()}
     * permission, if the eHealth request fails, or if the database transaction throws an exception.
     *
     * @return void
     */
    protected function syncPersonDataAfterGetApproval(): void
    {
        if (Auth::user()->cannot('syncPersonData', Person::class)) {
            Session::flash('error', __('patients.policy.personal_data_update'));

            return;
        }

        try {
            $response = EHealth::person()->getPersonalData($this->uuid);

            $validated = $response->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle(__('Error occurred while trying to get person data: ' . $this->uuid));

            return;
        }

        try {
            $confidantValidated = EHealth::person()->getConfidantPersonRelationships($this->uuid)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle(__('Error occurred while trying to get person data: ' . $this->uuid));

            return;
        }

        $personalData = Arr::except($validated, ['preferred_way_communication', 'confidant_person']);

        try {
            DB::transaction(function () use ($personalData, $confidantValidated) {
                Repository::person()->sync($personalData, $this->uuid);
                Repository::confidantPerson()->sync($confidantValidated, $this->patient());
            });
        } catch (Exception $exception) {
            $this->handleDatabaseErrors($exception, __('Error occurred while trying to sync person data'));

            return;
        }

        $this->isSyncing = false;

        Repository::person()->updateSynchronizationStatusById($this->personId, $this->isSyncing);

        Session::flash('success', __('patients.sync_success'));

        $this->initializeComponent();
    }

    public function render(): View
    {
        return view('livewire.person.records.personal-data');
    }
}
