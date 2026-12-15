<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\Icd10;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class InDictionary implements ValidationRule
{
    /**
     * Static cache for dictionary keys to avoid repeated lookups within same request
     */
    protected static array $dictionaryCache = [];

    /**
     * Create a new rule instance.
     *
     * @param  string|array  $dictionaryNames  One or multiple dictionary names to check against
     */
    public function __construct(protected string|array $dictionaryNames) {}

    /**
     * Run the validation rule.
     *
     * @param  string  $attribute  The name of the attribute being validated
     * @param  mixed  $value  The value of the attribute being validated
     * @param  Closure(string): PotentiallyTranslatedString  $fail  The callback to invoke if validation fails
     * @return void
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Normalize dictionary names to array for unified processing
        $names = is_array($this->dictionaryNames)
            ? $this->dictionaryNames
            : [$this->dictionaryNames];

        // A flag to determine if the value exists in at least one dictionary
        $isValid = false;

        foreach ($names as $name) {
            // Check if we already have this dictionary cached in current request
            if (!isset(self::$dictionaryCache[$name])) {
                if ($name === 'eHealth/ICF/classifiers') {
                    self::$dictionaryCache[$name] = dictionary()->basics()
                        ->byName('eHealth/ICF/classifiers', false)
                        ->flattenedChildValues()
                        ->keys()
                        ->toArray();
                } elseif ($name === 'eHealth/ICD10_AM/condition_codes') {
                    self::$dictionaryCache[$name] = Icd10::pluck('code')->toArray();
                } elseif (in_array($name, ['eHealth/assistive_products', 'eHealth/assistive_devices'], true)) {
                    self::$dictionaryCache[$name] = dictionary()->basics()
                        ->byName($name, false)
                        ->flattenedChildValues()
                        ->keys()
                        ->map(static fn(int|string $key): string => (string) $key)
                        ->toArray();
                } elseif ($name === 'device_definition_classification_type') {
                    // Convert all keys to string
                    self::$dictionaryCache[$name] = dictionary()->basics()
                        ->byName('device_definition_classification_type', false)
                        ->asCodeDescription()
                        ->keys()
                        ->map(static fn(int|string $key) => (string) $key)
                        ->toArray();
                } else {
                    // Numeric codes become integer array keys, while the validated value arrives as a string
                    self::$dictionaryCache[$name] = array_map(
                        'strval',
                        array_keys(dictionary()->basics()->byName($name, false)->asCodeDescription()->toArray()),
                    );
                }
            }

            if (in_array(is_int($value) ? (string) $value : $value, self::$dictionaryCache[$name], true)) {
                $isValid = true;
                break;
            }
        }

        // Fail validation if value not found in any dictionary
        if (!$isValid) {
            $fail(__('Недопустиме значення: ' . $value . ' для :attribute'));
        }
    }
}
