<?php

declare(strict_types=1);

namespace App\Enums\Composition;

use App\Traits\EnumUtils;

/**
 * Clinical categories from COMPOSITION_CATEGORIES and their author restrictions.
 *
 * @see https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/20188037123
 */
enum CompositionCategory: string
{
    use EnumUtils;

    public const string DICTIONARY = 'COMPOSITION_CATEGORIES';

    case LIVE_BIRTH = 'LIVE_BIRTH';
    case SICKNESS = 'SICKNESS';
    case CHILD_CARE = 'CHILD_CARE';
    case FAMILY_CARE = 'FAMILY_CARE';
    case PARENTAL_CARE = 'PARENTAL_CARE';
    case PREGNANCY = 'PREGNANCY';
    case QUARANTINE = 'QUARANTINE';
    case COVID19 = 'COVID19';
    case TEMP_TRANSFER = 'TEMP_TRANSFER';
    case PROSTHETIC = 'PROSTHETIC';
    case RESTORATION = 'RESTORATION';

    /** @return list<self> */
    public static function forType(CompositionType $type): array
    {
        return array_values(array_filter(self::cases(), static fn(self $category) => $category->type() === $type));
    }

    public function type(): CompositionType
    {
        return $this === self::LIVE_BIRTH ? CompositionType::NEWBORN : CompositionType::TEMP_DISABILITY;
    }

    public function hasRestrictedValidityPeriods(): bool
    {
        return $this === self::PREGNANCY;
    }

    public function isAllowedForPreperson(): bool
    {
        return in_array($this, [self::SICKNESS, self::CHILD_CARE], true);
    }

    public function requiresCaregiver(): bool
    {
        return in_array($this, [self::CHILD_CARE, self::FAMILY_CARE, self::PARENTAL_CARE], true);
    }

    /**
     * @return list<string> Position codes permitted to issue this category.
     */
    public function allowedAuthorPositions(): array
    {
        return config("composition.positions.$this->value", []);
    }

    /**
     * @return list<string> Official specialty codes permitted to issue this category.
     */
    public function allowedAuthorSpecialities(): array
    {
        return config("composition.officio.$this->value", []);
    }

    /**
     * Use current wording for editable choices. Stored conclusions resolve the label at creation.
     */
    public function label(): string
    {
        return dictionary()->basics()->byName(self::DICTIONARY)->asCodeDescription()->get($this->value, $this->value);
    }
}
