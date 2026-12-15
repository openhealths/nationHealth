<?php

declare(strict_types=1);

namespace App\Livewire\Division\HealthcareService;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\HealthcareService\Ehealth as EhealthData;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\Division\Forms\HealthcareServiceForm as Form;
use App\Models\Division;
use App\Models\HealthcareService;
use App\Models\LegalEntity;
use App\Models\License;
use App\Traits\FormTrait;
use App\Traits\WorkTimeUtilities;
use Carbon\CarbonInterface;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class HealthcareServiceComponent extends Component
{
    use FormTrait;
    use WorkTimeUtilities;

    public Form $form;

    public string $divisionName;

    #[Locked]
    public int $divisionId;

    public bool $working = false;

    /**
     * Used to indicate is it edit page, if so update DB row instead of create new one.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $healthcareServiceId = null;

    /**
     * Is in view mode.
     *
     * @var bool
     */
    public bool $isDisabled = false;

    protected array $dictionaryNames = [
        'HEALTHCARE_SERVICE_CATEGORIES',
        'SPECIALITY_TYPE',
        'PROVIDING_CONDITION',
        'HEALTHCARE_SERVICE_PHARMACY_DRUGS_TYPES',
    ];

    /**
     * Prepare the form shared by the create, edit and view pages: dictionaries allowed for the legal entity type
     * and the division.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Division  $division
     * @param  CarbonInterface|string|null  $at  Creation moment of the service shown, for the wording of its codes
     * @return void
     */
    protected function baseMount(LegalEntity $legalEntity, Division $division, CarbonInterface|string|null $at = null): void
    {
        $this->getDictionary($at);

        // The current configuration limits what can be chosen; a stored service keeps the names of its codes even when
        // they are no longer allowed
        if (blank($at)) {
            $this->dictionaries['HEALTHCARE_SERVICE_CATEGORIES'] = $this->getDictionariesFields(
                config('ehealth.healthcare_service.categories.' . legalEntity()->type->name, []),
                'HEALTHCARE_SERVICE_CATEGORIES',
            );
            $this->dictionaries['PROVIDING_CONDITION'] = $this->getDictionariesFields(
                config('ehealth.legal_entity_' . strtolower(legalEntity()->type->name) . '_providing_conditions', []),
                'PROVIDING_CONDITION',
            );
        }

        $this->divisionName = $division->name;
        $this->form->divisionIds = [$division->uuid];
        $this->divisionId = $division->id;
    }

    /**
     * Categories that require each conditional field, consumed by the frontend to toggle field visibility.
     *
     * @return array
     */
    #[Computed]
    public function categoryRequiredFields(): array
    {
        $categoryCodes = array_keys($this->dictionaries['HEALTHCARE_SERVICE_CATEGORIES'] ?? []);

        return [
            'speciality' => config('ehealth.healthcare_service.speciality_type_field_required_for_categories', []),
            'providingCondition' => config('ehealth.healthcare_service.providing_condition_field_required_for_categories', []),
            'type' => config('ehealth.healthcare_service.type_field_required_for_categories', []),
            'license' => array_values(
                array_filter(
                    $categoryCodes,
                    static fn(string $categoryCode): bool => filled(
                        config("ehealth.healthcare_service.license_type.$categoryCode"),
                    ),
                ),
            ),
        ];
    }

    /**
     * Licenses to choose from by category: each category that needs a license takes one of its own type, active and
     * not expired, as the form accepts it.
     *
     * @return array
     */
    #[Computed]
    public function licenseOptions(): array
    {
        $licenseTypes = config('ehealth.healthcare_service.license_type', []);

        $licenses = legalEntity()->licenses()
            ->whereIn('type', $licenseTypes)
            ->whereIsActive(true)
            ->where(static function (Builder $query): void {
                $query->where('expiry_date', '>=', now()->toDateString())->orWhereNull('expiry_date');
            })
            ->get(['uuid', 'type']);

        return array_map(
            static fn(string $licenseType): array => $licenses
                ->filter(static fn(License $license): bool => $license->type->value === $licenseType)
                ->mapWithKeys(static fn(License $license): array => [$license->uuid => $license->type->label()])
                ->all(),
            $licenseTypes,
        );
    }

    /**
     * Speciality types as the list of options the searchable select expects.
     *
     * @return array
     */
    #[Computed]
    public function specialityTypes(): array
    {
        return collect($this->dictionaries['SPECIALITY_TYPE'])
            ->map(static fn(string $name, string $code): array => ['code' => $code, 'name' => $name])
            ->values()
            ->all();
    }

    /**
     * Healthcare service of the edit and view pages.
     *
     * @return HealthcareService
     */
    #[Computed]
    public function healthcareService(): HealthcareService
    {
        return HealthcareService::findOrFail($this->healthcareServiceId);
    }

    /**
     * Validate form; on failure flash the first error and fill the error bag.
     *
     * @return bool
     */
    protected function validateForm(): bool
    {
        try {
            $this->form->doValidation();

            return true;
        } catch (ValidationException $exception) {
            Session::flash('error', $this->form->notificationMessage($exception->validator->errors()));
            $this->setErrorBag($exception->validator->getMessageBag());

            return false;
        }
    }

    /**
     * Send a request to create the service in the division to the API
     *
     * @param  string  $divisionUuid
     * @return EHealthResponse|PromiseInterface|null
     */
    protected function createInEHealth(string $divisionUuid): EHealthResponse|PromiseInterface|null
    {
        $healthcareServiceEhealthMapped = objectMapper()->map($this->form, EhealthData::class);
        $healthcareServiceEhealthMapped->divisionId = $divisionUuid;

        try {
            return EHealth::healthcareService()->create($healthcareServiceEhealthMapped->toArray());
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when creating a healthcare service');

            return null;
        }
    }
}
