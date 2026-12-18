<?php

declare(strict_types=1);

namespace App\Livewire\Equipment\Forms;

use App\Enums\Equipment\{AvailabilityStatus, Status};
use App\Enums\Status as BaseStatus;
use App\Rules\InDictionary;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;
use Livewire\Form;

class EquipmentForm extends Form
{
    public array $names = [['name' => '', 'type' => '']];
    public ?string $type = null;
    public ?string $serialNumber = null;
    public string $status;
    public string $recorder;
    public ?string $divisionId = null;
    public string $availabilityStatus;
    public ?string $inventoryNumber = null;
    public ?string $manufacturer = null;
    public ?string $manufactureDate = null;
    public ?string $expirationDate = null;
    public ?string $modelNumber = null;
    public ?string $lotNumber = null;
    public ?string $note = null;

    public ?string $parentId = null;
    public ?string $deviceDefinitionId = null;
    public ?array $properties = null;
    public ?string $uuid = null;
    public ?string $errorReason = null;

    /**
     * Rules based on: https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/17571807355/REST+API+Create+equipment+API-007-028-0001#Request-data-validation
     *
     * @return array
     */
    public function rules(): array
    {
        $requiredTypes = config('ehealth.equipment.types_with_required_serial_number', []);

        return [
            'names' => ['required', 'array', 'min:1'],
            'names.*.name' => ['required', 'string', 'max:255'],
            'names.*.type' => ['required', 'string', 'max:255', new InDictionary('device_name_type'), 'distinct'],
            'type' => [
                'required',
                'string',
                'max:255',
                new InDictionary('device_definition_classification_type'),
            ],
            'serialNumber' => [
                'nullable',
                'string',
                'max:255',
                Rule::requiredIf(fn() => in_array($this->type, $requiredTypes, true)),
            ],
            'status' => ['required', 'string', Rule::in(Status::ACTIVE)],
            'recorder' => ['required', 'uuid', Rule::in(array_column($this->component->recorders, 'uuid'))],
            'divisionId' => [
                'nullable',
                'uuid',
                Rule::exists('divisions', 'uuid')
                    ->where('status', BaseStatus::ACTIVE)
                    ->where('legal_entity_id', legalEntity()->id),
            ],
            'availabilityStatus' => ['required', 'string', Rule::in(AvailabilityStatus::AVAILABLE)],
            'inventoryNumber' => [
                'nullable',
                'string',
                'max:255',
                // Uniqueness is required only among active equipment of the legal entity, as eHealth checks it
                Rule::unique('equipments', 'inventory_number')
                    ->where(static fn(Builder $query) => $query->where('legal_entity_id', legalEntity()->id)
                        ->where('status', Status::ACTIVE))
                    ->ignore($this->component->equipmentId),
            ],
            'manufacturer' => ['nullable', 'string', 'max:255'],
            'manufactureDate' => [
                'nullable',
                Rule::date()->beforeOrEqual(today()->format(config('app.date_format'))),
            ],
            'expirationDate' => ['nullable', 'date_format:' . config('app.date_format')],
            'modelNumber' => ['nullable', 'string', 'max:255'],
            'lotNumber' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
            'parentId' => [
                'nullable',
                'uuid',
                Rule::exists('equipments', 'uuid')
                    ->where('status', Status::ACTIVE)
                    ->where('legal_entity_id', legalEntity()->id),
            ],
            'properties' => ['nullable', 'array', 'list'],
            'properties.*' => [
                'bail',
                'required',
                'array:type,valueInteger,valueDecimal,valueBoolean,valueString',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    $values = array_filter(
                        [
                            $value['valueInteger'] ?? null,
                            $value['valueDecimal'] ?? null,
                            $value['valueBoolean'] ?? null,
                            $value['valueString'] ?? null,
                        ],
                        static fn(mixed $value): bool => $value !== null && $value !== '',
                    );

                    if (count($values) !== 1 || !filled(reset($values))) {
                        $fail(__('equipments.validation.property_single_value'));
                    }
                },
            ],
            'properties.*.type' => [
                'required',
                'string',
                'max:255',
                new InDictionary('device_properties'),
            ],
            'properties.*.valueInteger' => ['nullable', 'integer:strict'],
            'properties.*.valueDecimal' => ['nullable', 'numeric:strict'],
            'properties.*.valueBoolean' => ['nullable', 'boolean:strict'],
            'properties.*.valueString' => ['nullable', 'string', 'max:255'],
            'deviceDefinitionId' => [
                'bail',
                'nullable',
                'uuid',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $definition = dictionary()->deviceDefinitions()
                        ->firstWhere('id', $value);

                    if ($definition === null) {
                        $fail(__('validation.exists', [
                            'attribute' => __('devices.definition'),
                        ]));

                        return;
                    }

                    $matchesType = collect($definition['classification_types'] ?? [])
                        ->contains(
                            fn(array $classificationType): bool
                                => $classificationType['system'] === 'device_definition_classification_type'
                                && (string) $classificationType['code'] === $this->type,
                        );

                    if (!$matchesType) {
                        $fail(__('equipments.api_errors.device_definition_type_mismatch'));
                    }
                },
            ],
        ];
    }

    /**
     * Redefine field names for error messages.
     *
     * @return array
     */
    protected function validationAttributes(): array
    {
        return [
            'type' => __('equipments.type_medical_device'),
            'divisionId' => __('forms.division_name'),
            'deviceDefinitionId' => __('devices.definition'),
            'properties.*.type' => __('equipments.property'),
        ];
    }
}
