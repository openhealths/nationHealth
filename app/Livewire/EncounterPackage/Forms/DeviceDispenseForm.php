<?php

declare(strict_types=1);

namespace App\Livewire\EncounterPackage\Forms;

use App\Enums\DeviceDispense\Status;
use App\Enums\Person\DeviceRequestStatus;
use App\Enums\User\Role;
use App\Rules\InDictionary;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Form;

class DeviceDispenseForm extends Form
{
    public array $deviceDispenses = [];

    protected function rules(): array
    {
        return [
            'deviceDispenses' => ['nullable', 'array', Rule::prohibitedIf($this->component->employeeType === Role::MED_COORDINATOR->value)],
            'deviceDispenses.*' => ['required', 'array'],
            'deviceDispenses.*.uuid' => ['nullable', 'uuid'],
            'deviceDispenses.*.primarySource' => ['required', 'boolean'],
            'deviceDispenses.*.reportOriginCode' => Rule::forEach(
                function (mixed $value, string $attribute): array {
                    $index = (int) explode('.', Str::after($attribute, 'deviceDispenses.'))[0];
                    $primarySource = (bool) ($this->deviceDispenses[$index]['primarySource'] ?? true);

                    return [
                        Rule::requiredIf(!$primarySource),
                        Rule::prohibitedIf($primarySource),
                        'nullable',
                        'string',
                        new InDictionary('eHealth/report_origins')
                    ];
                }
            ),
            'deviceDispenses.*.externalProviderName' => [
                'required_with:deviceDispenses.*.externalProviderEdrpou',
                'nullable',
                'string',
                'max:255'
            ],
            'deviceDispenses.*.externalProviderEdrpou' => [
                'required_with:deviceDispenses.*.externalProviderName',
                'nullable',
                'string',
                'regex:/^[0-9]{8}$/'
            ],
            'deviceDispenses.*.basedOnId' => [
                'nullable',
                'uuid',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (!$value) {
                        return;
                    }

                    $deviceRequest = collect($this->component->deviceRequests)->firstWhere('uuid', $value);

                    // Encounter Package: "Device request with program can not be referenced".
                    if (
                        !$deviceRequest
                        || strtolower((string) ($deviceRequest['status'] ?? '')) !== DeviceRequestStatus::ACTIVE->value
                        || ($deviceRequest['intent'] ?? null) !== 'order'
                        || !empty($deviceRequest['programId'])
                    ) {
                        $fail(__('device-dispenses.validation.device_request_not_available'));
                    }
                },
            ],
            'deviceDispenses.*.details' => ['required', 'array', 'min:1'],
            'deviceDispenses.*.details.*' => ['required', 'array'],
            'deviceDispenses.*.details.*.quantityCode' => [
                'required',
                'string',
                new InDictionary('device_unit'),
                function (string $attribute, mixed $value, Closure $fail): void {
                    $index = (int) explode('.', Str::after($attribute, 'deviceDispenses.'))[0];
                    $basedOnId = $this->deviceDispenses[$index]['basedOnId'] ?? null;

                    if (!$basedOnId) {
                        return;
                    }

                    $deviceRequest = collect($this->component->deviceRequests)
                        ->firstWhere('uuid', $basedOnId);

                    $quantityCode = $deviceRequest['quantityCode'] ?? null;

                    if ($quantityCode !== null && $quantityCode !== $value) {
                        $fail(__('device-dispenses.validation.quantity_unit_not_matching_request'));
                    }
                },
            ],
            'deviceDispenses.*.partOfId' => [
                'nullable',
                'uuid',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (!$value) {
                        return;
                    }

                    if (!collect($this->component->procedureForm->procedures)->contains('uuid', $value)) {
                        $fail(__('device-dispenses.validation.procedure_not_found'));
                    }
                },
            ],
            'deviceDispenses.*.performerId' => [
                'required_with:deviceDispenses',
                'uuid',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (($this->component->deviceDispenseEmployee['uuid'] ?? null) !== $value) {
                        $fail(__('device-dispenses.validation.employee_not_found'));
                    }
                },
            ],
            'deviceDispenses.*.locationId' => [
                'required_with:deviceDispenses',
                'uuid',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (!collect($this->component->divisions)->contains('uuid', $value)) {
                        $fail(__('device-dispenses.validation.division_not_found'));
                    }
                },
            ],
            'deviceDispenses.*.whenHandedOverDate' => [
                'required_with:deviceDispenses',
                'date',
                'date_equals:' . (($this->component->form->encounter['periodDate'] ?? '') ?: 'today'),
            ],
            'deviceDispenses.*.whenHandedOverTime' => ['required_with:deviceDispenses', 'date_format:H:i'],
            'deviceDispenses.*.details.*.quantity' => Rule::forEach(
                function (mixed $value, string $attribute): array {
                    $index = (int) explode('.', Str::after($attribute, 'deviceDispenses.'))[0];
                    $detailIndex = (int) explode('.', Str::after($attribute, 'deviceDispenses.'))[2];

                    return [
                        'bail',
                        'required',
                        'integer',
                        'min:1',
                        function (string $attribute, mixed $value, Closure $fail) use ($index, $detailIndex): void {
                            $detail = $this->deviceDispenses[$index]['details'][$detailIndex] ?? [];

                            if (($detail['deviceSelectionType'] ?? null) !== 'model') {
                                return;
                            }

                            $deviceDefinition = dictionary()->deviceDefinitions()
                                ->firstWhere('id', $detail['deviceDefinitionId'] ?? null);

                            $packagingCount = (int) data_get($deviceDefinition, 'packaging.packaging_count', 0);

                            if ($packagingCount > 0 && (int) $value % $packagingCount !== 0) {
                                $fail(__('care-plan.device_quantity_packaging', ['count' => $packagingCount]));
                            }
                        },
                        function (string $attribute, mixed $value, Closure $fail) use ($index): void {
                            $basedOnId = $this->deviceDispenses[$index]['basedOnId'] ?? null;

                            if (!$basedOnId) {
                                return;
                            }

                            $deviceRequest = collect($this->component->deviceRequests)
                                ->firstWhere('uuid', $basedOnId);

                            if (!$deviceRequest) {
                                return;
                            }

                            if (!($deviceRequest['quantityDetailsLoaded'] ?? false)) {
                                $fail(__('device-dispenses.validation.remaining_quantity_unavailable'));

                                return;
                            }

                            if (!($deviceRequest['hasQuantityLimit'] ?? true)) {
                                return;
                            }

                            $remainingQuantity = $deviceRequest['remainingQuantity'] ?? null;

                            if (!is_numeric($remainingQuantity)) {
                                $fail(__('device-dispenses.validation.remaining_quantity_unavailable'));

                                return;
                            }

                            $totalQuantity = collect($this->deviceDispenses)
                                ->filter(static fn (mixed $deviceDispense): bool => is_array($deviceDispense))
                                ->where('basedOnId', $basedOnId)
                                ->flatMap(
                                    static fn (array $deviceDispense): array =>
                                        is_array($deviceDispense['details'] ?? null)
                                            ? array_values($deviceDispense['details'])
                                            : []
                                )
                                ->filter(
                                    static fn (mixed $detail): bool =>
                                        is_array($detail)
                                        && filter_var(
                                            $detail['quantity'] ?? null,
                                            FILTER_VALIDATE_INT,
                                            ['options' => ['min_range' => 1]]
                                        ) !== false
                                )
                                ->sum(static fn (array $detail): int => (int) $detail['quantity']);

                            if ($totalQuantity > (int) $remainingQuantity) {
                                $fail(__('device-dispenses.validation.quantity_exceeds_remaining'));
                            }
                        },
                    ];
                }
            ),
            'deviceDispenses.*.details.*.deviceSelectionType' => [
                'required',
                Rule::in(['type', 'model']),
            ],
            'deviceDispenses.*.details.*.deviceCode' => Rule::forEach(function (mixed $value, string $attribute): array {
                $index = explode('.', Str::after($attribute, 'deviceDispenses.'))[0];
                $detailIndex = (int) explode('.', Str::after($attribute, 'deviceDispenses.'))[2];
                $type = $this->deviceDispenses[$index]['details'][$detailIndex]['deviceSelectionType'] ?? '';

                return [
                    Rule::requiredIf($type === 'type'),
                    $type === 'model' ? 'prohibited' : 'nullable',
                    'string',
                    new InDictionary('device_definition_classification_type'),
                    function (string $attribute, mixed $value, Closure $fail) use ($index): void {
                        if (!$value) {
                            return;
                        }

                        $basedOnId = $this->deviceDispenses[$index]['basedOnId'] ?? null;

                        if (!$basedOnId) {
                            return;
                        }

                        $deviceRequest = collect($this->component->deviceRequests)
                            ->firstWhere('uuid', $basedOnId);

                        if (
                            !$deviceRequest
                            || ($deviceRequest['deviceSelectionType'] ?? '') !== 'type'
                            || ($deviceRequest['deviceId'] ?? null) !== $value
                        ) {
                            $fail(__('device-dispenses.validation.device_not_matching_request'));
                        }
                    },
                ];
            }),
            'deviceDispenses.*.details.*.deviceDefinitionId' => Rule::forEach(
                function (mixed $value, string $attribute): array {
                    $index = (int) explode('.', Str::after($attribute, 'deviceDispenses.'))[0];
                    $detailIndex = explode('.', Str::after($attribute, 'deviceDispenses.'))[2];
                    $type = $this->deviceDispenses[$index]['details'][$detailIndex]['deviceSelectionType'] ?? '';

                    return [
                        Rule::requiredIf($type === 'model'),
                        $type === 'type' ? 'prohibited' : 'nullable',
                        'uuid',
                        function (string $attribute, mixed $value, Closure $fail): void {
                            if (!$value) {
                                return;
                            }

                            if (!collect($this->component->dictionaries['custom/device_definitions'])
                                ->contains('id', $value)) {
                                $fail(__('device-dispenses.validation.device_definition_not_found'));
                            }
                        },
                        function (string $attribute, mixed $value, Closure $fail): void {
                            if (!$value) {
                                return;
                            }

                            $index = (int) explode('.', Str::after($attribute, 'deviceDispenses.'))[0];
                            $basedOnId = $this->deviceDispenses[$index]['basedOnId'] ?? null;

                            if (!$basedOnId) {
                                return;
                            }

                            $deviceRequest = collect($this->component->deviceRequests)->firstWhere('uuid', $basedOnId);

                            if (!$deviceRequest) {
                                $fail(__('device-dispenses.validation.device_not_matching_request'));

                                return;
                            }

                            if (($deviceRequest['deviceSelectionType'] ?? '') === 'model') {
                                if (($deviceRequest['deviceId'] ?? null) !== $value) {
                                    $fail(__('device-dispenses.validation.device_not_matching_request'));
                                }

                                return;
                            }

                            $deviceDefinition = collect($this->component->dictionaries['custom/device_definitions'])
                                ->firstWhere('id', $value);

                            if (
                                !$deviceDefinition
                                || !in_array($deviceRequest['deviceId'] ?? '', $deviceDefinition['typeCodes'] ?? [], true)
                            ) {
                                $fail(__('device-dispenses.validation.device_not_matching_request'));
                            }
                        },
                    ];
                }
            ),
            'deviceDispenses.*.note' => ['nullable', 'string', 'max:3000'],
            'deviceDispenses.*.supportingInfo' => ['nullable', 'array'],
            'deviceDispenses.*.supportingInfo.*.uuid' => ['required', 'uuid'],
            'deviceDispenses.*.supportingInfo.*.type' => [
                'required',
                Rule::in([
                    'diagnostic_report',
                    'observation',
                    'condition',
                    'procedure',
                    'encounter',
                    'episode',
                ]),
            ],
            'deviceDispenses.*.status' => [
                'nullable',
                Rule::in([Status::COMPLETED->value]),
            ],
        ];
    }
}
