<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Arr;
use App\Dto\Declaration\Model as DeclarationData;
use App\Dto\Declaration\Person as PersonData;
use App\Dto\DeclarationRequest\Model as DeclarationRequestData;
use App\Dto\ReorganizationEmployeeDeclaration\Model as ReorganizationData;
use App\Enums\Declaration\Status as DeclarationStatus;
use App\Enums\JobStatus;
use App\Enums\Status;
use App\Models\Declaration;
use App\Models\DeclarationRequest;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Person\Person;
use App\Models\ReorganizationEmployeeDeclaration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;
use UnexpectedValueException;

class DeclarationRepository
{
    /**
     * Store a declaration returned after signing.
     *
     * @throws Throwable
     */
    public function store(DeclarationData $data): Declaration
    {
        return DB::transaction(static function () use ($data): Declaration {
            $declaration = objectMapper()->map($data, Declaration::class);

            $declaration->saveOrFail();

            return $declaration;
        });
    }

    /**
     * Sync full declaration data and related person details.
     *
     * @throws Throwable
     */
    public function syncDetails(DeclarationData $data, Declaration $declaration, ?LegalEntity $legalEntity): void
    {
        DB::transaction(function () use ($data, $declaration, $legalEntity): void {
            if ($data->uuid !== $declaration->uuid) {
                throw new UnexpectedValueException('Declaration UUID mismatch');
            }

            if ($data->legalEntityUuid !== $declaration->legalEntity()->value('uuid') || ($legalEntity !== null && $declaration->legalEntityId !== $legalEntity->id)) {
                throw new UnexpectedValueException('Declaration does not belong to the legal entity');
            }

            if ($data->personUuid !== $declaration->person()->value('uuid')) {
                throw new UnexpectedValueException('Declaration person UUID mismatch');
            }

            $this->syncPersonDetails($data, $declaration);

            objectMapper()->map($data, $declaration);

            $declaration->syncStatus = JobStatus::COMPLETED->value;

            $declaration->saveOrFail();
            $declaration->refresh();

            $this->terminateParentDeclaration($declaration);

            if ($legalEntity?->status === Status::REORGANIZED->value) {
                $this->storeDataForReorganizedLegalEntity(
                    $data,
                    $declaration,
                    $legalEntity,
                );
            }
        });
    }

    /**
     * Sync the person and confidant persons of a declaration.
     */
    private function syncPersonDetails(DeclarationData $data, Declaration $declaration): void
    {
        $person = $data->person?->attributes;

        if ($person === null) {
            throw new UnexpectedValueException('Person details are missing for declaration: ' . $data->uuid);
        }

        $confidantPersons = $person['confidant_person'] ?? [];

        $allowedKeys = [
            ...new Person()->getFillable(),
            'first_name',
            'last_name',
            'second_name',
        ];

        $person = array_intersect_key($person, array_flip($allowedKeys));
        $person['id'] = $data->personUuid;
        $person['addresses'] ??= [];
        $person['documents'] ??= [];
        $person['phones'] ??= [];

        $person['authentication_methods'] = empty($data->authenticationMethodCurrent) ? [] : [$data->authenticationMethodCurrent];

        Repository::declarationRequest()->syncPersonData($person);

        if ($confidantPersons !== []) {
            $confidantPersons['person_id'] = $declaration->personId;

            Repository::confidantPerson()->addConfidantPerson($confidantPersons);
        }
    }

    /**
     * Terminate the parent declaration when its successor becomes active.
     */
    private function terminateParentDeclaration(Declaration $declaration): void
    {
        $parentDeclarationUuid = $declaration->declarationRequest?->parentDeclarationUuid;

        if ($declaration->status !== DeclarationStatus::ACTIVE || $parentDeclarationUuid === null) {
            return;
        }

        Declaration::whereUuid($parentDeclarationUuid)
            ->whereStatus(DeclarationStatus::ACTIVE)
            ->update([
                'status' => DeclarationStatus::TERMINATED,
                'is_active' => false,
            ]);
    }

    /**
     * Sync declarations and their related entities.
     *
     * @param  Collection<int, DeclarationData>  $declarations
     * @throws Throwable
     */
    public function sync(LegalEntity $legalEntity, Collection $declarations): void
    {
        if ($declarations->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($legalEntity, $declarations): void {
            if (
                Declaration::whereIn('declaration_number', $declarations->pluck('declarationNumber'))
                    ->where('legal_entity_id', '!=', $legalEntity->id)
                    ->exists()
            ) {
                throw new UnexpectedValueException('Declaration belongs to another legal entity');
            }

            if (
                DeclarationRequest::whereIn('uuid', $declarations->pluck('declarationRequestUuid'))
                    ->where('legal_entity_id', '!=', $legalEntity->id)
                    ->exists()
            ) {
                throw new UnexpectedValueException('Declaration request belongs to another legal entity');
            }

            $personIds = $this->syncPersons($declarations);

            $requests = DeclarationData::mapRequests(
                $declarations,
                $personIds,
                $legalEntity->id,
            );

            $requestIds = $this->syncDeclarationRequests($requests);

            DeclarationData::mapDeclarationRequestIds(
                $declarations,
                $requestIds,
            );

            $this->syncDeclarations($declarations);
        });
    }

    /**
     * Sync persons and their name groups.
     *
     * @param  Collection<int, DeclarationData>  $declarations
     */
    private function syncPersons(Collection $declarations): Collection
    {
        $persons = $declarations->map(
            static fn(DeclarationData $data): PersonData => $data->person
                ?? throw new UnexpectedValueException(
                    'Person details are missing for declaration: ' . $data->uuid,
                ),
        );

        $rows = $persons
            ->unique('uuid')
            ->map(
                static fn(PersonData $data): array => objectMapper()
                    ->map($data, Person::class)
                    ->getAttributes(),
            )
            ->values()
            ->all();

        Person::upsert(
            $rows,
            uniqueBy: ['uuid'],
            update: ['birth_date', 'verification_status'],
        );

        $personsByUuid = $persons->keyBy('uuid');

        $storedPersons = Person::with('names')
            ->whereIn('uuid', $personsByUuid->keys())
            ->get();

        foreach ($storedPersons as $person) {
            Repository::declarationRequest()->syncPersonNames(
                $person,
                $personsByUuid->get($person->uuid)->attributes,
            );
        }

        return $storedPersons->pluck('id', 'uuid');
    }

    /**
     * Sync shortened declaration request data.
     *
     * @param  Collection<int, DeclarationRequestData>  $requests
     */
    private function syncDeclarationRequests(Collection $requests): Collection
    {
        $rows = $requests->map(
            static fn(DeclarationRequestData $data): array => Arr::only(
                objectMapper()
                    ->map($data, DeclarationRequest::class)
                    ->getAttributes(),
                [
                    'uuid',
                    'legal_entity_id',
                    'division_id',
                    'employee_id',
                    'person_id',
                    'sync_status',
                ],
            ),
        )->all();

        DeclarationRequest::upsert(
            $rows,
            uniqueBy: ['uuid'],
            update: [
                'division_id',
                'employee_id',
                'person_id',
                'sync_status',
            ],
        );

        return DeclarationRequest::whereIn(
            'uuid',
            $requests->pluck('uuid')->unique(),
        )->pluck('id', 'uuid');
    }

    /**
     * Sync shortened declarations using model DTOs.
     *
     * @param  Collection<int, DeclarationData>  $declarations
     */
    private function syncDeclarations(Collection $declarations): void
    {
        $rows = $declarations->map(
            static fn(DeclarationData $data): array => objectMapper()
                ->map($data, Declaration::class)
                ->getAttributes(),
        )->all();

        Declaration::upsert(
            $rows,
            uniqueBy: ['declaration_number'],
            update: array_values(array_diff(
                array_keys(reset($rows)),
                ['declaration_number', 'legal_entity_id'],
            )),
        );
    }

    /**
     * Store declaration data for a reorganized legal entity.
     */
    private function storeDataForReorganizedLegalEntity(
        DeclarationData $data,
        Declaration $declaration,
        LegalEntity $legalEntity,
    ): void {
        if ($data->status !== DeclarationStatus::ACTIVE->value) {
            return;
        }

        $employee = Employee::whereUuid($data->employeeUuid)->first();

        if ($employee === null || $employee->status !== Status::REORGANIZED || $employee->employeeType !== 'DOCTOR') {
            return;
        }

        $reorganizationData = ReorganizationData::fromDeclaration(
            $data,
            $declaration,
            $legalEntity,
            $employee,
        );

        ReorganizationEmployeeDeclaration::updateOrCreate(
            [
                'legal_entity_uuid' => $reorganizationData->legalEntityUuid,
                'employee_uuid' => $reorganizationData->employeeUuid,
                'declaration_uuid' => $reorganizationData->declarationUuid,
            ],
            objectMapper()
                ->map(
                    $reorganizationData,
                    ReorganizationEmployeeDeclaration::class,
                )
                ->getAttributes(),
        );
    }
}
