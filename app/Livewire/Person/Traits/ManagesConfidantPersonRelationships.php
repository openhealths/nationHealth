<?php

declare(strict_types=1);

namespace App\Livewire\Person\Traits;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\Arr;
use App\Enums\Person\AuthenticationMethod;
use App\Enums\Person\ConfidantPersonRelationshipRequestAction;
use App\Enums\Person\ConfidantPersonRelationshipRequestStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Models\ConfidantPersonRelationshipRequest;
use App\Models\Person\Person;
use App\Models\Relations\ConfidantPerson;
use App\Models\Relations\Document;
use App\Models\Relations\Phone;
use App\Repositories\Repository;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

trait ManagesConfidantPersonRelationships
{
    use SearchesConfidantPerson;

    public function chooseConfidantPerson(string $personId): void
    {
        if (Auth::user()->cannot('create', ConfidantPerson::class)) {
            Session::flash('error', __('patients.policy.create_confidant'));

            return;
        }

        // A relationship with an already registered patient does not need the person to be verified
        $this->chooseFromSearchResults($personId, requiresVerification: false);
    }

    public function removeConfidantPerson(): void
    {
        $this->selectedConfidantPersonId = null;
        $this->newConfidantPerson = ['documentsRelationship' => []];
    }

    public function syncConfidantPersons(): void
    {
        if (Auth::user()->cannot('view', ConfidantPerson::class)) {
            Session::flash('error', __('patients.policy.view_confidant'));

            return;
        }

        try {
            $this->fetchConfidantPersons();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when getting confidant person relationships');

            return;
        } catch (ValidationException) {
            Session::flash('error', __('patients.errors.confidant_data_unreadable'));

            return;
        }

        Session::flash('success', __('patients.messages.confidant_persons_synced'));
    }

    public function createNewConfidantPersonRelationshipRequest(): void
    {
        if (Auth::user()->cannot('create', ConfidantPerson::class)) {
            Session::flash('error', __('patients.policy.create_confidant'));

            return;
        }

        // A drawer opened again clears the person it shows, while the person checked earlier stays on the server
        $isChosenPersonShown = isset($this->newConfidantPerson['id'])
            && $this->newConfidantPerson['id'] === $this->selectedConfidantPersonId;
        $this->confidantPersonId = $isChosenPersonShown ? $this->selectedConfidantPersonId : '';
        $this->documentsRelationship = $this->newConfidantPerson['documentsRelationship'] ?? [];

        try {
            $validated = $this->validate(
                $this->form->rulesForCreateNewConfidantPersonRelationshipRequest(
                    $this->hasLegalCapacityDocument(),
                    $this->documentsRelationship,
                ),
                [
                    'documentsRelationship.*.activeTo.after' => __('validation.custom.person.expiration_date_in_future'),
                    'documentsRelationship.*.type.distinct' => __('patients.api_errors.document_types_not_unique'),
                ],
            );
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        try {
            $response = EHealth::person()->createConfidantRelationship($this->uuid, $validated);

            if (!$this->storeNewRequest($response)) {
                return;
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when creating confidant person relationship');

            return;
        } catch (ValidationException) {
            Session::flash('error', __('patients.errors.confidant_action_result_unknown'));

            return;
        }

        $this->showConfidantPersonDrawer = false;
        $this->showAuthDrawer = true;
    }

    public function resendCodeOnConfidantPersonRelationship(): void
    {
        if (Auth::user()->cannot('create', ConfidantPerson::class)) {
            Session::flash('error', __('patients.policy.resend_sms'));

            return;
        }

        try {
            EHealth::person()->resendAuthOtpOnConfidantPersonRelationship(
                $this->uuid,
                $this->confidantPersonRelationshipRequestId,
            );

            Session::flash('success', __('patients.messages.code_resent_to_phone'));
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when resending SMS');

            return;
        }
    }

    public function approveFromRequest(string $requestId): void
    {
        if (Auth::user()->cannot('create', ConfidantPerson::class)) {
            Session::flash('error', __('patients.policy.approve_confidant'));

            return;
        }

        // Only a request of this patient is continued, as the identifier comes from the browser
        $request = ConfidantPersonRelationshipRequest::whereUuid($requestId)
            ->whereIn('person_id', Person::whereUuid($this->uuid)->select('id'))
            ->first(['uuid', 'documents', 'authentication_method']);

        if ($request === null) {
            Session::flash('error', __('patients.api_errors.confidant_relationship_request_not_found'));

            return;
        }

        $this->confidantPersonRelationshipRequestId = $request->uuid;
        // Kept from the creation, as neither the listing nor the request details returned by the registry carry it
        $authenticationMethod = $request->getAttribute('authentication_method');
        $this->confidantRequestAuthenticationMethod = $authenticationMethod
            ? ['type' => $authenticationMethod->value]
            : [];
        // The files and the code typed in for an earlier request must not be sent with this one
        $this->form->uploadedDocuments = [];
        $this->form->verificationCode = '';
        $this->resetValidation();
        $this->uploadedDocuments = $request->getAttribute('documents') ?? [];
        $this->showAuthDrawer = true;
    }

    public function approveConfidantPersonRelationshipRequest(): void
    {
        if (Auth::user()->cannot('create', ConfidantPerson::class)) {
            Session::flash('error', __('patients.policy.approve_confidant'));

            return;
        }

        $authenticationType = data_get($this->confidantRequestAuthenticationMethod, 'type');
        // A request authorized with documents sends no SMS, so it is approved with the scanned copies alone
        $approvedWithDocuments = $authenticationType === AuthenticationMethod::OFFLINE->value;
        // A request not created here, or created before the method was kept, does not tell how it is authorized, so
        // the registry decides whether the code is needed and it is sent only when typed in
        $isCodeRequired = $authenticationType === AuthenticationMethod::OTP->value;

        try {
            // The storage accepts only the scanned copies in the format and size the registry allows
            $validated = $this->form->validate([
                ...($approvedWithDocuments ? [] : $this->form->rulesForApprove($isCodeRequired)),
                ...$this->form->rulesForFiles(),
            ]);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        if (!$this->uploadDocuments()) {
            return;
        }

        try {
            EHealth::person()->approveConfidantPersonRelationshipRequest(
                $this->uuid,
                $this->confidantPersonRelationshipRequestId,
                ($validated['verificationCode'] ?? '') === ''
                    ? []
                    : ['verification_code' => (int) $validated['verificationCode']],
            )->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when approving confidant person relationship');

            return;
        } catch (ValidationException) {
            Session::flash('error', __('patients.errors.confidant_action_result_unknown'));

            return;
        }

        // An approved request can no longer be approved again, so the list offers to sign it if the user leaves
        // the signing step now
        try {
            ConfidantPersonRelationshipRequest::whereUuid($this->confidantPersonRelationshipRequestId)
                ->update(['status' => ConfidantPersonRelationshipRequestStatus::APPROVED]);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to mark confidant person relationship request approved');

            return;
        }

        $this->confidantPersonRelationshipRequests = array_map(
            fn(array $request): array => $request['uuid'] === $this->confidantPersonRelationshipRequestId
                ? [...$request, 'status' => ConfidantPersonRelationshipRequestStatus::APPROVED]
                : $request,
            $this->confidantPersonRelationshipRequests,
        );

        // An approved request is not approved again, and the code drawer left on top of the signing one would close
        // it with any click on it
        $this->showAuthDrawer = false;
        $this->showSignatureDrawer = true;
    }

    /**
     * Get the details of the request to show them, as the listing carries neither the representative nor the documents.
     * Only what is shown reaches the browser, with the document numbers masked, as the registry returns them in full.
     *
     * @param  string  $requestId
     * @return array|null The shown details, null when the request could not be read
     */
    public function getRequestDetails(string $requestId): ?array
    {
        if (Auth::user()->cannot('viewRequests', ConfidantPerson::class)) {
            Session::flash('error', __('patients.policy.view_confidant_requests'));

            return null;
        }

        try {
            $request = EHealth::person()
                ->getConfidantPersonRelationshipRequestById($this->uuid, $requestId)
                ->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when getting confidant person relationship request details');

            return null;
        } catch (ValidationException) {
            Session::flash('error', __('patients.errors.confidant_data_unreadable'));

            return null;
        }

        $status = ConfidantPersonRelationshipRequestStatus::tryFrom($request['status'] ?? '');
        $relationship = $request['confidant_person_relationship'] ?? [];

        return [
            // The status may have changed since the list was synchronized. What the registry leaves out is taken from
            // the list
            ...array_filter([
                'status' => $status?->value,
                'statusLabel' => $status?->label(),
                'action' => $request['action'] ?? null,
            ]),
            'relationshipId' => $relationship['id'] ?? null,
            'authenticationMethodId' => $request['authorize_with'] ?? ($relationship['authorize_with'] ?? null),
            'personId' => $request['confidant_person_id'] ?? null,
            'documents' => array_map(
                static fn(array $document): array => [
                    'type' => $document['type'] ?? null,
                    'number' => isset($document['number']) ? Str::mask($document['number'], '*', 0, -2) : null,
                    'issuedBy' => $document['issued_by'] ?? null,
                    'issuedAt' => $document['issued_at'] ?? null,
                    'activeTo' => $document['active_to'] ?? null,
                    'changed' => $document['changed'] ?? null,
                ],
                $relationship['documents_relationship'] ?? ($request['documents_relationship'] ?? []),
            ),
        ];
    }

    /**
     * Open the signing step for a request approved earlier, whose signing was not finished.
     *
     * @param  string  $requestId
     * @return void
     */
    public function signFromRequest(string $requestId): void
    {
        if (Auth::user()->cannot('create', ConfidantPerson::class)) {
            Session::flash('error', __('patients.policy.sign_confidant'));

            return;
        }

        $this->confidantPersonRelationshipRequestId = $requestId;
        $this->showSignatureDrawer = true;
    }

    public function signConfidantPersonRelationship(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        if (Auth::user()->cannot('create', ConfidantPerson::class)) {
            Session::flash('error', __('patients.policy.sign_confidant'));

            return;
        }

        $signedContent = $this->signApprovedRequest();

        if ($signedContent === null) {
            return;
        }

        try {
            $signedRequest = EHealth::person()->signConfidantPersonRelationshipRequest(
                $this->uuid,
                $this->confidantPersonRelationshipRequestId,
                ['signed_content' => $signedContent],
            )->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when signing confidant person relationship');

            return;
        } catch (ValidationException) {
            Session::flash('error', __('patients.errors.confidant_action_result_unknown'));

            return;
        }

        $this->finishSignedRequest($signedRequest);
    }

    public function syncConfidantPersonRelationshipRequestsList(): void
    {
        if (Auth::user()->cannot('viewRequests', ConfidantPerson::class)) {
            Session::flash('error', __('patients.policy.view_confidant_requests'));

            return;
        }

        try {
            $response = EHealth::person()->getConfidantPersonRelationshipRequestsList($this->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when getting confidant person relationship requests list');

            return;
        }

        try {
            $person = Person::whereUuid($this->uuid)->firstOrFail();
            $data = $response->validate();

            Repository::confidantPersonRelationshipRequestRepository()->sync($person, $data);

            $this->confidantPersonRelationshipRequests = $this->loadConfidantPersonRelationshipRequests($person);

            Session::flash('success', __('patients.messages.confidant_requests_list_updated'));
        } catch (Exception $exception) {
            Log::error('Failed to sync confidant person relationship requests', [
                'person_uuid' => $this->uuid,
                'error' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            Session::flash('error', __('patients.messages.confidant_requests_list_update_failed'));
        }
    }

    public function deactivateConfidantPerson(string $confidantPersonRelationUuid, array $documents): void
    {
        if (Auth::user()->cannot('create', ConfidantPerson::class)) {
            Session::flash('error', __('patients.policy.deactivate_confidant'));

            return;
        }

        try {
            $validated = Validator::make(
                [
                    'confidantPersonRelationUuid' => $confidantPersonRelationUuid,
                    'documents' => $documents,
                ],
                $this->form->rulesForDeactivateConfidantPerson($documents),
                ['documents.*.type.distinct' => __('patients.api_errors.document_types_not_unique')],
            )->validate();
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        try {
            $mainPerson = Person::whereUuid($this->uuid)->firstOrFail();

            $authResult = Repository::confidantPerson()->findAuthMethodForDeactivation(
                $mainPerson,
                $confidantPersonRelationUuid,
            );

            if ($authResult['error'] !== null) {
                Session::flash('error', match ($authResult['error']) {
                    'relationship_not_found' => __('patients.errors.confidant_relationship_not_found'),
                    'auth_method_not_found' => __('patients.errors.confidant_deactivation_auth_method_not_found'),
                });

                return;
            }

            $response = EHealth::person()->deactivateConfidantRelationship(
                $this->uuid,
                $validated['confidantPersonRelationUuid'],
                Arr::toSnakeCase($validated['documents']),
                $authResult['auth_method_uuid'],
            );

            if (!$this->storeNewRequest($response)) {
                return;
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when deactivating confidant person relationship');

            return;
        } catch (ValidationException) {
            Session::flash('error', __('patients.errors.confidant_action_result_unknown'));

            return;
        }

        $this->showDeactivateConfidantPersonDrawer = false;
        $this->showAuthDrawer = true;
    }

    /**
     * Send the documents entered anew to confirm an existing relationship, and continue with the approval of the
     * request.
     *
     * @param  string  $confidantPersonRelationUuid
     * @param  array  $documentsRelationship
     * @return void
     */
    public function updateConfidantPersonDocuments(string $confidantPersonRelationUuid, array $documentsRelationship): void
    {
        if (Auth::user()->cannot('create', ConfidantPerson::class)) {
            Session::flash('error', __('patients.policy.update_confidant_documents'));

            return;
        }

        try {
            $validated = Validator::make(
                [
                    'confidantPersonRelationUuid' => $confidantPersonRelationUuid,
                    'documentsRelationship' => $documentsRelationship,
                ],
                $this->form->rulesForUpdateConfidantPersonDocuments($documentsRelationship),
                $this->form->messagesForUpdateConfidantPersonDocuments(),
            )->validate();
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        try {
            $response = EHealth::person()->updateConfidantRelationship(
                $this->uuid,
                $validated['confidantPersonRelationUuid'],
                $validated['documentsRelationship'],
            );

            if (!$this->storeNewRequest($response)) {
                return;
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when updating confidant person relationship documents');

            return;
        } catch (ValidationException) {
            Session::flash('error', __('patients.errors.confidant_action_result_unknown'));

            return;
        }

        $this->showAuthDrawer = true;
    }

    /**
     * Keep the request just created in the registry, so that it is approved now or continued from the list later.
     *
     * @param  EHealthResponse  $response
     * @return bool Whether the request was saved
     */
    protected function storeNewRequest(EHealthResponse $response): bool
    {
        $request = $response->validate();
        $urgent = $response->getUrgent();

        $this->confidantPersonRelationshipRequestId = $request['uuid'];
        $this->uploadedDocuments = $urgent['documents'];
        $this->confidantRequestAuthenticationMethod = $urgent['authentication_method_current'] ?? [];
        // The files and the code typed in for an earlier request must not be sent with this one
        $this->form->uploadedDocuments = [];
        $this->form->verificationCode = '';
        $this->confidantPersonRelationshipRequests = [
            [...$request, 'status' => ConfidantPersonRelationshipRequestStatus::from($request['status'])],
            ...$this->confidantPersonRelationshipRequests,
        ];

        try {
            ConfidantPersonRelationshipRequest::create([
                ...$request,
                'person_id' => Person::whereUuid($this->uuid)->value('id'),
                'documents' => $urgent['documents'],
                'authentication_method' => $urgent['authentication_method_current']['type'] ?? null,
            ]);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to create confidant person relationship request');

            return false;
        }

        return true;
    }

    /**
     * Validate the signing fields and sign the approved request with them. The object to sign is the request as the
     * registry returns it, read right before signing, so that its full documents are never kept in the browser.
     *
     * @return string|null
     */
    protected function signApprovedRequest(): ?string
    {
        try {
            $validated = $this->form->validate($this->form->signingRules());
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return null;
        }

        try {
            $approvedRequest = EHealth::person()
                ->getConfidantPersonRelationshipRequestById($this->uuid, $this->confidantPersonRelationshipRequestId)
                ->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when getting confidant person relationship request to sign');

            return null;
        } catch (ValidationException) {
            Session::flash('error', __('patients.errors.confidant_data_unreadable'));

            return null;
        }

        try {
            return signatureService()->signData(
                $approvedRequest,
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException $exception) {
            $exception->handle('Error when signing data');

            return null;
        }
    }

    /**
     * Mark the signed request as done and read the relationships back from the registry, since the signed request
     * holds only identifiers. An ended relationship is ended locally first, so that it does not stay active when
     * reading them back fails.
     *
     * @param  array  $signedRequest  The validated answer to signing the request
     * @return void
     */
    protected function finishSignedRequest(array $signedRequest): void
    {
        $action = ConfidantPersonRelationshipRequestAction::from($signedRequest['action']);
        $endsRelationship = $action === ConfidantPersonRelationshipRequestAction::DEACTIVATE;

        if ($endsRelationship) {
            $this->showTerminateModal = true;
        }

        $this->closeConfidantDrawers();

        try {
            ConfidantPersonRelationshipRequest::whereUuid($this->confidantPersonRelationshipRequestId)
                ->update(['status' => ConfidantPersonRelationshipRequestStatus::COMPLETED]);

            if ($endsRelationship) {
                ConfidantPerson::whereUuid($signedRequest['confidant_person_relationship']['id'])
                    ->update(['active_to' => now()]);
            }

            $this->confidantPersonRelationshipRequests = array_values(array_filter(
                $this->confidantPersonRelationshipRequests,
                fn(array $request): bool => $request['uuid'] !== $this->confidantPersonRelationshipRequestId,
            ));

            if (Auth::user()->can('view', ConfidantPerson::class)) {
                $this->fetchConfidantPersons();
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle(
                'Error when getting confidant person relationships after signing',
                __('patients.messages.confidant_persons_sync_after_sign_failed'),
            );

            return;
        } catch (Exception $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to save confidant person relationships after signing');

            return;
        }

        // An ended relationship is reported by the modal shown above
        $successMessage = match ($action) {
            ConfidantPersonRelationshipRequestAction::INSERT => __('patients.messages.new_confidant_person_added'),
            ConfidantPersonRelationshipRequestAction::UPDATE => __('patients.messages.confidant_relationship_documents_updated'),
            ConfidantPersonRelationshipRequestAction::DEACTIVATE => null,
        };

        if ($successMessage !== null) {
            Session::flash('success', $successMessage);
        }
    }

    /**
     * Close every drawer of the confidant flow, so that a signed request leaves the user back on the patient
     * card no matter which of the steps they came through.
     *
     * @return void
     */
    protected function closeConfidantDrawers(): void
    {
        $this->showSignatureDrawer = false;
        $this->showAuthDrawer = false;
        $this->showConfidantPersonDrawer = false;
        $this->showDeactivateConfidantPersonDrawer = false;
    }

    /**
     * Get the confidant person relationships of the patient from the registry, save them and show them in the table.
     * The table is read from the database even when the registry fails, so that it shows what was saved locally.
     *
     * @return void
     * @throws EHealthException|EHealthConnectionException
     */
    protected function fetchConfidantPersons(): void
    {
        $person = Person::whereUuid($this->uuid)->firstOrFail();

        try {
            Repository::confidantPerson()->sync(
                EHealth::person()->getConfidantPersonRelationships($this->uuid)->validate(),
                $person,
            );
        } finally {
            $person->load([
                'confidantPersons.person.names',
                'confidantPersons.person.documents',
                'confidantPersons.person.phones',
                'confidantPersons.documentsRelationship',
            ]);

            $this->form->person['confidantPersons'] = $this->loadConfidantPersons($person);
        }
    }

    protected function loadConfidantPersonRelationshipRequests(Person $person): array
    {
        $requests = $person->confidantPersonRelationshipRequests()
            ->whereIn('status', ConfidantPersonRelationshipRequestStatus::awaitingUser())
            ->orderByDesc('created_at')
            ->get()
            ->toArray();

        return $this->convertRequestStatusesToEnums($requests);
    }

    /**
     * Get the confidant persons of the patient with only the data that is shown of them, the identifiers masked the
     * way the registry returns them, only the last two characters stay visible, since the whole list reaches the
     * browser. The relationship documents are included only when the caller has loaded them.
     *
     * @param  Person  $person
     * @return array
     */
    protected function loadConfidantPersons(Person $person): array
    {
        $withDetails = Auth::user()?->can('view', ConfidantPerson::class) === true;

        return $person->confidantPersons
            ->whereNotNull('person')
            ->values()
            ->map(static function (ConfidantPerson $relationship) use ($withDetails): array {
                $confidant = $relationship->person;

                return [
                    'uuid' => $relationship->uuid,
                    'isActive' => $relationship->isActive,
                    'activeTo' => $relationship->activeTo,
                    'verificationStatus' => $relationship->verificationStatus,
                    'verificationReason' => $relationship->verificationReason,
                    'verificationComment' => $relationship->verificationComment,
                    'documentsRelationship' => $relationship->relationLoaded('documentsRelationship')
                        ? $relationship->documentsRelationship
                            ->map(static fn(Document $document): array => [
                                'type' => $document->type,
                                'number' => Str::mask($document->number, '*', 0, -2),
                                'recordType' => $document->recordType,
                                ...($withDetails ? [
                                    'issuedBy' => $document->issuedBy,
                                    'issuedAt' => $document->getRawOriginal('issued_at'),
                                    'expirationDate' => $document->getRawOriginal('active_to') ?? $document->getRawOriginal('expiration_date'),
                                ] : []),
                            ])
                            ->all()
                        : [],
                    'person' => [
                        'uuid' => $confidant->uuid,
                        'name' => $confidant->fullName,
                        'names' => Arr::toCamelCase($confidant->names->toArray()),
                        'gender' => $confidant->gender,
                        ...($withDetails ? [
                            'birthDate' => $confidant->birthDate,
                            'birthCountry' => $confidant->birthCountry,
                            'birthSettlement' => $confidant->birthSettlement,
                        ] : []),
                        'noTaxId' => $confidant->noTaxId,
                        'taxId' => $confidant->taxId === null ? null : Str::mask($confidant->taxId, '*', 0, -2),
                        'unzr' => $confidant->unzr === null ? null : Str::mask($confidant->unzr, '*', 0, -2),
                        'documents' => $confidant->documents
                            ->map(static fn(Document $document): array => [
                                'type' => $document->type,
                                'number' => Str::mask($document->number, '*', 0, -2),
                            ])
                            ->all(),
                        'phones' => $confidant->phones
                            ->map(static fn(Phone $phone): array => [
                                'type' => $phone->type,
                                'number' => Str::mask($phone->number, '*', 0, -2),
                            ])
                            ->all(),
                    ],
                ];
            })
            ->all();
    }

    protected function convertRequestStatusesToEnums(array $requests): array
    {
        return array_map(static fn(array $request) => array_merge($request, [
            'status' => ConfidantPersonRelationshipRequestStatus::from($request['status']),
        ]), $requests);
    }
}
