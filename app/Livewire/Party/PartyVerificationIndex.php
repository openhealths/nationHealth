<?php

declare(strict_types=1);

namespace App\Livewire\Party;

use App\Auth\EHealth\Services\TokenStorage;
use App\Classes\eHealth\EHealth;
use App\Enums\JobStatus;
use App\Enums\Party\VerificationDirection;
use App\Enums\Party\VerificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Jobs\PartyVerificationDetailsUpsert;
use App\Jobs\PartyVerificationSync;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Services\Party\PartyVerificationBulkAccess;
use App\Services\Party\PartyVerificationCache;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\ProcessesPartyVerificationResponses;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;
use App\Notifications\SyncNotification;

class PartyVerificationIndex extends Component
{
    use AuthorizesRequests;
    use BatchLegalEntityQueries;
    use ProcessesPartyVerificationResponses;
    use WithPagination;

    protected const int PER_PAGE = 20;

    public LegalEntity $legalEntity;

    public string $dracsDeathStatus = '';

    public bool $isSyncing = false;

    public bool $canBulkSync = false;

    public bool $canDetailsSync = false;

    /**
     * Labels of the party verification status dictionary keyed by dictionary name.
     *
     * @var array<string, array<string, string>>
     */
    public array $dictionaries = [];

    public function updatedDracsDeathStatus(): void
    {
        $this->resetPage();
    }

    public function mount(LegalEntity $legalEntity): void
    {
        $this->legalEntity = $legalEntity;
        $this->dictionaries = dictionary()->basics()
            ->getMultipleFormatted([VerificationStatus::DICTIONARY], onlyActive: false)
            ->toArray();
        $this->refreshSyncCapabilities();
    }

    public function sync(): void
    {
        $this->authorize('syncVerification', Party::class);

        if ($this->isSyncing) {
            return;
        }

        $this->refreshSyncCapabilities();

        $user = Auth::user();

        if (!$user || (!$this->canBulkSync && !$this->canDetailsSync)) {
            $this->notifyFlash(__('party_verification.messages.sync_requires_details_or_read'), 'error');

            return;
        }

        $this->isSyncing = true;

        try {
            $token = session()->get(config('ehealth.api.oauth.bearer_token'));

            if (!$token) {
                $this->notifyFlash(__('party_verification.messages.sync_requires_ehealth_session'), 'error');

                return;
            }

            if ($this->canBulkSync) {
                $this->syncViaBulkList($user, $token);

                return;
            }

            $this->syncViaDetails($user, $token);
        } catch (Throwable $e) {
            Log::error('Party verification sync failed while processing the eHealth response.', [
                'error' => $e->getMessage(),
                'exception' => $e::class,
                'legal_entity_id' => $this->legalEntity->id,
            ]);
            $this->legalEntity->setEntityStatus(JobStatus::FAILED, LegalEntity::ENTITY_PARTY_VERIFICATION);
            $this->notifyFlash(__('party_verification.messages.sync_failed'), 'error');
        } finally {
            $this->isSyncing = false;
        }
    }

    /**
     * Economical bulk path: sync page 1 of getMany now, queue remaining pages.
     */
    private function syncViaBulkList($user, string $token): void
    {
        $this->legalEntity->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_PARTY_VERIFICATION);

        try {
            // LE comes from the OAuth token; the list schema rejects legal_entity_id as an additional property.
            $firstStatus = VerificationStatus::LIST_FILTER_STATUSES[0];
            $response = EHealth::party()->getMany(['verification_status' => $firstStatus->value], 1);
            $eHealthStatuses = $response->map($response->validate());
        } catch (EHealthConnectionException $e) {
            Log::error('Party verification bulk sync failed: no connection.', ['error' => $e->getMessage()]);
            $this->legalEntity->setEntityStatus(JobStatus::FAILED, LegalEntity::ENTITY_PARTY_VERIFICATION);
            $this->notifyFlash(__('errors.ehealth.messages.no_connection'), 'error');

            return;
        } catch (EHealthValidationException|EHealthResponseException $e) {
            Log::error('Party verification bulk sync failed: API error.', [
                'error' => $e->getMessage(),
                'code' => $e->getCode(),
            ]);
            $this->legalEntity->setEntityStatus(JobStatus::FAILED, LegalEntity::ENTITY_PARTY_VERIFICATION);
            $this->notifyFlash(__('party_verification.messages.sync_failed'), 'error');

            return;
        }

        $this->processPartyVerificationResponse($eHealthStatuses, $this->legalEntity);

        foreach ($eHealthStatuses as $partyUuid => $item) {
            PartyVerificationCache::put($partyUuid, $item);
        }

        PartyVerificationBulkAccess::markSynced($this->legalEntity);

        $nextJob = $response->isNotLast()
            ? new PartyVerificationSync(
                legalEntity: $this->legalEntity,
                page: 2,
                standalone: true,
                verificationStatus: $firstStatus
            )
            : new PartyVerificationSync(
                legalEntity: $this->legalEntity,
                standalone: true,
                verificationStatus: VerificationStatus::LIST_FILTER_STATUSES[1]
            );

        Bus::batch([$nextJob])
            ->name('Party Verification Status Sync')
            ->withOption('legal_entity_id', $this->legalEntity->id)
            ->withOption('token', Crypt::encryptString($token))
            ->withOption('user', $user)
            ->withOption('sync_entity', LegalEntity::ENTITY_PARTY_VERIFICATION)
            ->onQueue('sync')
            ->dispatch();

        $this->notifyFlash(__('party_verification.messages.sync_page_done'));

        Auth::user()->notify(new SyncNotification('party_verification', 'started'));
    }

    /**
     * Fallback when token has party_verification:details but not :read (e.g. ADMIN).
     * Syncs first N parties via getDetails, queues the rest.
     */
    private function syncViaDetails($user, string $token): void
    {
        $parties = $this->localPartiesQuery()->get();
        $pageSize = max(1, (int) config('ehealth.party_verification.details_sync_page_size', 50));
        $firstPage = $parties->take($pageSize);
        $remaining = $parties->slice($pageSize)->values();

        $this->legalEntity->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_PARTY_VERIFICATION);

        foreach ($firstPage as $party) {
            try {
                $response = EHealth::party()->getDetails($party->uuid);
                $this->processPartyVerificationDetail($party->uuid, $response, $this->legalEntity);

                $payload = $response->json();
                $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

                if (is_array($data)) {
                    PartyVerificationCache::put($party->uuid, $data);
                }
            } catch (Throwable $e) {
                Log::warning('Failed to fetch party verification details during sync', [
                    'party_uuid' => $party->uuid,
                    'error' => $e->getMessage(),
                    'user_id' => Auth::id(),
                ]);
            }
        }

        $startJob = $this->getPartyVerificationDetailsStartJob($this->legalEntity, $remaining);

        if ($startJob instanceof PartyVerificationDetailsUpsert) {
            Bus::batch([$startJob])
                ->name('Party Verification Details Sync')
                ->withOption('legal_entity_id', $this->legalEntity->id)
                ->withOption('token', Crypt::encryptString($token))
                ->withOption('user', $user)
                ->withOption('sync_entity', LegalEntity::ENTITY_PARTY_VERIFICATION)
                ->onQueue('sync')
                ->dispatch();

            $this->notifyFlash(__('party_verification.messages.sync_page_done'));

            return;
        }

        $this->legalEntity->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_PARTY_VERIFICATION);
        $this->notifyFlash(__('party_verification.messages.sync_success'));
    }

    public function render(): View
    {
        $this->refreshSyncCapabilities();

        return view('livewire.party.party-verification-index', [
            'verifications' => match (true) {
                $this->canBulkSync => $this->verificationsFromList(),
                $this->canDetailsSync => $this->verificationsFromDetails(),
                default => $this->paginateItems(collect()),
            },
        ]);
    }

    /**
     * Request every page of the eHealth party verification list for each verification status and paginate the filtered result.
     *
     * @return LengthAwarePaginator
     */
    protected function verificationsFromList(): LengthAwarePaginator
    {
        $statuses = [];

        try {
            foreach (VerificationStatus::LIST_FILTER_STATUSES as $verificationStatus) {
                $page = 1;

                do {
                    $response = EHealth::party()->getMany(['verification_status' => $verificationStatus->value], $page);
                    $statuses += $response->map($response->validate());
                    $page++;
                } while ($response->isNotLast());
            }
        } catch (EHealthConnectionException $e) {
            $this->flashLoadError(__('errors.ehealth.messages.no_connection'), $e);

            return $this->paginateItems(collect());
        } catch (EHealthValidationException|EHealthResponseException $e) {
            $this->flashLoadError(__('party_verification.messages.load_failed'), $e);

            return $this->paginateItems(collect());
        }

        $parties = Party::query()->whereIn('uuid', array_keys($statuses))->get()->keyBy('uuid');

        $items = collect($statuses)
            ->map(fn (array $item, string $partyUuid) => [
                'party_id' => $partyUuid,
                'party_name' => $parties->get($partyUuid)?->fullName ?? $partyUuid,
                'local_id' => $parties->get($partyUuid)?->id,
                'verification_status' => $item['verification_status'],
                'details' => $item['details'] ?? [],
            ])
            ->sortBy('party_name')
            ->values();

        return $this->paginateItems($this->filterByDracsDeath($items));
    }

    /**
     * Request eHealth verification details for each party on the current page of the legal entity parties.
     *
     * @return LengthAwarePaginator
     */
    protected function verificationsFromDetails(): LengthAwarePaginator
    {
        $parties = $this->localPartiesQuery()->paginate(self::PER_PAGE);

        try {
            $items = $parties->getCollection()->map(fn (Party $party) => [
                'party_id' => $party->uuid,
                'party_name' => $party->fullName,
                'local_id' => $party->id,
                ...$this->requestVerificationDetails($party),
            ]);
        } catch (EHealthConnectionException $e) {
            $this->flashLoadError(__('errors.ehealth.messages.no_connection'), $e);

            return $this->paginateItems(collect());
        }

        return $parties->setCollection($this->filterByDracsDeath($items));
    }

    /**
     * Request the verification status and directions of one party from eHealth.
     *
     * @param  Party  $party
     * @return array{verification_status: string, details: array<string, array<string, mixed>>}
     * @throws EHealthConnectionException
     */
    protected function requestVerificationDetails(Party $party): array
    {
        try {
            $response = EHealth::party()->getDetails($party->uuid);
            $data = $response->validate();
        } catch (EHealthResponseException|ValidationException $e) {
            Log::warning('Failed to load party verification details from eHealth.', [
                'party_uuid' => $party->uuid,
                'error' => $e->getMessage(),
            ]);

            return ['verification_status' => '-', 'details' => []];
        }

        return [
            'verification_status' => $data['verification_status'],
            'details' => $data['details'],
        ];
    }

    /**
     * Keep the items whose DRACS death direction has the selected status.
     *
     * @param  Collection  $items
     * @return Collection
     */
    protected function filterByDracsDeath(Collection $items): Collection
    {
        if ($this->dracsDeathStatus === '') {
            return $items;
        }

        return $items
            ->filter(fn (array $item) => ($item['details'][VerificationDirection::DRACS_DEATH->value]['verification_status'] ?? null) === $this->dracsDeathStatus)
            ->values();
    }

    /**
     * Paginate verification items for the current page.
     *
     * @param  Collection  $items
     * @return LengthAwarePaginator
     */
    protected function paginateItems(Collection $items): LengthAwarePaginator
    {
        return new LengthAwarePaginator(
            $items->forPage($this->getPage(), self::PER_PAGE)->values(),
            $items->count(),
            self::PER_PAGE,
            $this->getPage(),
            ['path' => request()->url()]
        );
    }

    /**
     * Log a failed eHealth verification request and flash the error message.
     *
     * @param  string  $message
     * @param  Throwable  $exception
     * @return void
     */
    protected function flashLoadError(string $message, Throwable $exception): void
    {
        Log::error('Failed to load party verification statuses from eHealth.', [
            'error' => $exception->getMessage(),
            'exception' => $exception::class,
            'legal_entity_id' => $this->legalEntity->id,
        ]);

        session()->flash('error', $message);
    }

    private function localPartiesQuery()
    {
        return Party::query()
            ->whereHas(
                'employees',
                fn ($query) => $query->where('legal_entity_id', $this->legalEntity->id)
            )
            ->whereNotNull('uuid')
            ->orderBy('last_name')
            ->orderBy('first_name');
    }

    private function refreshSyncCapabilities(): void
    {
        $scopes = app(TokenStorage::class)->getTokenScopes();
        $this->canBulkSync = PartyVerificationBulkAccess::canBulkSync($scopes);
        $this->canDetailsSync = PartyVerificationBulkAccess::canDetailsSync($scopes);
    }

    /**
     * Livewire requests do not reliably surface session flashes in the layout toast —
     * use the same flashMessage event as other index sync actions.
     */
    private function notifyFlash(string $message, string $type = 'success'): void
    {
        $this->dispatch('flashMessage', [
            'message' => $message,
            'type' => $type,
        ]);
    }
}
