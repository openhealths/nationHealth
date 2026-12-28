<?php

declare(strict_types=1);

namespace App\Dto\Reference;

use App\Dto\Identifier\Model as IdentifierModel;
use App\Enums\ResourceType;

/**
 * Reference to a resource mapped to database attributes, built from the UUID of the resource held by the form.
 * The identifier is stored on its own, as the record the referencing entity points to.
 */
class Model
{
    public function __construct(public IdentifierModel $identifier) {}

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

    public static function encounter(string $uuid): self
    {
        return self::reference($uuid, ResourceType::ENCOUNTER);
    }

    public static function episodeOfCare(string $uuid): self
    {
        return self::reference($uuid, ResourceType::EPISODE_OF_CARE);
    }

    public static function patient(string $uuid, bool $unidentified): self
    {
        return self::reference($uuid, $unidentified ? ResourceType::PREPERSON : ResourceType::PERSON);
    }

    public static function composition(string $uuid): self
    {
        return self::reference($uuid, ResourceType::COMPOSITION);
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
        return new self(IdentifierModel::map([
            'value' => $uuid,
            'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $resourceType->value]]],
        ]));
    }
}
