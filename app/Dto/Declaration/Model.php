<?php

declare(strict_types=1);

namespace App\Dto\Declaration;

use App\Classes\eHealth\Api\Responses\Collections\DeclarationGet;
use App\Classes\eHealth\Api\Responses\Collections\DeclarationRequestSign;
use App\Dto\DeclarationRequest\Model as DeclarationRequestData;
use App\Enums\Declaration\Status;
use App\Models\Declaration;
use App\Models\DeclarationRequest;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use UnexpectedValueException;

/**
 * Maps declaration responses to Eloquent model attributes.
 */
#[Map(source: DeclarationGet::class)]
#[Map(source: DeclarationRequestSign::class)]
#[Map(target: Declaration::class)]
class Model
{
    #[Map(source: '[id]', if: new SourceClass(DeclarationGet::class))]
    #[Map(source: '[id]', if: new SourceClass(DeclarationRequestSign::class))]
    #[Map(target: '[uuid]', if: new SourceClass(self::class))]
    public string $uuid = '';

    #[Map(source: '[declaration_number?]')]
    #[Map(target: '[declarationNumber]', if: new SourceClass(self::class))]
    public ?string $declarationNumber = null;

    #[Map(source: '[declaration_request_id]', if: new SourceClass(DeclarationGet::class))]
    #[Map(source: '[declaration_request_id]', if: new SourceClass(DeclarationRequestSign::class))]
    #[Map(target: 'declarationRequestUuid', if: false)]
    public string $declarationRequestUuid = '';

    #[Map(source: '[division?]', if: new SourceClass(DeclarationGet::class), transform: [self::class, 'entityUuid'])]
    #[Map(source: '[division_id?]', if: new SourceClass(DeclarationRequestSign::class))]
    #[Map(target: 'divisionUuid', if: false)]
    public ?string $divisionUuid = null;

    #[Map(source: '[employee]', if: new SourceClass(DeclarationGet::class), transform: [self::class, 'entityUuid'])]
    #[Map(source: '[employee_id]', if: new SourceClass(DeclarationRequestSign::class))]
    #[Map(target: 'employeeUuid', if: false)]
    public string $employeeUuid = '';

    #[Map(source: '[legal_entity]', if: new SourceClass(DeclarationGet::class), transform: [self::class, 'entityUuid'])]
    #[Map(source: '[legal_entity_id]', if: new SourceClass(DeclarationRequestSign::class))]
    #[Map(target: 'legalEntityUuid', if: false)]
    public string $legalEntityUuid = '';

    #[Map(source: '[person]', if: new SourceClass(DeclarationGet::class), transform: [self::class, 'entityUuid'])]
    #[Map(source: '[person_id]', if: new SourceClass(DeclarationRequestSign::class))]
    #[Map(target: 'personUuid', if: false)]
    public string $personUuid = '';

    #[Map(source: '[declaration_request_local_id?]', if: new SourceClass(DeclarationGet::class))]
    #[Map(source: '[declaration_request_local_id]', if: new SourceClass(DeclarationRequestSign::class))]
    #[Map(target: '[declarationRequestId]', if: new SourceClass(self::class))]
    public ?int $declarationRequestId = null;

    #[Map(source: '[employee_local_id?]', if: new SourceClass(DeclarationGet::class))]
    #[Map(source: '[employee_local_id]', if: new SourceClass(DeclarationRequestSign::class))]
    #[Map(target: '[employeeId]', if: new SourceClass(self::class))]
    public ?int $employeeId = null;

    #[Map(source: '[person_local_id?]', if: new SourceClass(DeclarationGet::class))]
    #[Map(source: '[person_local_id]', if: new SourceClass(DeclarationRequestSign::class))]
    #[Map(target: '[personId]', if: new SourceClass(self::class))]
    public ?int $personId = null;

    #[Map(source: '[legal_entity_local_id?]', if: new SourceClass(DeclarationGet::class))]
    #[Map(source: '[legal_entity_local_id]', if: new SourceClass(DeclarationRequestSign::class))]
    #[Map(target: '[legalEntityId]', if: new SourceClass(self::class))]
    public ?int $legalEntityId = null;

    #[Map(source: '[division_local_id?]', if: new SourceClass([DeclarationGet::class, DeclarationRequestSign::class]))]
    #[Map(target: '[divisionId]', if: new SourceClass(self::class))]
    public ?int $divisionId = null;

    #[Map(source: '[sync_status?]', if: new SourceClass([DeclarationGet::class, DeclarationRequestSign::class]))]
    #[Map(target: '[syncStatus]', if: new SourceClass(self::class))]
    public ?string $syncStatus = null;

    #[Map(source: '[start_date]')]
    #[Map(target: '[startDate]', if: new SourceClass(self::class))]
    public string $startDate = '';

    #[Map(source: '[end_date]')]
    #[Map(target: '[endDate]', if: new SourceClass(self::class))]
    public string $endDate = '';

    #[Map(source: '[inserted_at]', transform: [self::class, 'dateTime'])]
    #[Map(target: '[insertedAt]', if: new SourceClass(self::class))]
    public ?string $insertedAt = null;

    #[Map(source: '[signed_at?]', transform: [self::class, 'dateTime'])]
    #[Map(target: '[signedAt]', if: new SourceClass(self::class))]
    public ?string $signedAt = null;

    #[Map(source: '[reason?]')]
    #[Map(target: '[reason]', if: new SourceClass(self::class))]
    public ?string $reason = null;

    #[Map(source: '[reason_description?]')]
    #[Map(target: '[reasonDescription]', if: new SourceClass(self::class))]
    public ?string $reasonDescription = null;

    #[Map(source: '[status]')]
    #[Map(target: '[status]', if: new SourceClass(self::class))]
    public string $status = '';

    #[Map(source: '[status]', if: new SourceClass(DeclarationGet::class), transform: [self::class, 'isActiveStatus'])]
    #[Map(source: '[is_active]', if: new SourceClass(DeclarationRequestSign::class))]
    #[Map(target: '[isActive]', if: new SourceClass(self::class))]
    public bool $isActive = false;

    #[Map(source: '[person?]', if: new SourceClass(DeclarationGet::class), transform: [Person::class, 'map'])]
    #[Map(target: 'person', if: false)]
    public ?Person $person = null;

    #[Map(source: '[authentication_method_current?]', if: new SourceClass(DeclarationGet::class))]
    #[Map(target: 'authenticationMethodCurrent', if: false)]
    public ?array $authenticationMethodCurrent = null;

    /**
     * Extract an eHealth entity UUID.
     */
    public static function entityUuid(?array $entity): ?string
    {
        return $entity['id'] ?? null;
    }

    /**
     * Convert an eHealth date to database format.
     */
    public static function dateTime(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->format('Y-m-d H:i:s');
    }

    /**
     * Determine whether the declaration status is active.
     */
    public static function isActiveStatus(string $status): bool
    {
        return $status === Status::ACTIVE->value;
    }

    /**
     * @param  Collection<int, self>  $declarations
     * @param  Collection<string, int>  $personIds
     * @param  int  $legalEntityId
     * @return Collection<int, DeclarationRequestData>
     */
    public static function mapRequests(
        Collection $declarations,
        Collection $personIds,
        int $legalEntityId,
    ): Collection {
        $existingRequests = DeclarationRequest::filterByLegalEntityId($legalEntityId)
            ->whereIn('uuid', $declarations->pluck('declarationRequestUuid'))
            ->pluck('division_id', 'uuid');

        $existingDeclarations = Declaration::filterByLegalEntityId($legalEntityId)
            ->whereIn('uuid', $declarations->pluck('uuid'))
            ->get([
                'uuid',
                'division_id',
                'signed_at',
            ])->keyBy('uuid');

        return $declarations->map(
            static function (self $data) use (
                $personIds,
                $existingRequests,
                $existingDeclarations,
            ): DeclarationRequestData {
                $existing = $existingDeclarations->get($data->uuid);

                $data->personId = self::resolveLocalId(
                    $personIds,
                    $data->personUuid,
                    'person',
                );

                $data->divisionId ??= $existingRequests->get($data->declarationRequestUuid) ?? $existing?->divisionId;

                $data->signedAt ??= $existing?->signedAt ?? '1900-01-01';

                return DeclarationRequestData::fromDeclaration($data);
            },
        );
    }

    /**
     * @param  Collection<int, self>  $declarations
     * @param  Collection<string, int>  $requestIds
     */
    public static function mapDeclarationRequestIds(
        Collection $declarations,
        Collection $requestIds,
    ): void {
        foreach ($declarations as $data) {
            $data->declarationRequestId = self::resolveLocalId(
                $requestIds,
                $data->declarationRequestUuid,
                'declaration request',
            );
        }
    }

    public static function resolveLocalId(
        Collection $ids,
        string $uuid,
        string $field,
    ): int {
        $id = $ids->get($uuid);

        if ($id === null) {
            throw new UnexpectedValueException("Unknown {$field} UUID for declaration: {$uuid}");
        }

        return (int) $id;
    }
}
