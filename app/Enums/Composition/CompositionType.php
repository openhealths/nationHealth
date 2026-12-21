<?php

declare(strict_types=1);

namespace App\Enums\Composition;

use App\Traits\EnumUtils;

/**
 * eHealth COMPOSITION_TYPES codes for birth (МВН) and temporary disability (МВТН).
 *
 * @see https://app.swaggerhub.com/apis/ehealthua/compositions/2.39.2
 */
enum CompositionType: string
{
    use EnumUtils;

    public const string TEMPLATE_DICTIONARY = 'COMPOSITION_TEMPLATE_ID';

    private const string NEWBORN_TEMPLATE_ID = '1000';
    private const string TEMP_DISABILITY_TEMPLATE_ID = '1001';

    case NEWBORN = 'NEWBORN';
    case TEMP_DISABILITY = 'TEMP_DISABILITY';

    public function label(): string
    {
        return match ($this) {
            self::NEWBORN => __('compositions.type.newborn'),
            self::TEMP_DISABILITY => __('compositions.type.temp_disability'),
        };
    }

    public function routeSegment(): string
    {
        return match ($this) {
            self::NEWBORN => 'newborn',
            self::TEMP_DISABILITY => 'temp-disability',
        };
    }

    public function cancellationReasonDictionary(): string
    {
        return 'COMPOSITION_CANCELLATION_REASONS_' . $this->value;
    }

    public function printTemplateId(): string
    {
        $id = (string) dictionary()->basics()->byName(self::TEMPLATE_DICTIONARY)->asCodeDescription()->get($this->value);

        // Some dictionary versions return a translated description instead of a template ID.
        return ctype_digit($id) ? $id : match ($this) {
            self::NEWBORN => self::NEWBORN_TEMPLATE_ID,
            self::TEMP_DISABILITY => self::TEMP_DISABILITY_TEMPLATE_ID,
        };
    }
}
