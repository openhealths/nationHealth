<?php

declare(strict_types=1);

namespace App\Dto\Party;

use App\Classes\eHealth\Api\Responses\Collections\PartyVerificationDetails;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Transform\MapCollection;

/**
 * Validated eHealth verification of a party mapped to the overall status and the result of each registry.
 * The party and employee uuids are mapped only from a list item, since the verification of one party is requested by its uuid.
 */
#[Map(source: PartyVerificationDetails::class)]
class Verification
{
    #[Map(source: '[party_id]')]
    public ?string $partyUuid = null;

    #[Map(source: '[employee_id]')]
    public ?string $employeeUuid = null;

    #[Map(source: '[verification_status]')]
    public string $verificationStatus;

    /** @var list<VerificationDetail> */
    #[Map(source: '[details]', transform: new MapCollection(targetClass: VerificationDetail::class))]
    public array $details = [];
}
