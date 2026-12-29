<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\Api\ContractRequest as ApiContractRequest;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Enums\JobStatus;
use App\Models\LegalEntity;
use App\Models\User;
use App\Repositories\Repository;
use App\Traits\BatchLegalEntityQueries;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Queue\Middleware\RateLimited;

class ContractRequestSync extends EHealthJob
{
    use BatchLegalEntityQueries;

    public const string BATCH_NAME = 'ContractRequestSync';
    public const string SCOPE_REQUIRED = 'contract_request:read';
    public const string ENTITY = LegalEntity::ENTITY_CONTRACT_REQUEST;

    protected string $contractType;

    /**
     * Override constructor to accept contractType.
     */
    public function __construct(
        LegalEntity $legalEntity,
        ?EHealthJob $nextEntity = null,
        bool $isFirstLogin = false,
        ?User $user = null,
        string $contractType = 'REIMBURSEMENT',
        int $page = 1,
        bool $standalone = false,
    ) {
        parent::__construct($legalEntity, $nextEntity, $isFirstLogin, $page, $standalone);

        // 2.Initialize our specific properties
        $this->contractType = $contractType;

        // 3. Manually assign a user, since the parent constructor does not accept it,
        // But we need it to get a token ($user property is in the parent class or third)
        if ($user) {
            $this->user = $user;
        }
    }

    /**
     * Get data from EHealth API (Contract Requests) resolving the class via app().
     */
    protected function sendRequest(string $token): PromiseInterface|EHealthResponse
    {
        return app(ApiContractRequest::class)
            ->withToken($token)
            ->getMany($this->contractType, [
                'contractor_legal_entity_id' => $this->legalEntity->uuid,
                'page' => $this->page,
            ]);
    }

    /**
     * Inside ContractRequestSync.php -> processResponse()
     */
    protected function processResponse(?EHealthResponse $response): void
    {
        $validatedData = $response?->validate();

        if (!empty($validatedData)) {
            foreach ($validatedData as $item) {
                // Add PARTIAL status to the item before saving
                $item['sync_status'] = JobStatus::PARTIAL->value;
                Repository::contractRequest()->saveFromEHealth($item, $this->contractType);
            }
        }
    }

    protected function getAdditionalMiddleware(): array
    {
        return [
            new RateLimited('ehealth-contract-request-get')
        ];
    }

    protected function nextPageJob(): static
    {
        $job = parent::nextPageJob();
        $job->contractType = $this->contractType;

        return $job;
    }

    protected function getNextEntityJob(): ?EHealthJob
    {
        // The index has already fetched page one of both types. Only continue the unfinished lists.
        if ($this->nextEntity instanceof self) {
            return $this->nextEntity;
        }

        if (!$this->standalone && $this->contractType === 'CAPITATION') {
            return new self(
                $this->legalEntity,
                $this->nextEntity,
                $this->isFirstLogin,
                $this->user,
                'REIMBURSEMENT'
            );
        }

        $nextJob = $this->nextEntity ?? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin);

        return $this->getContractRequestDetailsStartJob($this->legalEntity, $nextJob);
    }
}
