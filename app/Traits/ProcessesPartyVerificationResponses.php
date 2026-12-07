<?php

declare(strict_types=1);

namespace App\Traits;

use App\Classes\eHealth\EHealthResponse;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Notifications\PartyVerificationStatusChanged;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

trait ProcessesPartyVerificationResponses
{
    /**
     * Processes a page of party verification statuses from GET /parties/verifications (list).
     * Used by PartyVerificationSync and PartyVerificationIndex bulk (:read) path.
     * An item is matched to the local party by employee_id within the legal entity, or by party_id.
     * A local party without UUID is not matched.
     * An item whose party_id differs from the party of its local employee is skipped.
     *
     * @param  EHealthResponse  $response  The API response object.
     * @param  LegalEntity  $legalEntity  The legal entity context.
     * @return array<string, array> Verification items of local parties keyed by party UUID.
     */
    private function processPartyVerificationResponse(EHealthResponse $response, LegalEntity $legalEntity): array
    {
        $items = collect($response->map($response->validate()));

        if ($items->isEmpty()) {
            return [];
        }

        $partyUuids = $items->pluck('party_id')->filter()->unique()->values();
        $employeeUuids = $items->pluck('employee_id')->filter()->unique()->values();
        $employeesInLegalEntity = static fn ($query) => $query
            ->where('legal_entity_id', $legalEntity->id)
            ->whereIn('uuid', $employeeUuids);

        $localParties = Party::query()
            ->where(fn (Builder $query): Builder => $query
                ->whereIn('uuid', $partyUuids)
                ->orWhereHas('employees', $employeesInLegalEntity))
            ->with(['users', 'employees' => $employeesInLegalEntity])
            ->get()
            ->filter(fn (Party $party): bool => filled($party->uuid))
            ->keyBy('uuid');

        if ($localParties->isEmpty()) {
            return [];
        }

        $partiesByEmployee = $localParties->flatMap(
            fn (Party $party): array => $party->employees->mapWithKeys(fn ($employee): array => [$employee->uuid => $party])->all()
        );

        $eHealthStatuses = [];

        foreach ($items as $item) {
            $employeeParty = $partiesByEmployee->get($item['employee_id']);

            if ($employeeParty && filled($item['party_id'] ?? null) && $employeeParty->uuid !== $item['party_id']) {
                Log::warning('Party verification item skipped: party_id differs from the local employee party.', [
                    'employee_id' => $item['employee_id'],
                    'party_id' => $item['party_id'],
                    'local_party_id' => $employeeParty->uuid,
                ]);

                continue;
            }

            $party = $employeeParty ?? (filled($item['party_id'] ?? null) ? $localParties->get($item['party_id']) : null);

            if ($party) {
                $eHealthStatuses[$party->uuid] = $item;
            }
        }

        if ($eHealthStatuses === []) {
            return [];
        }

        $localParties = $localParties->intersectByKeys($eHealthStatuses);

        $upsertData = [];

        foreach ($eHealthStatuses as $uuid => $newStatusItem) {
            $party = $localParties->get($uuid);

            if ($party) {
                $upsertData[] = [
                    'uuid' => $uuid,
                    // Required for upsert syntax validity, but not updated
                    'last_name' => $party->lastName,
                    'first_name' => $party->firstName,

                    // The actual field to update
                    'verification_status' => data_get($newStatusItem, 'verification_status'),
                ];
            }
        }

        // Perform the UPSERT operation unconditionally if data exists
        if (!empty($upsertData)) {
            Party::upsert(
                values: $upsertData,
                uniqueBy: ['uuid'],
                update: [
                            'verification_status'
                        ]
            );
        }

        // Handle notifications based on status changes
        foreach ($localParties as $uuid => $party) {
            $newOverallStatus = $eHealthStatuses[$uuid]['verification_status'] ?? null;
            $oldStatus = $party->verification_status;

            if ($newOverallStatus && $oldStatus && $oldStatus !== $newOverallStatus) {
                // Notify users if status changed from VERIFIED to something else
                if ($oldStatus === 'VERIFIED' && $newOverallStatus !== 'VERIFIED') {
                    foreach ($party->users as $userToNotify) {
                        $userToNotify->notify(new PartyVerificationStatusChanged($party, $newOverallStatus, $legalEntity));
                    }
                }
            }
        }

        return $eHealthStatuses;
    }

    /**
     * Processes GET /api/parties/{id}/verification (party_verification:details).
     */
    private function processPartyVerificationDetail(
        string $partyUuid,
        EHealthResponse $response,
        LegalEntity $legalEntity
    ): void {
        $payload = $response->json();
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

        $verificationStatus = data_get($data, 'verification_status');

        if (!is_string($verificationStatus) || $verificationStatus === '') {
            return;
        }

        $party = Party::query()
            ->where('uuid', $partyUuid)
            ->with('users')
            ->first();

        if (!$party) {
            return;
        }

        $oldStatus = $party->verification_status;

        if ($oldStatus !== $verificationStatus) {
            $party->update(['verification_status' => $verificationStatus]);
        }

        if ($oldStatus === 'VERIFIED' && $verificationStatus !== 'VERIFIED') {
            foreach ($party->users as $userToNotify) {
                $userToNotify->notify(new PartyVerificationStatusChanged($party, $verificationStatus, $legalEntity));
            }
        }
    }
}
