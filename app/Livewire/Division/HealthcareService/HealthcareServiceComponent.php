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
use App\Traits\FormTrait;
use App\Traits\WorkTimeUtilities;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Eloquent\Collection;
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

    public Collection $licenses;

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
     * Prepare the form shared by the create, edit and view pages: dictionaries allowed for the legal entity type,
     * the division and the licenses to choose from.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Division  $division
     * @return void
     */
    protected function baseMount(LegalEntity $legalEntity, Division $division): void
    {
        $this->getDictionary();

        $this->dictionaries['HEALTHCARE_SERVICE_CATEGORIES'] = $this->getDictionariesFields(
            config('ehealth.healthcare_service.categories.' . legalEntity()->type->name, []),
            'HEALTHCARE_SERVICE_CATEGORIES',
        );
        $this->dictionaries['PROVIDING_CONDITION'] = $this->getDictionariesFields(
            config('ehealth.legal_entity_' . strtolower(legalEntity()->type->name) . '_providing_conditions', []),
            'PROVIDING_CONDITION',
        );

        $this->divisionName = $division->name;
        $this->form->divisionIds = [$division->uuid];
        $this->divisionId = $division->id;

        $this->licenses = $legalEntity->licenses()->get(['id', 'uuid', 'type']);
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
