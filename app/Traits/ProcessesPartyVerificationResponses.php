<?php

declare(strict_types=1);

namespace App\Traits;

use App\Classes\eHealth\Api\Responses\Collections\PartyVerificationDetails;
use App\Classes\eHealth\Api\Responses\Collections\PartyVerificationGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\Party\Verification as VerificationData;
use App\Enums\Party\VerificationStatus;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Notifications\PartyVerificationStatusChanged;
use App\Repositories\Repository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

trait ProcessesPartyVerificationResponses
{
    /**
     * Stores a page of party verifications from GET /api/parties/verifications (party_verification:read).
     * An item is matched to the party of its employee within the legal entity, or by its party id.
     * An item whose party id differs from the party of its local employee is skipped.
     *
     * @param  PartyVerificationGetMany  $verifications  Validated page of the list response.
     * @param  LegalEntity  $legalEntity  The legal entity context.
     * @return void
     */
    private function processPartyVerificationResponse(PartyVerificationGetMany $verifications, LegalEntity $legalEntity): void
    {
        $verifications = $verifications->toBase()->map(
            static fn (PartyVerificationDetails $details): VerificationData => objectMapper()->map($details, VerificationData::class)
        );

        $employeePartyUuids = Employee::where('legal_entity_id', $legalEntity->id)
            ->whereIn('uuid', $verifications->pluck('employeeUuid')->filter())
            ->with('party:id,uuid')
            ->get()
            ->mapWithKeys(static fn (Employee $employee): array => [$employee->uuid => $employee->party?->uuid])
            ->filter();

        $verifications = $verifications
            ->reject(static function (VerificationData $data) use ($employeePartyUuids): bool {
                $employeePartyUuid = $employeePartyUuids->get($data->employeeUuid);

                if ($employeePartyUuid === null || $data->partyUuid === null || $employeePartyUuid === $data->partyUuid) {
                    return false;
                }

                Log::warning('Party verification item skipped: party_id differs from the local employee party.', [
                    'employee_id' => $data->employeeUuid,
                    'party_id' => $data->partyUuid,
                    'local_party_id' => $employeePartyUuid,
                ]);

                return true;
            })
            ->each(static function (VerificationData $data) use ($employeePartyUuids): void {
                $data->partyUuid = $employeePartyUuids->get($data->employeeUuid, $data->partyUuid);
            })
            ->filter(static fn (VerificationData $data): bool => $data->partyUuid !== null)
            ->values();

        $this->storePartyVerifications($verifications, $legalEntity);
    }

    /**
     * Stores the verification of one party from GET or PATCH /api/parties/{id}/verification.
     *
     * @param  string  $partyUuid  The UUID of the party.
     * @param  EHealthResponse  $response  The API response object.
     * @param  LegalEntity  $legalEntity  The legal entity context.
     * @return void
     */
    private function processPartyVerificationDetail(
        string $partyUuid,
        EHealthResponse $response,
        LegalEntity $legalEntity
    ): void {
        /** @var PartyVerificationDetails $details */
        $details = $response->validate();

        $data = objectMapper()->map($details, VerificationData::class);
        $data->partyUuid = $partyUuid;

        $this->storePartyVerifications(collect([$data]), $legalEntity, true);
    }

    /**
     * Stores party verifications and notifies the users of a party that is no longer verified.
     *
     * @param  Collection<int, VerificationData>  $verifications
     * @param  LegalEntity  $legalEntity
     * @param  bool  $isComplete  Whether each verification contains the result of every registry
     * @return void
     */
    private function storePartyVerifications(Collection $verifications, LegalEntity $legalEntity, bool $isComplete = false): void
    {
        if ($verifications->isEmpty()) {
            return;
        }

        $parties = Party::whereIn('uuid', $verifications->pluck('partyUuid'))
            ->with('users')
            ->get()
            ->keyBy('uuid');

        if ($parties->isEmpty()) {
            return;
        }

        Repository::party()->syncVerifications($verifications, $isComplete);

        foreach ($verifications->keyBy('partyUuid') as $partyUuid => $data) {
            $party = $parties->get($partyUuid);

            if ($party?->verification_status !== VerificationStatus::VERIFIED->value
                || $data->verificationStatus === VerificationStatus::VERIFIED->value
            ) {
                continue;
            }

            foreach ($party->users as $userToNotify) {
                $userToNotify->notify(new PartyVerificationStatusChanged($party, $data->verificationStatus, $legalEntity));
            }
        }
    }
}
