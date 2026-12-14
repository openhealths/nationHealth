<?php

declare(strict_types=1);

namespace App\Livewire\Immunization;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\ImmunizationSync;
use App\Livewire\EncounterPackage\Forms\EncounterCancellationForm;
use App\Livewire\Person\Records\BasePatientComponent;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Immunization;
use App\Repositories\MedicalEvents\Repository;
use App\Rules\InDictionary;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\HandlesEncounterCancellation;
use App\Traits\HandlesSyncBatch;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\WithPagination;
use Throwable;

class ImmunizationIndex extends BasePatientComponent
{
    use BatchLegalEntityQueries;
    use HandlesEncounterCancellation;
    use HandlesSyncBatch;
    use WithPagination;

    public EncounterCancellationForm $form;

    /**
     * Filter dropdown options the user can pick from to narrow the immunizations search.
     *
     * @var array
     */
    public array $vaccines = [];

    public array $encounters = [];

    public array $episodes = [];

    /**
     * Bound search filter values applied when querying immunizations.
     *
     * @var string
     */
    #[Url(as: 'vaccine_code', except: '')]
    public string $filterCode = '';

    #[Url(as: 'episode', except: '')]
    public string $filterEpisodeId = '';

    #[Url(as: 'encounter', except: '')]
    public string $filterEncounterId = '';

    #[Url(as: 'date_from', except: '')]
    public string $filterDateFrom = '';

    #[Url(as: 'date_to', except: '')]
    public string $filterDateTo = '';

    /**
     * Validated filters of the active eHealth search, used for every page of its results.
     *
     * @var array
     */
    #[Locked]
    public array $appliedFilters = [];

    public bool $showAdditionalParams = false;

    public string $syncStatus = '';

    protected array $dictionaryNames = [
        'eHealth/cancellation_reasons',
        'eHealth/vaccine_codes',
        'eHealth/vaccination_routes',
        'eHealth/immunization_body_sites',
        'eHealth/immunization_report_origins',
        'eHealth/reason_explanations',
        'eHealth/reason_not_given_explanations',
        'eHealth/immunization_dosage_units',
        'eHealth/vaccination_authorities',
        'eHealth/vaccination_target_diseases',
        'eHealth/encounter_classes',
    ];

    protected function getSyncStatus(string $entityType): ?string
    {
        return $this->syncStatus ?: null;
    }

    protected function getBatchName(string $entityType): string
    {
        return ImmunizationSync::BATCH_NAME;
    }

    protected function getJobClass(string $entityType): string
    {
        return ImmunizationSync::class;
    }

    protected function getEntityConstant(string $entityType): string
    {
        return LegalEntity::ENTITY_IMMUNIZATION;
    }

    protected function onSyncStatusChanged(string $entityType, JobStatus $status): void
    {
        $this->syncStatus = $status->value;
    }

    protected function initializeComponent(): void
    {
        $this->getDictionary();

        $this->syncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_IMMUNIZATION) ?? '';

        $this->loadFilterOptions();

        if ($this->isEHealthSearch) {
            $this->isEHealthSearch = false;
            $this->applySearchFilters();
        }
    }

    #[Computed]
    public function paginatedImmunizations(): LengthAwarePaginator
    {
        return $this->isEHealthSearch
            ? $this->searchImmunizationsFromEHealth()
            : $this->paginateLocalImmunizations();
    }

    public function search(): void
    {
        $this->applySearchFilters();
        $this->resetPage();
    }

    public function sync(): void
    {
        if ($this->cannotStartSync('immunization')) {
            return;
        }

        if ($this->shouldResumeSync('immunization') && $this->handleResumeLogic('immunization')) {
            return;
        }

        try {
            $response = EHealth::immunization()->getBySearchParams($this->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing immunizations');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::immunization()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing immunizations');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages('immunization');
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_IMMUNIZATION);
            Session::flash('success', __('immunizations.messages.synced_successfully'));
        }

        $this->loadFilterOptions();

        $this->isEHealthSearch = false;
        $this->resetPage();
    }

    /**
     * Open the page of an immunization from the list or the eHealth search, storing it first when it is not in the
     * database yet.
     *
     * @param  string  $immunizationId
     * @return void
     */
    public function view(string $immunizationId): void
    {
        $immunization = Immunization::forPatient($this->patient())->whereUuid($immunizationId)->first()
            ?? $this->storeSearchedImmunization($immunizationId);

        if ($immunization === null) {
            return;
        }

        if (Auth::user()->cannot('view', [$immunization, $this->patient()])) {
            Session::flash('error', __('immunizations.policy.view'));

            return;
        }

        if ($this->prepersonId !== null) {
            $this->redirectRoute(
                'prepersons.immunizations.view',
                [legalEntity(), 'preperson' => $this->prepersonId, 'immunization' => $immunization->id],
                navigate: true,
            );

            return;
        }

        $this->redirectRoute(
            'persons.immunizations.view',
            [legalEntity(), 'person' => $this->personId, 'immunization' => $immunization->id],
            navigate: true,
        );
    }

    public function resetFilters(): void
    {
        $this->reset([
            'filterCode',
            'filterEpisodeId',
            'filterEncounterId',
            'filterDateFrom',
            'filterDateTo',
            'isEHealthSearch',
            'appliedFilters',
        ]);

        $this->resetValidation();
        $this->resetPage();
    }

    /**
     * Store an immunization found through the eHealth search, so that it has a page to open.
     *
     * @param  string  $immunizationId
     * @return Immunization|null
     */
    protected function storeSearchedImmunization(string $immunizationId): ?Immunization
    {
        try {
            $response = EHealth::immunization()->getById($this->uuid, $immunizationId);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while loading the immunization');

            return null;
        }

        try {
            Repository::immunization()->sync($this->patient(), $response->validate());

            return Immunization::forPatient($this->patient())->whereUuid($immunizationId)->firstOrFail();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while storing the immunization');

            return null;
        }
    }

    /**
     * Paginate locally stored (synced) immunizations straight from the database.
     *
     * @return LengthAwarePaginator
     */
    protected function paginateLocalImmunizations(): LengthAwarePaginator
    {
        $paginator = Immunization::forPatient($this->patient())
            ->notInDraftEncounter($this->patient())
            ->withAllRelations()
            ->recentlyUpdatedFirst()
            ->paginate(config('pagination.per_page'));

        $paginator->setCollection(collect(Arr::toCamelCase($paginator->getCollection()->toArray())));

        return $paginator;
    }

    /**
     * Fetch a single page of immunizations from the eHealth API for the active search filters.
     *
     * @return LengthAwarePaginator
     */
    protected function searchImmunizationsFromEHealth(): LengthAwarePaginator
    {
        $perPage = config('pagination.per_page');
        $page = $this->getPage();

        $params = array_filter([
            ...$this->appliedFilters,
            'page' => $page,
            'page_size' => $perPage,
        ]);

        try {
            $response = EHealth::immunization()->getBySearchParams($this->uuid, $params);
            $immunizations = Arr::toCamelCase($this->formatDatesForDisplay($response->validate()));
            $total = $response->getPaging()['total_entries'];
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while loading immunizations');
            $immunizations = [];
            $total = 0;
        }

        return new LengthAwarePaginator(collect($immunizations), $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
    }

    protected function loadFilterOptions(): void
    {
        $this->episodes = Repository::episode()->getByPersonId($this->patient());
        $this->encounters = Repository::encounter()->getByPersonId($this->patient());
    }

    /**
     * Validate the search filters and keep them for every page of the eHealth search.
     *
     * @return void
     */
    protected function applySearchFilters(): void
    {
        $this->validate($this->filterValidationRules());

        $this->appliedFilters = array_filter([
            'vaccine_code' => $this->filterCode ?: null,
            'encounter_id' => $this->filterEncounterId ?: null,
            'episode_id' => $this->filterEpisodeId ?: null,
            'date_from' => $this->filterDateFrom ?: null,
            'date_to' => $this->filterDateTo ?: null,
        ]);

        $this->isEHealthSearch = true;
    }

    protected function filterValidationRules(): array
    {
        return [
            'filterCode' => ['nullable', 'string', new InDictionary('eHealth/vaccine_codes')],
            'filterEncounterId' => ['nullable', 'uuid'],
            'filterEpisodeId' => ['nullable', 'uuid'],
            'filterDateFrom' => ['nullable', 'date_format:' . config('app.date_format')],
            'filterDateTo' => ['nullable', 'date_format:' . config('app.date_format')],
        ];
    }

    /**
     * Name the filter fields the way they are labeled for the user.
     *
     * @return array
     */
    protected function validationAttributes(): array
    {
        return [
            'filterCode' => __('immunizations.vaccine_code'),
            'filterEncounterId' => __('encounters.plural'),
            'filterEpisodeId' => __('episodes.plural'),
            'filterDateFrom' => __('forms.filter_date_range'),
            'filterDateTo' => __('forms.filter_date_range'),
        ];
    }

    /**
     * @inheritDoc
     */
    protected function encounterCancellationForm(): EncounterCancellationForm
    {
        return $this->form;
    }

    /**
     * @inheritDoc
     */
    protected function afterEncounterCancelled(): void
    {
        $this->isEHealthSearch = false;
        $this->resetPage();
    }

    public function render(): View
    {
        return view('livewire.immunization.immunizations');
    }
}
