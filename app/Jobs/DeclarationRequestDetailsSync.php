<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\Api\Responses\Collections\DeclarationRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Dto\DeclarationRequest\Model as DeclarationRequestData;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Models\DeclarationRequest;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use App\Traits\BatchLegalEntityQueries;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Throwable;

class DeclarationRequestDetailsSync extends EHealthJob
{
    use BatchLegalEntityQueries;
    use Dispatchable;
    use SerializesModels;

    protected const int RATE_LIMIT_DELAY = 4;

    public const string BATCH_NAME = 'DeclarationRequestDetailsSync';

    public const string SCOPE_REQUIRED = 'declaration_request:read';

    public const string ENTITY = LegalEntity::ENTITY_DECLARATION;

    public function __construct(
        public DeclarationRequest $declarationRequest,
        public ?LegalEntity $legalEntity,
        protected ?EHealthJob $nextEntity = null,
        public bool $standalone = false,
    ) {
        parent::__construct(legalEntity: $legalEntity, nextEntity: $nextEntity, standalone: $standalone);
    }

    /**
     * Get declaration request data from EHealth API
     *
     * @param  string  $token
     * @return PromiseInterface|EHealthResponse|null
     * @throws EHealthConnectionException
     */
    protected function sendRequest(string $token): PromiseInterface|EHealthResponse|null
    {
        return EHealth::declarationRequest()->withToken($token)->get(uuid: $this->declarationRequest->uuid);
    }

    /**
     * Store or update all the declaration request data in the database
     *
     * @param  EHealthResponse|null  $response
     * @throws Throwable
     */
    protected function processResponse(?EHealthResponse $response): void
    {
        if ($response === null) {
            return;
        }

        $validated = $response->validate()->all();

        $data = objectMapper()->map(
            new DeclarationRequestDetails(
                $response->map(
                    $validated,
                    $this->declarationRequest,
                    $this->legalEntity,
                ),
            ),
            DeclarationRequestData::class,
        );

        Repository::declarationRequest()->syncDetails(
            $data,
            $this->declarationRequest,
            $validated['data_to_be_signed']['person'] ?? null,
            $response->getUrgent(),
        );
    }

    /**
     * Get additional middleware configurations for the job.
     *
     * @return array Returns an array of middleware configurations to be applied to the job
     */
    protected function getAdditionalMiddleware(): array
    {
        return [
            new RateLimited('ehealth-declaration-request-get'),
        ];
    }

    // Get next entity job if needed
    protected function getNextEntityJob(): ?EHealthJob
    {
        return $this->standalone || !$this->nextEntity
            ? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin)
            : $this->nextEntity;
    }
}
