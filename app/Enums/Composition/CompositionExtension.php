<?php

declare(strict_types=1);

namespace App\Enums\Composition;

/**
 * Composition extension codes mapped between eHealth documents and local columns.
 *
 * @see https://app.swaggerhub.com/apis/ehealthua/compositions/Prod
 */
enum CompositionExtension: string
{
    case INFORM_WITH = 'INFORM_WITH';
    case NEWBORN_BIRTH_DATE = 'NEWBORN_BIRTH_DATE';
    case NEWBORN_SEX = 'NEWBORN_SEX';
    case IS_ACCIDENT = 'IS_ACCIDENT';
    case IS_INTOXICATED = 'IS_INTOXICATED';
    case IS_FOREIGN_TREATMENT = 'IS_FOREIGN_TREATMENT';
    case IS_FORCE_RENEW = 'IS_FORCE_RENEW';
    case TREATMENT_VIOLATION = 'TREATMENT_VIOLATION';
    case TREATMENT_VIOLATION_DATE = 'TREATMENT_VIOLATION_DATE';
    case ERLN_DISABILITY_TICKET = 'ERLN_DISABILITY_TICKET';

    public function isWritable(): bool
    {
        return $this !== self::ERLN_DISABILITY_TICKET;
    }

    /**
     * Identify the stored field so a partial response does not clear omitted extensions.
     */
    public function column(): string
    {
        return $this === self::INFORM_WITH ? 'inform_with_uuid' : strtolower($this->value);
    }

    /**
     * Use the same typed value key when reading and writing an eHealth extension.
     */
    public function valueKey(): string
    {
        return match ($this) {
            self::INFORM_WITH => 'valueUuid',
            self::TREATMENT_VIOLATION, self::NEWBORN_SEX, self::ERLN_DISABILITY_TICKET => 'valueString',
            self::NEWBORN_BIRTH_DATE, self::TREATMENT_VIOLATION_DATE => 'valueDate',
            self::IS_ACCIDENT, self::IS_INTOXICATED, self::IS_FOREIGN_TREATMENT, self::IS_FORCE_RENEW => 'valueBoolean',
        };
    }
}
