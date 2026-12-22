<?php

declare(strict_types=1);

namespace App\Livewire\Party;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Party\DracsDeathVerificationReason;
use App\Enums\Party\VerificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

class PartyVerify extends Component
{
    use AuthorizesRequests;

    /**
     * Local party, null when the person is known only to eHealth.
     */
    #[Locked]
    public ?Party $party = null;

    #[Locked]
    public string $partyUuid = '';

    #[Locked]
    public string $partyName = '';

    public LegalEntity $legalEntity;

    #[Locked]
    public array $verificationDetails = [];

    public string $verificationStream = 'dracs_death';

    #[Locked]
    public bool $showUpdateModal = false;

    /**
     * Always VERIFIED for DRACS death updates (API allows only this status).
     */
    public string $status = VerificationStatus::VERIFIED->value;

    public string $reason = '';

    public string $comment = '';
    public string $backUrl = '';

    /**
     * Labels of the party verification status and status reason dictionaries keyed by dictionary name.
     *
     * @var array<string, array<string, string>>
     */
    public array $dictionaries = [];

    /**
     * Opens the verification details of a local party or of a party identified by the eHealth uuid.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Party|null  $party
     * @param  string  $partyUuid  Used when there is no local party.
     * @return void
     */
    public function mount(LegalEntity $legalEntity, ?Party $party = null, string $partyUuid = ''): void
    {
        $this->legalEntity = $legalEntity;
        $this->party = $party;
        $this->partyUuid = $party?->uuid ?? $partyUuid;

        $namedParty = $party ?? $this->remoteParty();

        if ($namedParty) {
            $this->partyName = $namedParty->fullName;
            $this->dictionaries = dictionary()->basics()
                ->getMultipleFormatted([VerificationStatus::DICTIONARY, VerificationStatus::REASONS_DICTIONARY], onlyActive: false)
                ->toArray();
            $this->loadVerificationDetails();
            $this->status = VerificationStatus::VERIFIED->value;

            $previous = url()->previous();
            $current = request()->url();

            if ($previous !== $current && (str_contains($previous, '/party-verification') || str_contains($previous, '/employee'))) {
                $this->backUrl = $previous;
            } else {
                $this->backUrl = route('party.verification.index', ['legalEntity' => $legalEntity->id]);
            }
        } else {
            Session::flash('error', __('party_verification.messages.load_failed'));
            $this->redirectRoute('party.verification.index', ['legalEntity' => $legalEntity->id]);
        }
    }

    public function updatedReason(string $value): void
    {
        $normalized = DracsDeathVerificationReason::tryFromLegacy($value);
        if ($normalized !== null && $normalized->value !== $value) {
            $this->reason = $normalized->value;
        }
    }

    /**
     * API allows update only when current dracs_death status is NOT_VERIFIED.
     */
    #[Computed]
    public function canUpdateVerification(): bool
    {
        $deathStatus = data_get($this->verificationDetails, 'details.dracs_death.verification_status');

        return $deathStatus === VerificationStatus::NOT_VERIFIED->value;
    }

    /**
     * Requests the party among the positions of the current legal entity; responds with 404 when there are none.
     *
     * @return Party|null Unsaved party with the name from Get Employees list; null when the request or its response validation fails.
     */
    protected function remoteParty(): ?Party
    {
        try {
            $employees = EHealth::employee()
                ->getMany(['legal_entity_id' => $this->legalEntity->uuid, 'party_id' => $this->partyUuid])
                ->validate();
        } catch (EHealthConnectionException|EHealthResponseException|EHealthValidationException|ValidationException $exception) {
            Log::error('Party request for the verification details failed.', [
                'party_uuid' => $this->partyUuid,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        abort_if($employees === [], 404);

        return new Party($employees[0]['party']);
    }

    /**
     * Loads the validated verification details of the party from the eHealth API.
     *
     * @return void
     */
    public function loadVerificationDetails(): void
    {
        try {
            $response = EHealth::party()->getDetails($this->partyUuid);
            $this->showVerificationDetails($response);
        } catch (EHealthConnectionException|EHealthResponseException|EHealthValidationException|ValidationException $exception) {
            Log::error('Party verification details request failed.', [
                'party_uuid' => $this->partyUuid,
                'error' => $exception->getMessage(),
            ]);
            $this->verificationDetails = [];
        }
    }

    /**
     * Validates the verification details response and shows it.
     *
     * @param  EHealthResponse  $response
     * @return void
     * @throws ValidationException
     */
    protected function showVerificationDetails(EHealthResponse $response): void
    {
        $this->verificationDetails = $response->validate();
    }

    public function checkAndOpenModal(): void
    {
        if (!$this->canUpdateVerification) {
            $this->dispatch('flashMessage', [
                'message' => __('party_verification.update_unavailable_reason'),
                'type' => 'error',
            ]);

            return;
        }

        $this->status = VerificationStatus::VERIFIED->value;
        $this->verificationStream = 'dracs_death';
        $this->reason = '';
        $this->comment = '';
        $this->resetErrorBag();
        $this->showUpdateModal = true;
    }

    public function closeUpdateModal(): void
    {
        $this->showUpdateModal = false;
        $this->reset(['reason', 'comment']);
        $this->status = VerificationStatus::VERIFIED->value;
        $this->resetErrorBag();
    }

    /**
     * Updates the DRACS death verification status in eHealth.
     * A party without a local record must still have a position in the legal entity.
     *
     * @return void
     */
    public function updateStatus(): void
    {
        $this->authorize('updateVerification', [Party::class, $this->party]);

        $this->status = VerificationStatus::VERIFIED->value;
        $this->verificationStream = 'dracs_death';

        $normalizedReason = DracsDeathVerificationReason::tryFromLegacy($this->reason);
        if ($normalizedReason !== null) {
            $this->reason = $normalizedReason->value;
        }

        $this->validate([
            'verificationStream' => 'required|string|in:dracs_death',
            'status' => ['required', 'string', Rule::in([VerificationStatus::VERIFIED->value])],
            'reason' => ['required', 'string', Rule::enum(DracsDeathVerificationReason::class)],
            'comment' => 'nullable|string|max:3000',
        ], attributes: [
            'reason' => __('forms.reason_code'),
            'comment' => __('forms.comment'),
        ]);

        if (!$this->canUpdateVerification) {
            $this->dispatch('flashMessage', [
                'message' => __('party_verification.update_unavailable_reason'),
                'type' => 'error',
            ]);

            return;
        }

        if (!$this->party && !$this->remoteParty()) {
            $this->dispatch('flashMessage', [
                'message' => __('party_verification.messages.update_failed'),
                'type' => 'error',
            ]);

            return;
        }

        try {
            $payload = [
                'dracs_death' => array_filter([
                    'verification_status' => VerificationStatus::VERIFIED->value,
                    'verification_reason' => $this->reason,
                    'verification_comment' => filled($this->comment) ? $this->comment : null,
                ], static fn (?string $value): bool => $value !== null),
            ];

            Log::channel('e_health_errors')->info('[PARTY UPDATE PAYLOAD]', [
                'party_uuid' => $this->partyUuid,
                'payload' => $payload,
            ]);

            EHealth::party()->update($this->partyUuid, $payload);

            $this->loadVerificationDetails();

            $overallStatus = data_get($this->verificationDetails, 'verification_status');
            if ($overallStatus) {
                Party::whereUuid($this->partyUuid)->update(['verification_status' => $overallStatus]);
            }

            $this->closeUpdateModal();

            $this->dispatch('flashMessage', [
                'message' => __('party_verification.messages.update_success'),
                'type' => 'success',
            ]);

        } catch (EHealthConnectionException $e) {
            Log::error('[PARTY UPDATE CONNECTION ERROR]', [
                'party_uuid' => $this->partyUuid,
                'message' => $e->getMessage(),
            ]);

            $this->dispatch('flashMessage', [
                'message' => __('messages.connection_exception'),
                'type' => 'error',
                'persistent' => true,
            ]);

            $this->dispatch('status-updated-close-modal');

        } catch (EHealthValidationException $e) {
            Log::error('[PARTY UPDATE VALIDATION ERROR]', [
                'party_uuid' => $this->partyUuid,
                'message' => $e->getMessage(),
                'details' => $e->getDetails(),
                'enum_values' => data_get($e->getDetails(), 'error.invalid.0.rules.0.params.values'),
            ]);

            $this->dispatch('flashMessage', [
                'message' => __('party_verification.messages.update_failed_with_detail', [
                    'message' => $e->getTranslatedMessage(),
                ]),
                'type' => 'error',
                'persistent' => true,
            ]);

            $this->dispatch('status-updated-close-modal');

        } catch (EHealthResponseException $e) {
            Log::error('[PARTY UPDATE ERROR]', [
                'party_uuid' => $this->partyUuid,
                'message' => $e->getMessage(),
                'details' => $e->getDetails(),
            ]);

            $message = $e->isPartyNotVerified()
                ? __('errors.ehealth.messages.party_not_verified')
                : __('party_verification.messages.update_failed');

            $this->dispatch('flashMessage', [
                'message' => $message,
                'type' => 'error',
                'persistent' => true,
            ]);

            $this->dispatch('status-updated-close-modal');

        } catch (Throwable $e) {
            Log::error('[PARTY UPDATE SYSTEM ERROR]', [
                'party_uuid' => $this->partyUuid,
                'message' => $e->getMessage(),
            ]);

            $this->dispatch('flashMessage', [
                'message' => __('party_verification.messages.update_failed_technical'),
                'type' => 'error',
            ]);
            $this->dispatch('status-updated-close-modal');
        }
    }

    public function render()
    {
        return view('livewire.party.party-verify');
    }
}
