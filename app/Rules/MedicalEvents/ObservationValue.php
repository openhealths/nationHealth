<?php

declare(strict_types=1);

namespace App\Rules\MedicalEvents;

use App\Repositories\Repository;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Checks that an observation carries a value or at least one filled component, the same fields the observation
 * mapper builds the eHealth value from, as eHealth rejects an observation that has neither.
 */
class ObservationValue implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @param  Closure  $fail
     * @return void
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_array($value)) {
            return;
        }

        $code = $value['codeCode'] ?? null;
        if (is_string($code)) {
            /*
             * Look up which answer lists this observation needs. The form might send the wrong list name.
             * For example, observation 95127-7 uses eHealth/LOINC/LL1937-3 (Present or Absent).
             */
            $repository = Repository::observationConfig();
            [$binding, $type] = $repository->valueMap()[$code] ?? [null, null];
            $bindings = $type === 'valueCodeableConcept' ? [$binding] : [];
            foreach ($repository->componentMap()[$code]['components'] ?? [] as $component) {
                if ($component['required'] && $component['valueType'] === 'valueCodeableConcept') {
                    $bindings[] = $component['binding'];
                }
            }

            /*
             * The form can still open with an empty dropdown. A request could still send LA9633-4 (Present).
             * If LL1937-3 is missing, we can't verify even that answer, so we reject the observation.
             */
            if ($bindings && array_diff($bindings, dictionary()->basics()->pluck('name')->all())) {
                $fail(__('observations.validation.answer_list_unavailable'));

                return;
            }
        }

        $hasValue = ($value['valueQuantityValue'] ?? '') !== ''
            || filled($value['valueCodeableConcept'] ?? null)
            || filled($value['valueSampledData'] ?? null)
            || filled($value['valueString'] ?? null)
            || isset($value['valueBoolean'])
            || filled($value['valueTime'] ?? null);

        $hasComponent = collect($value['components'] ?? [])->contains(
            static fn (array $component): bool => filled($component['valueCode'] ?? null)
                || ($component['valueQuantityValue'] ?? '') !== ''
        );

        if (!$hasValue && !$hasComponent) {
            $fail(__('observations.validation.value_required', [
                'observation' => __('observations.position', ['position' => (int) last(explode('.', $attribute)) + 1])
            ]));
        }
    }
}
