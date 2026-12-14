<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Enums\Party\VerificationStatus;
use App\Models\LegalEntity;
use App\Services\Party\PartyVerificationBulkAccess;
use App\Services\Party\PartyVerificationCache;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\ProcessesPartyVerificationResponses;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Log;
use Throwable;

class PartyVerificationSync extends EHealthJob
{
    use BatchLegalEntityQueries;
    use ProcessesPartyVerificationResponses;

    public const string BATCH_NAME = 'PartyVerificationFullSync';

    public const string SCOPE_REQUIRED = PartyVerificationBulkAccess::BULK_SCOPE;

    public const string ENTITY = LegalEntity::ENTITY_PARTY_VERIFICATION;

    /**
     * @param  LegalEntity|null  $legalEntity
     * @param  EHealthJob|null  $nextEntity
     * @param  bool  $isFirstLogin
     * @param  int  $page
     * @param  bool  $standalone
     * @param  VerificationStatus  $verificationStatus  Value of the verification_status filter requested by this job.
     */
    public function __construct(
        ?LegalEntity $legalEntity = null,
        ?EHealthJob $nextEntity = null,
        bool $isFirstLogin = false,
        int $page = 1,
        bool $standalone = false,
        protected VerificationStatus $verificationStatus = VerificationStatus::VERIFIED
    ) {
        parent::__construct($legalEntity, $nextEntity, $isFirstLogin, $page, $standalone);
    }

    /**
     * Bulk sync via GET /api/parties/verifications (party_verification:read).
     */
    protected function sendRequest(string $token): PromiseInterface|EHealthResponse|null
    {
        // LE is taken from the OAuth token; GET /parties/verifications rejects legal_entity_id as additional property.
        return EHealth::party()
            ->withToken($token)
            ->getMany(['verification_status' => $this->verificationStatus->value], $this->page);
    }

    protected function processResponse(?EHealthResponse $response): void
    {
        if ($response === null) {
            return;
        }

        $eHealthStatuses = $response->map($response->validate());

        $this->processPartyVerificationResponse($eHealthStatuses, $this->legalEntity);

        foreach ($eHealthStatuses as $partyUuid => $item) {
            PartyVerificationCache::put($partyUuid, $item);
        }
    }

    protected function getAdditionalMiddleware(): array
    {
        return [new RateLimited('ehealth-party-verification-get')];
    }

    /**
     * Handle a job failure.
     */
    public function failed(Throwable|null $exception): void
    {
        Log::error('Job [PartyVerificationSync] failed.', [
            'legal_entity_id' => $this->legalEntity->id ?? 'unknown',
            'error' => $exception?->getMessage(),
            'trace' => $exception?->getTraceAsString(),
        ]);

        parent::failed($exception);
    }

    /**
     * Create the job for the next page of the same verification status.
     *
     * @return static
     */
    protected function nextPageJob(): static
    {
        return new static(
            legalEntity: $this->legalEntity,
            nextEntity: $this->nextEntity,
            isFirstLogin: $this->isFirstLogin,
            page: $this->page + 1,
            standalone: $this->standalone,
            verificationStatus: $this->verificationStatus
        );
    }

    /**
     * Get the job for the next verification status, or the next entity job after the last status.
     *
     * @return EHealthJob|null
     */
    protected function getNextEntityJob(): ?EHealthJob
    {
        $statuses = VerificationStatus::LIST_FILTER_STATUSES;
        $nextStatus = $statuses[array_search($this->verificationStatus, $statuses, true) + 1] ?? null;

        if ($nextStatus instanceof VerificationStatus) {
            return new static(
                legalEntity: $this->legalEntity,
                nextEntity: $this->nextEntity,
                isFirstLogin: $this->isFirstLogin,
                standalone: $this->standalone,
                verificationStatus: $nextStatus
            );
        }

        return $this->standalone || !$this->nextEntity
            ? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin)
            : $this->nextEntity;
    }
}
