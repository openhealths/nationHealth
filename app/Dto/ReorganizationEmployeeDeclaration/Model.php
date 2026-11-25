<?php

declare(strict_types=1);

namespace App\Dto\ReorganizationEmployeeDeclaration;

use App\Dto\Declaration\Model as DeclarationData;
use App\Models\Declaration;
use App\Models\DeclarationRequest;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Person\Person as PersonModel;
use App\Models\Relations\Party;
use App\Models\ReorganizationEmployeeDeclaration;
use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: ReorganizationEmployeeDeclaration::class)]
class Model
{
    public function __construct(
        #[Map(target: '[legalEntityId]')]
        public int $legalEntityId,
        #[Map(target: '[legalEntityUuid]')]
        public string $legalEntityUuid,
        #[Map(target: '[employeeId]')]
        public int $employeeId,
        #[Map(target: '[employeeUuid]')]
        public string $employeeUuid,
        #[Map(target: '[partyId]')]
        public ?int $partyId,
        #[Map(target: '[partyUuid]')]
        public ?string $partyUuid,
        #[Map(target: '[personId]')]
        public ?int $personId,
        #[Map(target: '[personUuid]')]
        public string $personUuid,
        #[Map(target: '[declarationId]')]
        public ?int $declarationId,
        #[Map(target: '[declarationUuid]')]
        public string $declarationUuid,
        #[Map(target: '[declarationNumber]')]
        public ?string $declarationNumber,
        #[Map(target: '[declarationRequestId]')]
        public ?int $declarationRequestId,
        #[Map(target: '[declarationRequestUuid]')]
        public ?string $declarationRequestUuid,
        #[Map(target: '[authorizeWith]')]
        public ?string $authorizeWith,
        #[Map(target: '[updatedAt]')]
        public string $updatedAt,
    ) {}

    public static function fromDeclaration(
        DeclarationData $data,
        Declaration $declaration,
        LegalEntity $legalEntity,
        Employee $employee,
    ): self {
        $party = Party::find($employee->partyId);

        $declarationRequest = DeclarationRequest::whereUuid(
            $data->declarationRequestUuid,
        )->first();

        return new self(
            legalEntityId: $legalEntity->id,
            legalEntityUuid: $data->legalEntityUuid,
            employeeId: $employee->id,
            employeeUuid: $employee->uuid,
            partyId: $party?->id,
            partyUuid: $party?->uuid,
            personId: PersonModel::whereUuid($data->personUuid)->value('id'),
            personUuid: $data->personUuid,
            declarationId: $declaration->id,
            declarationUuid: $data->uuid,
            declarationNumber: $data->declarationNumber,
            declarationRequestId: $declarationRequest?->id,
            declarationRequestUuid: $declarationRequest?->uuid,
            authorizeWith: $declarationRequest?->authorizeWith,
            updatedAt: now()->toDateTimeString(),
        );
    }
}
