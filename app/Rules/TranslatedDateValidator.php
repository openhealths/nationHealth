<?php

declare(strict_types=1);

namespace App\Rules;

use Illuminate\Validation\Validator;
use Override;

/**
 * Custom validator that automatically translates special date keywords in validation messages.
 */
class TranslatedDateValidator extends Validator
{
    #[Override]
    public function getDisplayableValue($attribute, $value): string
    {
        $specialDates = ['today', 'tomorrow', 'yesterday', 'now'];

        if (in_array($value, $specialDates, true)) {
            return __("validation.values.$value") ?: $value;
        }

        return parent::getDisplayableValue($attribute, $value);
    }

    /**
     * Show the expected format with letters a user reads (ДД.ММ.РРРР, ГГ:ХХ) instead of PHP format characters.
     *
     * @param  string  $message
     * @param  string  $attribute
     * @param  string  $rule
     * @param  array  $parameters
     * @return string
     */
    #[Override]
    protected function replaceDateFormat($message, $attribute, $rule, $parameters): string
    {
        $format = strtr($parameters[0], __('validation.date_format_letters'));

        return str_replace(':format', $format, $message);
    }
}
