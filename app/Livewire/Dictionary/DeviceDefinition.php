<?php

declare(strict_types=1);

namespace App\Livewire\Dictionary;

use App\Classes\eHealth\EHealth;
use App\Enums\MedicalProgram\Type;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\LegalEntity;
use App\Services\Dictionary\MedicationProgramPicker;
use App\Traits\FormTrait;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class DeviceDefinition extends Component
{
    use FormTrait;
    use WithPagination;

    /**
     * List of programs for choosing 'medical_program_id'
     *
     * @var array
     */
    public array $programs;

    /**
     * List of classification types for filter dropdown
     *
     * @var array
     */
    public array $classificationTypes = [];

    /**
     * Selected program uuid for searching device definitions. Required param.
     *
     * @var string
     */
    public string $filterMedicalProgramId = '';

    /**
     * Filter by device name.
     *
     * @var string
     */
    public string $filterName = '';

    /**
     * Filter by model number.
     *
     * @var string
     */
    public string $filterModelNumber = '';

    /**
     * Filter by classification type code.
     *
     * @var string
     */
    public string $filterClassificationTypeCode = '';

    /**
     * Filters of the last search, so that paging ignores the values changed since then.
     *
     * @var array
     */
    #[Locked]
    public array $appliedFilters = [];

    #[Locked]
    public bool $embedded = false;

    public array $dictionaryNames = [
        'FUNDING_SOURCE',
        'SPECIALITY_TYPE',
        'device_definition_classification_type',
        'eHealth/assistive_devices',
        'device_definition_packaging_type',
        'device_unit',
    ];

    public function mount(LegalEntity $legalEntity): void
    {
        $this->getDictionary();

        $this->dictionaries['eHealth/assistive_devices'] = dictionary()->basics()
            ->byName('eHealth/assistive_devices')
            ->flattenedChildValues()
            ->toArray();

        $programs = dictionary()->medicalPrograms()
            ->where('is_active', '=', true)
            ->where('type', '=', Type::DEVICE->value);
        // The embedded catalog shows the program of an existing device request, so the user's choice is not narrowed there
        $this->programs = ($this->embedded ? $programs : MedicationProgramPicker::forCurrentUser($programs))
            ->values()
            ->toArray();

        // Prepare classification types for filter dropdown
        $this->classificationTypes = [];

        // Add from eHealth/assistive_devices dictionary
        foreach ($this->dictionaries['eHealth/assistive_devices'] as $code => $name) {
            $this->classificationTypes[] = [
                'code' => $code,
                'name' => $name,
                'system' => 'eHealth/assistive_devices',
            ];
        }

        // Add from device_definition_classification_type dictionary
        foreach ($this->dictionaries['device_definition_classification_type'] ?? [] as $code => $name) {
            $this->classificationTypes[] = [
                'code' => $code,
                'name' => $name,
                'system' => 'device_definition_classification_type',
            ];
        }

        if ($this->filterMedicalProgramId !== '') {
            $this->applySearchFilters();
        }
    }

    /**
     * Reset available filters.
     *
     * @return void
     */
    public function resetFilters(): void
    {
        $this->reset([
            'filterMedicalProgramId',
            'filterName',
            'filterClassificationTypeCode',
            'filterModelNumber',
            'appliedFilters',
        ]);
    }

    public function search(): void
    {
        try {
            $this->validate(['filterMedicalProgramId' => 'required']);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());
            $this->reset('appliedFilters');

            return;
        }

        $this->applySearchFilters();
        $this->resetPage();
    }

    #[Computed]
    public function deviceDefinitions(): LengthAwarePaginator
    {
        if ($this->appliedFilters === []) {
            return new LengthAwarePaginator([], 0, config('pagination.per_page'), 1);
        }

        $perPage = config('pagination.per_page');
        $currentPage = Paginator::resolveCurrentPage();

        // The list holds deactivated devices too, while only active ones may be prescribed
        $filters = [
            ...$this->appliedFilters,
            'is_active' => true,
            'page' => $currentPage,
            'page_size' => $perPage,
        ];

        try {
            $response = EHealth::deviceDefinition()->getMany($filters);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when searching for device definitions list.');

            return new LengthAwarePaginator([], 0, $perPage, 1);
        }

        return new LengthAwarePaginator(
            collect($response->getData()),
            $response->getPaging()['total_entries'],
            $perPage,
            $currentPage,
            [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'page',
            ],
        );
    }

    /**
     * Remember the entered filters for the search and its pages.
     *
     * @return void
     */
    protected function applySearchFilters(): void
    {
        $this->appliedFilters = array_filter([
            'medical_program_id' => $this->filterMedicalProgramId,
            'name' => trim($this->filterName),
            'classification_type_code' => $this->filterClassificationTypeCode,
            'model_number' => trim($this->filterModelNumber),
        ], static fn(string $value): bool => $value !== '');
    }

    public function render(): View
    {
        return view('livewire.dictionary.device-definition', [
            'deviceDefinitions' => $this->deviceDefinitions,
        ]);
    }
}
