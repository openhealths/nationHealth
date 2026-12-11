<?php

declare(strict_types=1);

namespace App\Livewire\Party;

use App\Classes\eHealth\EHealth;
use App\Enums\Party\DracsDeathVerificationReason;
use App\Enums\Party\VerificationDirection;
use App\Enums\Party\VerificationStatus;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Models\Relations\PartyVerificationDetail;
use App\Traits\ProcessesPartyVerificationResponses;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

class PartyVerify extends Component
{
    use AuthorizesRequests;
    use ProcessesPartyVerificationResponses;

    public Party $party;
    public LegalEntity $legalEntity;

    #[Locked]
    public array $verificationDetails = [];

    public string $verificationStream = 'dracs_death';

    #[Locked]
    public bool $showUpdateModal = false;

    public bool $isSyncing = false;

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

    public function mount(LegalEntity $legalEntity, Party $party): void
    {
        $this->legalEntity = $legalEntity;
        $this->party = $party;
        $this->dictionaries = dictionary()->basics()
            ->getMultipleFormatted([VerificationStatus::DICTIONARY, VerificationStatus::REASONS_DICTIONARY], onlyActive: false)
            ->toArray();
        $this->loadVerificationDetails();
        $this->status = VerificationStatus::VERIFIED->value;

        $previous = url()->previous();
        $current = request()->url();

        if ($previous !== $current && str_contains($previous, '/party-verification')) {
            $this->backUrl = $previous;
        } else {
            $this->backUrl = route('party.verification.index', ['legalEntity' => $legalEntity->id]);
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
     * Loads the stored verification of the party; the first opening requests it from eHealth when none is stored yet.
     *
     * @return void
     */
    public function loadVerificationDetails(): void
    {
        $this->party->load('verificationDetails');

        if ($this->party->verificationDetails->isEmpty() && $this->party->uuid) {
            try {
                $this->processPartyVerificationDetail(
                    $this->party->uuid,
                    EHealth::party()->getDetails($this->party->uuid),
                    $this->legalEntity
                );
                $this->party->refresh()->load('verificationDetails');
            } catch (Throwable $e) {
                Log::warning('Failed to load party verification details', [
                    'party_uuid' => $this->party->uuid,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $stored = $this->party->verificationDetails->keyBy(
            static fn (PartyVerificationDetail $detail): string => $detail->source->value
        );

        $this->verificationDetails = [
            'verification_status' => $this->party->verification_status,
            'synced_at' => $stored->max('updated_at')?->format(config('app.date_format') . ' H:i'),
            'details' => collect(VerificationDirection::values())
                ->filter(static fn (string $source): bool => $stored->has($source))
                ->mapWithKeys(static fn (string $source): array => [
                    $source => [
                        'verification_status' => $stored[$source]->verificationStatus->value,
                        'verification_reason' => $stored[$source]->verificationReason,
                        'verification_comment' => $stored[$source]->verificationComment,
                        'result' => $stored[$source]->result,
                        'status' => $stored[$source]->status,
                    ],
                ])
                ->all(),
        ];
    }

    /**
     * Force-sync one party verification via GET /api/parties/{uuid}/verification.
     * Stores the validated response and shows the stored verification.
     */
    public function syncOne(): void
    {
        $this->authorize('syncVerification', Party::class);

        if ($this->isSyncing) {
            return;
        }

        if (!$this->party->uuid) {
            $this->dispatch('flashMessage', [
                'message' => __('party_verification.messages.sync_one_missing_uuid'),
                'type' => 'error',
            ]);

            return;
        }

        $this->isSyncing = true;

        try {
            Log::info('[PartyVerify SyncOne] Started', [
                'party_uuid' => $this->party->uuid,
                'legal_entity_id' => $this->legalEntity->id,
            ]);

            $response = EHealth::party()->getDetails($this->party->uuid);

            $this->processPartyVerificationDetail($this->party->uuid, $response, $this->legalEntity);

            $this->party->refresh();
            $this->loadVerificationDetails();

            $this->dispatch('flashMessage', [
                'message' => __('party_verification.messages.sync_one_success'),
                'type' => 'success',
            ]);
        } catch (Throwable $e) {
            Log::error('[PartyVerify SyncOne] ERROR: ' . $e->getMessage(), [
                'party_uuid' => $this->party->uuid,
                'trace' => $e->getTraceAsString(),
            ]);

            $this->dispatch('flashMessage', [
                'message' => __('party_verification.messages.sync_one_failed', [
                    'error' => $e->getMessage(),
                ]),
                'type' => 'error',
            ]);
        } finally {
            $this->isSyncing = false;
        }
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

    public function updateStatus(): void
    {
        $this->authorize('updateVerification', $this->party);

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
        ]);

        if (!$this->canUpdateVerification) {
            $this->dispatch('flashMessage', [
                'message' => __('party_verification.update_unavailable_reason'),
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
                'party_uuid' => $this->party->uuid,
                'payload' => $payload,
            ]);

            $response = EHealth::party()->update($this->party->uuid, $payload);

            $this->processPartyVerificationDetail($this->party->uuid, $response, $this->legalEntity);

            $this->party->refresh();
            $this->loadVerificationDetails();

            $this->closeUpdateModal();

            $this->dispatch('flashMessage', [
                'message' => __('party_verification.messages.update_success'),
                'type' => 'success',
            ]);

        } catch (EHealthValidationException $e) {
            Log::error('[PARTY UPDATE VALIDATION ERROR]', [
                'party_uuid' => $this->party->uuid,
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
                'party_uuid' => $this->party->uuid,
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

        } catch (\Throwable $e) {
            Log::error('[PARTY UPDATE SYSTEM ERROR]', [
                'party_uuid' => $this->party->uuid,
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
