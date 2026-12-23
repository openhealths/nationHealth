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

class DrugList extends Component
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
     * Selected program uuid for searching drug list. Required param.
     *
     * @var string
     */
    public string $filterMedicalProgramId = '';

    /**
     * Filter by name.
     *
     * @var string
     */
    public string $filterInnmDosageName = '';

    /**
     * Filter by local name in ingredients.*.name array.
     *
     * @var string
     */
    public string $filterInnmName = '';

    /**
     * Filter by MEDICATION_FORM keys.
     *
     * @var string
     */
    public string $filterInnmDosageForm = '';

    /**
     * Filter by ATC code.
     *
     * @var string
     */
    public string $filterMedicationCodeAtc = '';

    /**
     * Filter by MR_BLANK_TYPES keys.
     *
     * @var string
     */
    public string $filterMrBlankType = '';

    /**
     * Filters of the last search, so that paging ignores the values changed since then.
     *
     * @var array
     */
    #[Locked]
    public array $appliedFilters = [];

    public array $dictionaryNames = ['MEDICATION_UNIT', 'MEDICATION_FORM', 'MR_BLANK_TYPES'];

    public function mount(LegalEntity $legalEntity): void
    {
        $this->getDictionary();

        $this->programs = MedicationProgramPicker::forCurrentUser(dictionary()->medicalPrograms()->where('type', Type::MEDICATION))
            ->map(fn(array $program) => [
                'id' => $program['id'],
                'name' => $program['name'],
            ])
            ->toArray();
    }

    /**
     * Reset available filters.
     *
     * @return void
     */
    public function resetFilters(): void
    {
        $this->reset(
            [
                'filterMedicalProgramId',
                'filterInnmDosageName',
                'filterInnmName',
                'filterInnmDosageForm',
                'filterMedicationCodeAtc',
                'filterMrBlankType',
                'appliedFilters',
            ],
        );
    }

    /**
     * Helper function for showing translation.
     *
     * @param  string  $unit
     * @return string
     */
    public function getMedicationUnit(string $unit): string
    {
        return $this->dictionaries['MEDICATION_UNIT'][$unit];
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

    /**
     * Drugs of the selected program that match the filters, null when the request failed.
     *
     * @return LengthAwarePaginator|null
     */
    #[Computed]
    public function drugs(): ?LengthAwarePaginator
    {
        if ($this->appliedFilters === []) {
            return new LengthAwarePaginator([], 0, config('pagination.per_page'), 1);
        }

        $perPage = config('pagination.per_page');
        $currentPage = Paginator::resolveCurrentPage();

        $filters = [
            ...$this->appliedFilters,
            'page' => $currentPage,
            'page_size' => $perPage,
        ];

        try {
            $response = EHealth::drug()->getMany($filters);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when searching for drugs list.');

            return null;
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
            'innm_dosage_name' => trim($this->filterInnmDosageName),
            'innm_name' => trim($this->filterInnmName),
            'innm_dosage_form' => $this->filterInnmDosageForm,
            'medication_code_atc' => $this->filterMedicationCodeAtc,
            'mr_blank_type' => $this->filterMrBlankType,
        ], static fn(string $value): bool => $value !== '');
    }

    public function render(): View
    {
        return view('livewire.dictionary.drug-list', ['drugs' => $this->drugs]);
    }
}
