<?php

declare(strict_types=1);

namespace App\Livewire\Person\Traits;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Person\AuthenticationMethod;
use App\Enums\Person\AuthenticationMethodAction;
use App\Enums\Person\AuthStep;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\Person\Person;
use App\Models\Relations\AuthenticationMethod as AuthenticationMethodModel;
use App\Models\Relations\ConfidantPerson;
use App\Repositories\Repository;
use App\Rules\PhoneNumber;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;

trait InteractsWithAuthenticationMethods
{
    #[Locked]
    public ?string $verifiedPhoneNumber = null;

    /**
     * Whether another authentication method can be added at all: a method that authenticates the patient
     * themselves rules out every further one.
     *
     * @return bool
     */
    public function canAddAuthenticationMethod(): bool
    {
        return collect($this->authenticationMethods)
            ->whereIn('type', [AuthenticationMethod::OTP->value, AuthenticationMethod::OFFLINE->value])
            ->isEmpty();
    }

    /**
     * Whether the patient can be given a method that authenticates them in person: a patient with an active
     * confidant is authenticated only through a confidant, while an ended relationship no longer stands in the way.
     *
     * @return bool
     */
    public function canAddSelfAuthenticationMethod(): bool
    {
        return $this->canAddAuthenticationMethod() && !$this->hasActiveConfidant();
    }

    /**
     * Whether an active confidant represents the patient, which makes the patient incapacitated: they are
     * authenticated only through a confidant, while an ended relationship no longer counts.
     *
     * @return bool
     */
    public function hasActiveConfidant(): bool
    {
        return collect($this->form->person['confidantPersons'] ?? [])->where('isActive', true)->isNotEmpty();
    }

    /**
     * Whether the patient can be given a method that authenticates them through a confidant: a patient whose
     * documents prove their own legal capacity acts on their own and cannot be represented by a confidant.
     *
     * @return bool
     */
    public function canAddThirdPersonAuthenticationMethod(): bool
    {
        return !$this->hasLegalCapacityDocument();
    }

    /**
     * Whether the documents of the patient prove their own legal capacity.
     *
     * @return bool
     */
    public function hasLegalCapacityDocument(): bool
    {
        return $this->form->hasLegalCapacityDocument();
    }

    public function syncAuthMethods(): void
    {
        if (Auth::user()->cannot('view', AuthenticationMethodModel::class)) {
            Session::flash('error', __('patients.policy.view_auth_methods'));

            return;
        }

        if ($this->refreshAuthenticationMethods()) {
            Session::flash('success', __('patients.messages.auth_methods_synced'));
        }
    }

    /**
     * Show the authentication methods the patient has now. The stored ones may be outdated or missing, for example
     * right after the patient was found by the search, so they are updated first.
     *
     * @return void
     */
    public function openAuthMethodModal(): void
    {
        if (!$this->refreshAuthenticationMethods()) {
            return;
        }

        $this->loadUnknownConfidants();

        $this->showAuthMethodModal = true;
        $this->authStep = AuthStep::INITIAL;
    }

    public function selectAuthMethod(string $uuid, string $type, AuthStep $step): void
    {
        $this->selectedAuthMethodUuid = $uuid;
        $this->selectedAuthMethodType = $type;
        // Renaming starts from the current name of the chosen method, not from the one typed for another method
        $this->alias = collect($this->authenticationMethods)->firstWhere('uuid', $uuid)['alias'] ?? '';
        $this->authStep = $step;
    }

    public function createOtpAuthMethod(): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        try {
            Validator::make([
                'action' => AuthenticationMethodAction::INSERT->value,
                'authenticationMethod' => [
                    'type' => AuthenticationMethod::OTP->value,
                    'phoneNumber' => $this->newPhoneNumber,
                    'alias' => $this->alias,
                ],
            ], $this->rulesForInsert())->validate();
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        // The method is added, not replaced, and a number can be set only after the patient confirms it is theirs
        $this->selectedAuthMethodType = '';
        $this->form->phoneNumber = $this->newPhoneNumber;
        $this->verifyOwnership();
    }

    public function createOfflineAuthMethod(): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        try {
            Validator::make([
                'action' => AuthenticationMethodAction::INSERT->value,
                'authenticationMethod' => ['type' => AuthenticationMethod::OFFLINE->value],
            ], $this->rulesForInsert())->validate();
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        try {
            $response = EHealth::person()->insertAuthMethod($this->uuid, AuthenticationMethod::OFFLINE);

            $this->requestId = $response->validate()['id'];
            $this->uploadedDocuments = $response->validate()['documents'];
            $this->authStep = AuthStep::ADD_NEW_BY_DOCUMENT;
            // The modal carries the document upload step, so it is opened once the request is actually created
            $this->showAuthMethodModal = true;
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when creating auth method request');
        }
    }

    /**
     * Approve creating an OFFLINE authentication method.
     */
    public function approveCreatingOffline(): void
    {
        if ($this->deniesManagingAuthMethods() || !$this->uploadDocuments()) {
            return;
        }

        try {
            EHealth::person()->approveAuthMethod($this->uuid, $this->requestId);

            if (!$this->refreshAuthenticationMethods()) {
                return;
            }

            $this->showAuthMethodModal = false;
            Session::flash('success', __('patients.messages.offline_auth_method_added'));
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when approving offline auth method');
        }
    }

    public function verifyOwnership(): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        // Clear the previous verification when starting a new verification attempt.
        $this->verifiedPhoneNumber = null;

        try {
            $validated = $this->validate(['form.phoneNumber' => ['required', new PhoneNumber()]]);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        try {
            $response = EHealth::verification()->findByPhoneNumber($validated['form']['phoneNumber']);

            if ($response->validate()['phone_number'] === $validated['form']['phoneNumber']) {
                $this->changePhoneNumber($response->validate()['phone_number']);

                return;
            }
        } catch (EHealthConnectionException $exception) {
            $exception->handle('Error when finding for OTP verification');

            return;
        } catch (EHealthValidationException|EHealthResponseException $exception) {
            // Only a missing verification means the number still has to be confirmed, the rest is a failure
            if ($exception->getCode() !== 404) {
                $exception->handle('Error when finding for OTP verification');

                return;
            }
        }

        try {
            EHealth::verification()->initialize(['phone_number' => $validated['form']['phoneNumber']]);
            $this->authStep = AuthStep::VERIFY_PHONE;
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when initialize OTP verification request');
        }
    }

    public function completeVerifyingOwnership(): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        try {
            $validated = $this->validate(['code' => ['required', 'digits:4']]);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        try {
            $this->verifiedPhoneNumber = null;
            $response = EHealth::verification()->complete(
                $this->form->phoneNumber,
                ['code' => (int) $validated['code']],
            );

            // eHealth returns HTTP 200 for a correct code entered after it expires.
            if (($response->getData()['status'] ?? null) !== 'VERIFIED') {
                Session::flash('error', __('patients.api_errors.phone_number_not_verified'));

                return;
            }

            $this->verifiedPhoneNumber = $this->form->phoneNumber;
            $this->authStep = AuthStep::COMPLETE_VERIFICATION;
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when complete OTP verification request');

            return;
        }
    }

    /**
     * Set the number the patient has just confirmed ownership of as the authentication phone number.
     *
     * @return void
     */
    public function updatePhoneNumber(): void
    {
        // The number in the form can change between SMS verification and confirmation.
        if ($this->verifiedPhoneNumber !== $this->form->phoneNumber) {
            $this->verifyOwnership();

            return;
        }

        $this->changePhoneNumber($this->verifiedPhoneNumber);

        // A later request must verify the number again.
        $this->verifiedPhoneNumber = null;
    }

    /**
     * Approve phone number with a verification code.
     */
    public function approveUpdatingPhoneNumber(): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        try {
            if (!$this->approveAuthMethodRequest()) {
                return;
            }

            if (!$this->refreshAuthenticationMethods($this->form->phoneNumber)) {
                return;
            }

            $this->showAuthMethodModal = false;
            Session::flash('success', $this->selectedAuthMethodType === ''
                ? __('patients.messages.new_auth_method_added')
                : __('patients.messages.phone_number_changed'));
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when approving changing auth phone number');
        }
    }

    /**
     * Approve changing an authentication method from OFFLINE to OTP.
     */
    public function approveChangingType(): void
    {
        if ($this->deniesManagingAuthMethods() || !$this->uploadDocuments()) {
            return;
        }

        try {
            EHealth::person()->approveAuthMethod($this->uuid, $this->requestId);

            if (!$this->refreshAuthenticationMethods($this->form->phoneNumber)) {
                return;
            }

            $this->showAuthMethodModal = false;
            Session::flash('success', __('patients.messages.auth_method_changed_offline_to_sms'));
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when approving auth method (from OFFLINE to OTP)');
        }
    }

    /**
     * Start an authentication method alias update.
     */
    public function updateAliasName(): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        // Renaming a method that authenticates through a confidant needs that relationship to still stand
        if ($this->selectedAuthMethodType === AuthenticationMethod::THIRD_PERSON->value
            && !$this->hasActiveConfidantRelationship($this->selectedAuthMethodUuid)) {
            Session::flash('error', __('patients.errors.confidant_relationship_required'));

            $this->showAuthMethodModal = false;
            $this->showConfidantPersonDrawer = true;

            return;
        }

        try {
            $validated = Validator::make([
                'action' => AuthenticationMethodAction::UPDATE->value,
                'authenticationMethod' => [
                    'uuid' => $this->selectedAuthMethodUuid,
                    'alias' => $this->alias,
                ],
            ], $this->rulesForUpdate())->validate();
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        try {
            $response = EHealth::person()->updateAuthMethod(
                $this->uuid,
                $validated['authenticationMethod']['uuid'],
                $validated['authenticationMethod']['alias'],
            );

            $this->rememberAuthMethodRequest($response);
            $this->alias = $validated['authenticationMethod']['alias'];
            $this->authStep = AuthStep::UPDATE_ALIAS;
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when updating alias auth method');
        }
    }

    /**
     * Approve an authentication method alias update.
     */
    public function approveUpdatingAlias(): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        try {
            if (!$this->approveAuthMethodRequest()) {
                return;
            }

            try {
                AuthenticationMethodModel::whereUuid($this->selectedAuthMethodUuid)->update(['alias' => $this->alias]);

                $this->loadAuthenticationMethods(Person::whereUuid($this->uuid)->firstOrFail());
            } catch (Throwable $exception) {
                $this->handleDatabaseErrors($exception, 'Failed to update authentication method alias');

                return;
            }

            $this->showAuthMethodModal = false;
            Session::flash('success', __('patients.messages.auth_method_name_changed'));
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when approving auth method request');
        }
    }

    public function deactivateAuthMethod(?string $authMethodUuid): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        if (!$authMethodUuid) {
            Session::flash('error', __('patients.messages.sync_auth_methods_and_try_again'));

            return;
        }

        try {
            $validated = Validator::make([
                'action' => AuthenticationMethodAction::DEACTIVATE->value,
                'authenticationMethod' => ['uuid' => $authMethodUuid],
            ], $this->rulesForDeactivate())->validate();
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $this->selectedAuthMethodUuid = $validated['authenticationMethod']['uuid'];

        try {
            $response = EHealth::person()->deactivateAuthMethod($this->uuid, $this->selectedAuthMethodUuid);
            $this->rememberAuthMethodRequest($response);
            $this->authStep = AuthStep::APPROVE_DEACTIVATING_METHOD;
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when deactivating auth method');
        }
    }

    /**
     * Approve an authentication method deactivation.
     */
    public function approveDeactivatingAuthMethod(): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        try {
            if (!$this->approveAuthMethodRequest()) {
                return;
            }

            try {
                AuthenticationMethodModel::whereUuid($this->selectedAuthMethodUuid)->delete();

                $this->loadAuthenticationMethods(Person::whereUuid($this->uuid)->firstOrFail());

                $this->showAuthMethodModal = false;
                Session::flash('success', __('patients.messages.auth_method_deactivated'));
            } catch (Throwable $exception) {
                $this->handleDatabaseErrors($exception, 'Error when approving deactivate auth method');

                return;
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when approve deactivating auth method');
        }
    }

    /**
     * Approve adding a THIRD_PERSON authentication method.
     */
    public function approveAddingNewMethod(): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        try {
            if (!$this->approveAuthMethodRequest()) {
                return;
            }

            if (!$this->refreshAuthenticationMethods()) {
                return;
            }

            $this->showAuthMethodModal = false;
            Session::flash('success', __('patients.messages.new_auth_method_added'));
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when approving changing auth phone number');
        }
    }

    public function chooseConfidantFromRelation(string $confidantPersonId): void
    {
        $this->confidantPersonId = $confidantPersonId;
        $this->authStep = AuthStep::ADD_ALIAS_FOR_THIRD_PERSON;
    }

    public function addAuthMethodFromRelation(string $alias): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        try {
            Validator::make([
                'action' => AuthenticationMethodAction::INSERT->value,
                'authenticationMethod' => [
                    'type' => AuthenticationMethod::THIRD_PERSON->value,
                    'value' => $this->confidantPersonId,
                    'alias' => $alias,
                ],
            ], $this->rulesForInsert(), [
                'authenticationMethod.alias.required_if' => __('validation.custom.person.third_person_alias_required'),
            ])->validate();
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        if (!$this->form->isRepresentedBy($this->confidantPersonId)) {
            Session::flash('error', __('patients.errors.authMethod.active_confidant_required'));

            return;
        }

        try {
            $authMethods = EHealth::person()->getAuthMethods($this->confidantPersonId)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when getting confidant authentication methods');

            return;
        }

        try {
            // The confidant is a person of their own: their SMS method holds the number the patient is
            // authenticated through, so it is kept for showing the new method
            Repository::authenticationMethod()->sync(
                Person::whereUuid($this->confidantPersonId)->firstOrFail(),
                $authMethods,
            );
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to update confidant authentication methods');

            return;
        }

        if (!Person::hasActiveOtpAuthenticationMethod($authMethods)) {
            Session::flash('error', __('patients.confidant_person_has_no_otp_auth_method'));

            return;
        }

        $this->alias = $alias;

        try {
            $response = EHealth::person()->insertAuthMethod(
                $this->uuid,
                AuthenticationMethod::THIRD_PERSON,
                value: $this->confidantPersonId,
                alias: $alias,
            );
            $this->rememberAuthMethodRequest($response);
            $this->authStep = AuthStep::APPROVE_ADDING_NEW_METHOD;
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when adding auth method from relation');
        }
    }

    public function resendCode(): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        try {
            EHealth::person()->resendAuthOtp($this->uuid, $this->requestId);
            Session::flash('success', __('patients.messages.code_resent_to_phone'));
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when resending SMS');
        }
    }

    /**
     * Load the authentication methods of the patient, decorating every method that authenticates through a
     * confidant with the data of that confidant. Phone numbers are shown masked, the full ones stay stored.
     *
     * @param  Person  $person
     * @return void
     */
    protected function loadAuthenticationMethods(Person $person): void
    {
        $person->loadMissing([
            'authenticationMethods',
            'confidantPersons.person.names',
            'confidantPersons.person.documents',
            'confidantPersons.person.phones',
            'confidantPersons.person.authenticationMethods',
        ]);

        // The same confidant can hold several relationships with the patient, a standing one counts over the ended ones
        $confidantPersons = collect($this->loadConfidantPersons($person))->sortBy('isActive')->keyBy('person.uuid');
        $confidants = $person->confidantPersons->pluck('person')->filter()->keyBy('uuid');

        $this->authenticationMethods = $person->authenticationMethods
            // NA stands for the absence of a method, so the patient has to be given a method instead of choosing it
            ->reject(
                static fn(AuthenticationMethodModel $authenticationMethod): bool
                    => $authenticationMethod->type === AuthenticationMethod::NA->value,
            )
            ->map(static function (
                AuthenticationMethodModel $authenticationMethod,
            ) use (
                $confidantPersons,
                $confidants,
            ): array {
                $method = $authenticationMethod->toArray();
                $method['phoneNumber'] = $authenticationMethod->maskedPhoneNumber;

                if ($method['type'] !== AuthenticationMethod::THIRD_PERSON->value) {
                    return $method;
                }

                $relationship = $confidantPersons->get($method['value']);

                if ($relationship === null) {
                    return $method;
                }

                $confidant = $relationship['person'];
                $confidantRecord = $confidants->get($method['value']);
                $method['confidantPerson'] = [
                    'name' => $confidantRecord->surnameWithInitials,
                    'taxId' => $confidant['taxId'],
                    'unzr' => $confidant['unzr'],
                    'documentsPerson' => $confidant['documents'],
                    // The patient is authenticated through the confidant's own SMS method, not a contact phone
                    'phoneNumber' => $confidantRecord->authenticationMethods
                        ->firstWhere('type', AuthenticationMethod::OTP->value)
                        ?->maskedPhoneNumber,
                    'relationshipIsActive' => $relationship['isActive'],
                ];

                return $method;
            })
            ->values()
            ->toArray();

        $this->phoneNumber = collect($this->authenticationMethods)
            ->firstWhere('type', AuthenticationMethod::OTP->value)['phoneNumber'] ?? null;
    }

    /**
     * Whether the method authenticates through a confidant the patient still has a standing relationship with.
     *
     * @param  string  $authMethodUuid
     * @return bool
     */
    protected function hasActiveConfidantRelationship(string $authMethodUuid): bool
    {
        $method = collect($this->authenticationMethods)->firstWhere('uuid', $authMethodUuid);

        return (bool) ($method['confidantPerson']['relationshipIsActive'] ?? false);
    }

    /**
     * Tell whether the user is not allowed to manage the authentication methods of the patient and flash the
     * message about it.
     *
     * @return bool
     */
    protected function deniesManagingAuthMethods(): bool
    {
        if (Auth::user()->cannot('update', AuthenticationMethodModel::class)) {
            Session::flash('error', __('patients.policy.update_auth_method'));

            return true;
        }

        return false;
    }

    /**
     * Get validation rules for creating an authentication method.
     *
     * @return array
     */
    protected function rulesForInsert(): array
    {
        return [
            'action' => ['required', 'string', 'in:' . AuthenticationMethodAction::INSERT->value],
            'authenticationMethod' => ['required', 'array'],
            'authenticationMethod.type' => [
                'required',
                'string',
                function (string $attribute, mixed $value, callable $fail): void {
                    $currentTypes = collect($this->authenticationMethods)->pluck('type');

                    $person = Person::whereUuid($this->uuid)->firstOrFail();

                    if ($value === AuthenticationMethod::THIRD_PERSON->value
                        && $this->hasLegalCapacityDocument()) {
                        $fail(__('patients.errors.authMethod.no_third_person_for_legally_capable_person'));

                        return;
                    }

                    if ($value !== AuthenticationMethod::THIRD_PERSON->value
                        && $person->confidantPersons->contains(
                            static fn(ConfidantPerson $relationship): bool => $relationship->isActive,
                        )) {
                        $fail(__('patients.errors.authMethod.only_third_person_for_person_with_confidants'));

                        return;
                    }

                    if ($value === AuthenticationMethod::OTP->value
                        && $currentTypes->contains(AuthenticationMethod::OTP->value)) {
                        $fail(__('patients.errors.person_already_has_otp_auth_method'));

                        return;
                    }

                    if ($value === AuthenticationMethod::OTP->value
                        && $currentTypes->contains(AuthenticationMethod::OFFLINE->value)) {
                        $fail(__('patients.errors.cannot_set_otp_auth_method_if_person_has_offline'));

                        return;
                    }

                    if ($value === AuthenticationMethod::OFFLINE->value
                        && $currentTypes->contains(AuthenticationMethod::OFFLINE->value)) {
                        $fail(__('patients.errors.person_already_has_offline_auth_method'));

                        return;
                    }

                    if ($value === AuthenticationMethod::OFFLINE->value
                        && $currentTypes->contains(AuthenticationMethod::OTP->value)) {
                        $fail(__('patients.errors.cannot_set_offline_auth_method_if_person_has_otp'));

                        return;
                    }

                    // The age is unknown when the patient was found without a birthdate, the request itself checks it then
                    if ($person->age !== null
                        && $person->age <= config('ehealth.system_global_parameters.no_self_auth_age')
                        && in_array($value, [
                            AuthenticationMethod::OTP->value,
                            AuthenticationMethod::OFFLINE->value,
                        ], true)) {
                        $fail(__('patients.errors.cannot_have_self_auth_method'));
                    }
                },
            ],
            'authenticationMethod.phoneNumber' => [
                'required_if:authenticationMethod.type,' . AuthenticationMethod::OTP->value,
                'prohibited_if:authenticationMethod.type,' . AuthenticationMethod::OFFLINE->value,
                new PhoneNumber(),
            ],
            'authenticationMethod.value' => [
                'required_if:authenticationMethod.type,' . AuthenticationMethod::THIRD_PERSON->value,
                'prohibited_if:authenticationMethod.type,' . AuthenticationMethod::OTP->value . ',' . AuthenticationMethod::OFFLINE->value,
                'uuid',
            ],
            'authenticationMethod.alias' => [
                'nullable',
                'required_if:authenticationMethod.type,' . AuthenticationMethod::THIRD_PERSON->value,
                'string',
                'max:255',
            ],
        ];
    }

    /**
     * Keep the upload links when the patient currently uses documents for approval.
     *
     * @param  EHealthResponse  $response
     * @return void
     */
    protected function rememberAuthMethodRequest(EHealthResponse $response): void
    {
        $request = $response->validate();

        $this->requestId = $request['id'];
        $this->uploadedDocuments = data_get($request, 'authentication_method_current.type') === AuthenticationMethod::OFFLINE->value
            ? ($request['documents'] ?? [])
            : [];
        // Files chosen for an earlier request must not be sent for this one
        $this->form->uploadedDocuments = [];
    }

    /**
     * Approve the current request by the scanned documents it asks for or by the code from the SMS.
     *
     * @return bool Whether the request was approved
     * @throws EHealthException|EHealthConnectionException
     */
    protected function approveAuthMethodRequest(): bool
    {
        if ($this->uploadedDocuments) {
            if (!$this->uploadDocuments()) {
                return false;
            }

            EHealth::person()->approveAuthMethod($this->uuid, $this->requestId);

            return true;
        }

        try {
            $validated = $this->validate(['verificationCode' => ['required', 'digits:4']]);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return false;
        }

        EHealth::person()->approveAuthMethod(
            $this->uuid,
            $this->requestId,
            ['verification_code' => (int) $validated['verificationCode']],
        );

        return true;
    }

    /**
     * Get the relationships of the patient when a method authenticates through a confidant who is not stored yet, so
     * that the user sees whose method it is. The methods stay available when the relationships cannot be received.
     *
     * @return void
     */
    protected function loadUnknownConfidants(): void
    {
        $hasUnknownConfidant = collect($this->authenticationMethods)->contains(
            static fn(array $method): bool => $method['type'] === AuthenticationMethod::THIRD_PERSON->value
                && !isset($method['confidantPerson']),
        );

        if (!$hasUnknownConfidant || Auth::user()->cannot('view', ConfidantPerson::class)) {
            return;
        }

        try {
            $this->fetchConfidantPersons();
            $this->loadAuthenticationMethods(Person::whereUuid($this->uuid)->firstOrFail());
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when getting confidant person relationships');
        } catch (ValidationException) {
            Session::flash('error', __('patients.errors.confidant_data_unreadable'));
        }
    }

    protected function changePhoneNumber(string $phoneNumber): void
    {
        if ($this->deniesManagingAuthMethods()) {
            return;
        }

        $validated = Validator::make(
            ['newPhoneNumber' => $phoneNumber],
            ['newPhoneNumber' => ['required', new PhoneNumber()]],
        )->validate();

        try {
            $response = EHealth::person()->insertAuthMethod(
                $this->uuid,
                AuthenticationMethod::OTP,
                $validated['newPhoneNumber'],
                alias: $this->selectedAuthMethodType === '' && $this->alias !== '' ? $this->alias : null,
            );
            $this->rememberAuthMethodRequest($response);

            // Only an explicit null means there is no current method to receive an approval SMS.
            $urgent = $response->getUrgent();
            if ($this->selectedAuthMethodType === ''
                && $this->authenticationMethods === []
                && array_key_exists('authentication_method_current', $urgent)
                && $urgent['authentication_method_current'] === null
                && empty($urgent['documents'])) {
                $this->approveFirstOtpAuthMethod($validated['newPhoneNumber']);

                return;
            }

            $this->authStep = $this->uploadedDocuments ? AuthStep::CHANGE_FROM_OFFLINE : AuthStep::CHANGE_PHONE;
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when creating auth method request');
        }
    }

    /**
     * The patient has already verified the new number and has no current method to receive a second code.
     *
     * @param  string  $phoneNumber  Full number to store locally because eHealth returns it masked.
     * @return void
     */
    protected function approveFirstOtpAuthMethod(string $phoneNumber): void
    {
        // Return to the list so a failed refresh doesn't invite a second INSERT.
        $this->authStep = AuthStep::INITIAL;

        try {
            $approved = EHealth::person()->approveAuthMethod($this->uuid, $this->requestId)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when approving the first OTP authentication method');

            return;
        } catch (ValidationException) {
            Session::flash('error', __('patients.errors.auth_method_not_completed'));

            return;
        }

        if ($approved['id'] !== $this->requestId || $approved['status'] !== 'COMPLETED') {
            Session::flash('error', __('patients.errors.auth_method_not_completed'));

            return;
        }

        if (!$this->refreshAuthenticationMethods($phoneNumber)) {
            return;
        }

        $this->showAuthMethodModal = false;
        Session::flash('success', __('patients.messages.new_auth_method_added'));
    }

    /**
     * Get validation rules for updating an authentication method.
     *
     * @return array
     */
    protected function rulesForUpdate(): array
    {
        return [
            'action' => ['required', 'string', 'in:UPDATE'],
            'authenticationMethod' => ['required', 'array'],
            'authenticationMethod.uuid' => ['required', 'uuid'],
            'authenticationMethod.alias' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * Get validation rules for deactivating an authentication method.
     *
     * @return array
     */
    protected function rulesForDeactivate(): array
    {
        return [
            'action' => ['required', 'string', 'in:DEACTIVATE'],
            'authenticationMethod' => ['required', 'array'],
            'authenticationMethod.uuid' => [
                'required',
                'uuid',
                function (string $attribute, mixed $value, callable $fail): void {
                    $authenticationMethod = collect($this->authenticationMethods)->firstWhere('uuid', $value);

                    if ($authenticationMethod['type'] !== AuthenticationMethod::THIRD_PERSON->value) {
                        $fail(__('patients.errors.authMethod.only_third_person_can_be_deactivated'));

                        return;
                    }

                    // A method through the current legal representative of the patient may not be removed
                    if ($this->hasActiveConfidantRelationship($value)) {
                        $fail(__('patients.errors.authMethod.cannot_deactivate_legal_representative'));

                        return;
                    }

                    if (count($this->authenticationMethods) <= 1) {
                        $fail(__('patients.errors.authMethod.cannot_deactivate_last'));

                        return;
                    }

                    // A method without an end date is active, the same way the model decides it
                    if (!$authenticationMethod['isActive']) {
                        $fail(__('patients.errors.authMethod.cannot_deactivate_inactive'));
                    }
                },
            ],
        ];
    }

    /**
     * Replace the stored authentication methods of the patient with the current list of them, which is the only
     * place an added method gets its id from.
     *
     * @param  string|null  $otpPhoneNumber  Full number of the OTP method just confirmed, the list holds it masked
     * @return bool Whether the methods were stored
     */
    private function refreshAuthenticationMethods(?string $otpPhoneNumber = null): bool
    {
        try {
            $authenticationMethods = EHealth::person()->getAuthMethods($this->uuid)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when getting auth methods');

            return false;
        } catch (ValidationException) {
            Session::flash('error', __('patients.errors.person_auth_methods_sync_error'));

            return false;
        }

        if ($otpPhoneNumber !== null && !Person::hasActiveOtpAuthenticationMethod($authenticationMethods)) {
            Session::flash('error', __('patients.errors.auth_method_not_completed'));

            return false;
        }

        try {
            $person = Person::whereUuid($this->uuid)->firstOrFail();

            Repository::authenticationMethod()->sync($person, $authenticationMethods);

            if ($otpPhoneNumber !== null) {
                $person->authenticationMethods()
                    ->whereType(AuthenticationMethod::OTP)
                    ->update(['phone_number' => $otpPhoneNumber]);
            }

            $this->loadAuthenticationMethods($person->fresh());
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to update authentication methods');

            return false;
        }

        return true;
    }
}
