<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Carbon\Carbon;
use ValueError;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Validation\ValidationRule;

class DateFormat implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  \Closure(string, ?string=): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $format = config('app.date_format');

        if (\is_string($value)) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);

                if ($date?->format($format) === $value) {
                    return;
                }
            } catch (InvalidFormatException | ValueError) {
                // Report parsing errors through the same validation message.
            }
        }

        $fail(__('validation.date_format', ['format' => $format]));
    }
}
