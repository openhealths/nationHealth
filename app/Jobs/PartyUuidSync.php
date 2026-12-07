<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Continues the search of a missing party uuid in Get Employees list by tax_id from the second page.
 * Each page job carries the party uuids found on the previous pages and stops on the second distinct uuid.
 * A single unused uuid is filled after the last page and the party verification is synced by PartyVerificationDetailsUpsert.
 */
class PartyUuidSync extends EHealthJob
{
    use SerializesModels;

    public const string BATCH_NAME = 'PartyUuidSync';

    public const string SCOPE_REQUIRED = 'employee:read';

    public const string ENTITY = LegalEntity::ENTITY_PARTY_VERIFICATION;

    /**
     * @param  Party  $party
     * @param  LegalEntity|null  $legalEntity
     * @param  list<string>  $partyUuids  Party uuids found on the previous pages.
     * @param  int  $page
     */
    public function __construct(
        public Party $party,
        public ?LegalEntity $legalEntity,
        public array $partyUuids = [],
        int $page = 2,
    ) {
        parent::__construct(legalEntity: $legalEntity, page: $page, standalone: true);
    }

    /**
     * Requests one page and schedules the next page or the verification sync.
     *
     * @return void
     */
    public function handle(): void
    {
        $batch = $this->batch();

        if ($batch === null || $batch->cancelled()) {
            return;
        }

        $this->token = Crypt::decryptString($batch->options['token'] ?? '');

        $this->processResponse($this->sendRequest($this->token));
    }

    /**
     * @param  string  $token
     * @return PromiseInterface|EHealthResponse|null
     */
    protected function sendRequest(string $token): PromiseInterface|EHealthResponse|null
    {
        return EHealth::employee()
            ->withToken($token)
            ->getMany(['tax_id' => $this->party->taxId, 'legal_entity_id' => $this->legalEntity->uuid], $this->page);
    }

    /**
     * @param  EHealthResponse|null  $response
     * @return void
     */
    protected function processResponse(?EHealthResponse $response): void
    {
        if ($response === null) {
            return;
        }

        $partyUuids = collect($this->partyUuids)
            ->merge(collect($response->validate())->pluck('party.uuid')->filter())
            ->unique()
            ->values();

        if ($partyUuids->count() <= 1 && $response->isNotLast()) {
            $this->batch()->add([
                new self($this->party, $this->legalEntity, $partyUuids->all(), $this->page + 1)
                    ->delay(now()->addSeconds(self::RATE_LIMIT_DELAY)),
            ]);

            return;
        }

        $this->party->refresh();

        if (filled($this->party->uuid)) {
            return;
        }

        if ($partyUuids->count() !== 1 || Party::whereUuid($partyUuids->first())->exists()) {
            Log::warning('[PartyUuidSync] Party uuid is ambiguous or already used', [
                'party_id' => $this->party->id,
                'legal_entity_id' => $this->legalEntity->id,
                'party_uuids' => $partyUuids->count(),
            ]);

            $this->sendEntityNotification(static::ENTITY, 'failed');

            return;
        }

        $this->party->update(['uuid' => $partyUuids->first()]);

        $this->batch()->add([new PartyVerificationDetailsUpsert($this->party, $this->legalEntity, standalone: true)]);
    }

    /**
     * @return array
     */
    protected function getAdditionalMiddleware(): array
    {
        return [new RateLimited('ehealth-employee-get')];
    }
}
