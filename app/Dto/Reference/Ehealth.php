<?php

declare(strict_types=1);

namespace App\Dto\Reference;

use App\Dto\Identifier\Ehealth as IdentifierEhealth;
use App\Enums\ResourceType;

/**
 * Reference to a resource in the format expected by the eHealth API, built from the UUID of the resource held by the form.
 */
class Ehealth
{
    public function __construct(public IdentifierEhealth $identifier) {}

    /**
     * Reference to the employee with the given UUID.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function employee(string $uuid): self
    {
        return self::reference($uuid, ResourceType::EMPLOYEE);
    }

    /**
     * Reference to the legal entity with the given UUID.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function legalEntity(string $uuid): self
    {
        return self::reference($uuid, ResourceType::LEGAL_ENTITY);
    }

    /**
     * Reference to the encounter with the given UUID.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function encounter(string $uuid): self
    {
        return self::reference($uuid, ResourceType::ENCOUNTER);
    }

    /**
     * References to the employees with the given UUIDs; an empty selection and a repeated employee are skipped.
     *
     * @param  list<string|null>  $uuids
     * @return list<self>
     */
    public static function employees(array $uuids): array
    {
        return array_map(self::employee(...), array_values(array_unique(array_filter($uuids))));
    }

    /**
     * References to the episodes of care selected in the form, each given with its UUID.
     *
     * @param  list<array{uuid: string}>  $episodes
     * @return list<self>
     */
    public static function episodesOfCare(array $episodes): array
    {
        return array_map(
            static fn(string $uuid): self => self::reference($uuid, ResourceType::EPISODE_OF_CARE),
            array_column($episodes, 'uuid'),
        );
    }

    /**
     * Reference to the resource of the given type, identified by its UUID.
     *
     * @param  string  $uuid
     * @param  ResourceType  $resourceType
     * @return self
     */
    protected static function reference(string $uuid, ResourceType $resourceType): self
    {
        return new self(IdentifierEhealth::map([
            'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $resourceType->value]]],
            'value' => $uuid,
        ]));
    }
}
