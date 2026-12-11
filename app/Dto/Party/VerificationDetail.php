<?php

declare(strict_types=1);

namespace App\Dto\Party;

use App\Classes\eHealth\Api\Responses\Collections\PartyVerificationSourceDetails;
use App\Models\Relations\PartyVerificationDetail;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Validated verification result of a party against one registry mapped to the party verification detail model.
 * Every stored property has a #[Map] for the model, since Eloquent attributes are not declared properties.
 */
#[Map(source: PartyVerificationSourceDetails::class)]
#[Map(target: PartyVerificationDetail::class)]
class VerificationDetail
{
    #[Map(source: '[source]')]
    #[Map(if: new TargetClass(PartyVerificationDetail::class))]
    public string $source;

    #[Map(source: '[verification_status]')]
    #[Map(if: new TargetClass(PartyVerificationDetail::class))]
    public string $verificationStatus;

    #[Map(source: '[verification_reason]')]
    #[Map(if: new TargetClass(PartyVerificationDetail::class))]
    public string $verificationReason;

    #[Map(source: '[verification_comment]')]
    #[Map(if: new TargetClass(PartyVerificationDetail::class))]
    public ?string $verificationComment = null;

    #[Map(source: '[result]')]
    #[Map(if: new TargetClass(PartyVerificationDetail::class))]
    public int|float|string|null $result = null;

    #[Map(source: '[status]')]
    #[Map(if: new TargetClass(PartyVerificationDetail::class))]
    public int|float|string|null $status = null;
}
