<?php

declare(strict_types=1);

namespace App\Livewire\Party;

use App\Classes\eHealth\EHealth;
use App\Dto\Employee\Model as EmployeeData;
use App\Enums\Party\DracsDeathVerificationReason;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Jobs\PartyUuidSync;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Notifications\SyncNotification;
use App\Repositories\Repository;
use App\Services\Party\PartyVerificationCache;
use App\Traits\ProcessesPartyVerificationResponses;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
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
    public string $status = 'VERIFIED';

    public string $reason = '';

    public string $comment = '';
    public string $backUrl = '';

    public function mount(LegalEntity $legalEntity, Party $party): void
    {
        $this->legalEntity = $legalEntity;
        $this->party = $party;
        $this->loadVerificationDetails();
        $this->status = 'VERIFIED';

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

        return $deathStatus === 'NOT_VERIFIED';
    }

    /**
     * Loads and filters verification details for the party from the eHealth API.
     *
     * @return void
     */
    public function loadVerificationDetails(): void
    {
        try {
            $response = EHealth::party()->getDetails($this->party->uuid);
            $data = is_array($response) ? $response : $response->json();

            $allowedStreams = ['drfo', 'dracs_death', 'dms_passport'];

            if (!empty($data['data']['details']) && is_array($data['data']['details'])) {
                $data['data']['details'] = array_filter(
                    $data['data']['details'],
                    static fn ($key) => in_array($key, $allowedStreams, true),
                    ARRAY_FILTER_USE_KEY
                );
            } elseif (!empty($data['details']) && is_array($data['details'])) {
                $data['details'] = array_filter(
                    $data['details'],
                    static fn ($key) => in_array($key, $allowedStreams, true),
                    ARRAY_FILTER_USE_KEY
                );
            }

            $this->verificationDetails = $data['data'] ?? $data;

            if (filled(data_get($this->verificationDetails, 'verification_status'))) {
                PartyVerificationCache::put($this->party->uuid, $this->verificationDetails);
            }
        } catch (\Throwable $e) {
            $this->verificationDetails = [];
        }
    }

    /**
     * Force-sync one party verification via GET /api/parties/{uuid}/verification.
     * Same pattern as EmployeeRequestIndex::syncOne / PartyVerify::updateStatus:
     * perform eHealth call, persist, then reload UI via loadVerificationDetails().
     */
    public function syncOne(): void
    {
        $this->authorize('syncVerification', Party::class);

        if ($this->isSyncing) {
            return;
        }

        $resolved = $this->party->uuid ? true : $this->resolveMissingPartyUuid();

        if ($resolved === null) {
            $this->dispatch('flashMessage', [
                'message' => __('party_verification.messages.sync_one_uuid_queued'),
                'type' => 'info',
            ]);

            return;
        }

        if (!$resolved) {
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

            $payload = $response->json();
            $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

            if (is_array($data)) {
                PartyVerificationCache::put($this->party->uuid, $data);
            }

            $this->loadVerificationDetails();
            $this->party->refresh();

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

    /**
     * Fills a missing party uuid from Get Employee details of the latest position in the legal entity,
     * then from the first page of Get Employees list by tax_id when it is the last page and contains exactly
     * one unused party uuid. The remaining pages are searched by PartyUuidSync in the background.
     *
     * @return bool|null True when the party uuid is filled, null when the search continues in the background.
     */
    protected function resolveMissingPartyUuid(): ?bool
    {
        try {
            $employee = $this->party->employees()
                ->filterByLegalEntityId($this->legalEntity->id)
                ->latest('id')
                ->first();

            if ($employee) {
                try {
                    $details = EHealth::employee()->getDetails($employee->uuid, groupByEntities: true)->validate();

                    DB::transaction(static function () use ($employee, $details): void {
                        Repository::employee()->updateEmployeeData(
                            $employee,
                            objectMapper()->map($details['employee'], EmployeeData::class)
                        );

                        Repository::employee()->updateDetails(
                            $employee,
                            $details['party'],
                            $details['documents'],
                            $details['phones'],
                            $details['educations'] ?? null,
                            $details['specialities'] ?? null,
                            $details['qualifications'] ?? null,
                            $details['scienceDegree'] ?? null
                        );
                    });

                    $this->party->refresh();

                    if (filled($this->party->uuid)) {
                        return true;
                    }
                } catch (EHealthConnectionException|EHealthValidationException|EHealthResponseException $e) {
                    Log::warning('[PartyVerify SyncOne] Employee details lookup failed', [
                        'party_id' => $this->party->id,
                        'employee_uuid' => $employee->uuid,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $taxId = $this->party->taxId;
            if (blank($taxId)) {
                return false;
            }

            $response = EHealth::employee()->getMany(['tax_id' => $taxId, 'legal_entity_id' => $this->legalEntity->uuid], 1);
            $partyUuids = collect($response->validate())->pluck('party.uuid')->filter()->unique()->values();

            if ($partyUuids->count() <= 1 && $response->isNotLast()) {
                Bus::batch([new PartyUuidSync($this->party, $this->legalEntity, $taxId, $partyUuids->all())])
                    ->name(PartyUuidSync::BATCH_NAME)
                    ->withOption('legal_entity_id', $this->legalEntity->id)
                    ->withOption('token', Crypt::encryptString(session()->get(config('ehealth.api.oauth.bearer_token'))))
                    ->withOption('user', Auth::user())
                    ->withOption('sync_entity', LegalEntity::ENTITY_PARTY_VERIFICATION)
                    ->onQueue('sync')
                    ->dispatch();

                Auth::user()->notify(new SyncNotification(LegalEntity::ENTITY_PARTY_VERIFICATION, 'started'));

                return null;
            }

            if ($partyUuids->count() !== 1 || Party::whereUuid($partyUuids->first())->exists()) {
                return false;
            }

            $filled = Party::whereKey($this->party->id)
                ->whereNull('uuid')
                ->whereTaxId($taxId)
                ->update(['uuid' => $partyUuids->first()]);

            $this->party->refresh();

            return $filled === 1;
        } catch (EHealthConnectionException|EHealthValidationException|EHealthResponseException $e) {
            Log::warning('[PartyVerify SyncOne] Party UUID resolution failed in eHealth', [
                'party_id' => $this->party->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        } catch (Throwable $e) {
            Log::error('[PartyVerify SyncOne] Party UUID resolution failed', [
                'party_id' => $this->party->id,
                'error' => $e->getMessage(),
            ]);

            return false;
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

        $this->status = 'VERIFIED';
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
        $this->status = 'VERIFIED';
        $this->resetErrorBag();
    }

    public function updateStatus(): void
    {
        $this->authorize('updateVerification', $this->party);

        $this->status = 'VERIFIED';
        $this->verificationStream = 'dracs_death';

        $normalizedReason = DracsDeathVerificationReason::tryFromLegacy($this->reason);
        if ($normalizedReason !== null) {
            $this->reason = $normalizedReason->value;
        }

        $this->validate([
            'verificationStream' => 'required|string|in:dracs_death',
            'status' => 'required|string|in:VERIFIED',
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
                    'verification_status' => 'VERIFIED',
                    'verification_reason' => $this->reason,
                    'verification_comment' => filled($this->comment) ? $this->comment : null,
                ]),
            ];

            Log::channel('e_health_errors')->info('[PARTY UPDATE PAYLOAD]', [
                'party_uuid' => $this->party->uuid,
                'payload' => $payload,
            ]);

            EHealth::party()->update($this->party->uuid, $payload);

            $this->loadVerificationDetails();

            $overallStatus = data_get($this->verificationDetails, 'verification_status');
            if ($overallStatus) {
                $this->party->update(['verification_status' => $overallStatus]);
            }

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
