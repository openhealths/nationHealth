<?php

declare(strict_types=1);

namespace App\Livewire\Observation;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\ObservationSync;
use App\Livewire\EncounterPackage\Forms\EncounterCancellationForm;
use App\Livewire\Person\Records\BasePatientComponent;
use App\Models\Declaration;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Device;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Observation;
use App\Models\MedicalEvents\Sql\Specimen;
use App\Repositories\MedicalEvents\Repository;
use App\Rules\InDictionary;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\HandlesEncounterCancellation;
use App\Traits\HandlesSyncBatch;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\WithPagination;
use Throwable;

class ObservationIndex extends BasePatientComponent
{
    use BatchLegalEntityQueries;
    use HandlesEncounterCancellation;
    use HandlesSyncBatch;
    use WithPagination;

    public EncounterCancellationForm $form;

    /**
     * Filter dropdown options the user can pick from to narrow the observations search.
     *
     * @var array
     */
    public array $episodes = [];

    public array $encounters = [];

    public array $diagnosticReports = [];

    public array $devices = [];

    public array $specimens = [];

    /**
     * Dictionary the code filter is picked from on the page. Only the code itself is sent to eHealth.
     *
     * @var string
     */
    #[Url(as: 'code_system', except: '')]
    public string $filterCodeSystem = '';

    /**
     * Bound search filter values applied when querying observations.
     *
     * @var string
     */
    #[Url(as: 'code', except: '')]
    public string $filterCode = '';

    #[Url(as: 'encounter', except: '')]
    public string $filterEncounterId = '';

    #[Url(as: 'diagnostic_report', except: '')]
    public string $filterDiagnosticReportId = '';

    #[Url(as: 'episode', except: '')]
    public string $filterEpisodeId = '';

    #[Url(as: 'issued_from', except: '')]
    public string $filterIssuedFrom = '';

    #[Url(as: 'issued_to', except: '')]
    public string $filterIssuedTo = '';

    #[Url(as: 'device', except: '')]
    public string $filterDeviceId = '';

    #[Url(as: 'specimen', except: '')]
    public string $filterSpecimenId = '';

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
        'eHealth/observation_categories',
        'eHealth/ICF/observation_categories',
        'eHealth/LOINC/observation_codes',
        'eHealth/custom/observation_codes',
        'eHealth/ICF/classifiers',
        'eHealth/observation_methods',
        'eHealth/observation_interpretations',
        'eHealth/body_sites',
        'eHealth/ucum/units',
        'eHealth/report_origins',
        'eHealth/eye_colour',
        'eHealth/hair_color',
        'eHealth/hair_length',
        'GENDER',
        'eHealth/rankin_scale',
        'eHealth/vaccination_covid_groups',
        'eHealth/occupation_type',
        'specimen_types',
    ];

    protected function getSyncStatus(string $entityType): ?string
    {
        return $this->syncStatus ?: null;
    }

    protected function getBatchName(string $entityType): string
    {
        return ObservationSync::BATCH_NAME;
    }

    protected function getJobClass(string $entityType): string
    {
        return ObservationSync::class;
    }

    protected function getEntityConstant(string $entityType): string
    {
        return LegalEntity::ENTITY_OBSERVATION;
    }

    protected function onSyncStatusChanged(string $entityType, JobStatus $status): void
    {
        $this->syncStatus = $status->value;
    }

    public function initializeComponent(): void
    {
        $this->getDictionary();

        $this->dictionaries['eHealth/ICF/classifiers'] = dictionary()->basics()
            ->byName('eHealth/ICF/classifiers')
            ->flattenedChildValues()
            ->toArray();

        $this->syncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_OBSERVATION) ?? '';

        $this->loadFilterOptions();

        if ($this->isEHealthSearch) {
            $this->isEHealthSearch = false;
            $this->applySearchFilters();
        }
    }

    /**
     * Whether the user has an active declaration or approval on the patient, which opens the observations of every legal entity.
     *
     * @return bool
     */
    #[Computed]
    public function hasPatientAccess(): bool
    {
        return Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists()
            || Approval::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists();
    }

    #[Computed]
    public function paginatedObservations(): LengthAwarePaginator
    {
        return $this->isEHealthSearch
            ? $this->searchObservationsFromEHealth()
            : $this->paginateLocalObservations();
    }

    public function search(): void
    {
        $this->applySearchFilters();
        $this->resetPage();
    }

    public function sync(): void
    {
        if ($this->cannotStartSync('observation')) {
            return;
        }

        if ($this->shouldResumeSync('observation') && $this->handleResumeLogic('observation')) {
            return;
        }

        try {
            $response = EHealth::observation()->getBySearchParams(
                $this->uuid,
                $this->hasPatientAccess ? [] : ['managing_organization_id' => legalEntity()->uuid],
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing observation');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::observation()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing observation');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages('observation');
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_OBSERVATION);
            Session::flash('success', __('observations.messages.synced_successfully'));
        }

        $this->loadFilterOptions();

        $this->isEHealthSearch = false;
        $this->resetPage();
    }

    /**
     * Open the page of an observation found through the eHealth search, storing it first when it is not in the database yet.
     *
     * @param  string  $observationId
     * @return void
     */
    public function view(string $observationId): void
    {
        // The records of the persons merged into the patient count too, so a stored one is not pulled in again under this patient
        $observation = Observation::readableFor($this->patient(), true, Auth::user())->whereUuid($observationId)->first()
            ?? $this->storeSearchedObservation($observationId);

        if ($observation === null) {
            return;
        }

        if (Auth::user()->cannot('view', [$observation, $this->patient()])) {
            Session::flash('error', __('observations.policy.view'));

            return;
        }

        if ($this->prepersonId !== null) {
            $this->redirectRoute(
                'prepersons.observations.view',
                [legalEntity(), 'preperson' => $this->prepersonId, 'observation' => $observation->id],
                navigate: true,
            );

            return;
        }

        $this->redirectRoute(
            'persons.observations.view',
            [legalEntity(), 'person' => $this->personId, 'observation' => $observation->id],
            navigate: true,
        );
    }

    public function resetFilters(): void
    {
        $this->reset([
            'filterCodeSystem',
            'filterCode',
            'filterEncounterId',
            'filterDiagnosticReportId',
            'filterEpisodeId',
            'filterIssuedFrom',
            'filterIssuedTo',
            'filterDeviceId',
            'filterSpecimenId',
            'isEHealthSearch',
            'appliedFilters',
        ]);

        $this->resetValidation();
        $this->resetPage();
    }

    protected function loadFilterOptions(): void
    {
        $this->episodes = Episode::readableFor($this->patient(), $this->hasPatientAccess)
            ->recentlyUpdatedFirst()
            ->get()
            ->toArray();
        $this->encounters = Repository::encounter()->getByPersonId($this->patient(), $this->hasPatientAccess);

        $reports = DiagnosticReport::readableFor($this->patient(), $this->hasPatientAccess)
            ->final()
            ->with(['effectivePeriod', 'code.type.coding'])
            ->recentlyUpdatedFirst()
            ->get();

        // Load the services dictionary only if some report misses a name.
        $serviceNames = $reports->contains(static fn(DiagnosticReport $report): bool => !$report->code->displayValue)
            ? dictionary()->services()->flattened()->pluck('name', 'id')
            : collect();

        // Name from the record or from the dictionary.
        $this->diagnosticReports = $reports
            ->map(static fn(DiagnosticReport $report): array => [
                'uuid' => $report->uuid,
                'displayValue' => $report->code->displayValue ?? $serviceNames->get($report->code->value),
            ])
            ->toArray();

        $this->devices = Device::forPatient($this->patient())
            ->with('names')
            ->recentlyUpdatedFirst()
            ->get(['id', 'uuid'])
            ->map(static fn(Device $device): array => [
                'uuid' => $device->uuid,
                'name' => $device->names->first()?->value ?? $device->uuid,
            ])
            ->toArray();

        $this->specimens = Specimen::forPatient($this->patient())
            ->notDraft()
            ->notInDraftEncounter($this->patient())
            ->with('type.coding')
            ->get(['uuid', 'type_id', 'accession_identifier'])
            ->map(fn(Specimen $specimen): array => [
                'uuid' => $specimen->uuid,
                'name' => collect([
                    $this->dictionaries['specimen_types'][$specimen->type->coding->first()?->code] ?? null,
                    $specimen->accessionIdentifier,
                ])
                    ->filter()
                    ->implode(' | '),
            ])
            ->toArray();
    }

    /**
     * Store an observation found through the eHealth search, so that it has a page to open. It is kept only when the
     * user may read it, so a record the access rules hide is not left behind in the database.
     *
     * @param  string  $observationId
     * @return Observation|null
     */
    protected function storeSearchedObservation(string $observationId): ?Observation
    {
        try {
            $response = EHealth::observation()->getById($this->uuid, $observationId);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while loading the observation');

            return null;
        }

        try {
            return DB::transaction(function () use ($response, $observationId): Observation {
                Repository::observation()->sync($this->patient(), [$response->validate()]);

                $observation = Observation::forPatient($this->patient())->whereUuid($observationId)->firstOrFail();

                if (Auth::user()->cannot('view', [$observation, $this->patient()])) {
                    throw new AuthorizationException();
                }

                return $observation;
            });
        } catch (AuthorizationException) {
            Session::flash('error', __('observations.policy.view'));

            return null;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while storing the observation');

            return null;
        }
    }

    /**
     * Paginate locally stored (synced) observations straight from the database.
     *
     * @return LengthAwarePaginator
     */
    protected function paginateLocalObservations(): LengthAwarePaginator
    {
        $paginator = Observation::readableFor($this->patient(), $this->hasPatientAccess, Auth::user())
            ->notInDraftEncounter($this->patient())
            ->notInDraftDiagnosticReport($this->patient())
            ->withAllRelations()
            ->recentlyUpdatedFirst()
            ->paginate(config('pagination.per_page'));

        // The id is hidden on the model but the list links to the observation page by it
        $paginator->setCollection(
            collect(Arr::toCamelCase($paginator->getCollection()->makeVisible('id')->toArray())),
        );

        return $paginator;
    }

    /**
     * Fetch a single page of observations from the eHealth API for the active search filters.
     *
     * @return LengthAwarePaginator
     */
    protected function searchObservationsFromEHealth(): LengthAwarePaginator
    {
        $perPage = config('pagination.per_page');
        $page = $this->getPage();

        $params = array_filter([
            ...$this->appliedFilters,
            'managing_organization_id' => $this->hasPatientAccess ? null : legalEntity()->uuid,
            'page' => $this->getPage(),
            'page_size' => config('pagination.per_page'),
        ]);

        try {
            $response = EHealth::observation()->getBySearchParams($this->uuid, $params);
            $observations = Arr::toCamelCase($this->formatDatesForDisplay($response->validate()));
            $total = $response->getPaging()['total_entries'];
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while loading observations');
            $observations = [];
            $total = 0;
        }

        return new LengthAwarePaginator(collect($observations), $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
    }

    public function displayObservationValue(array $observation): string
    {
        $directValue = $this->resolveObservationValue($observation);

        if (filled($directValue)) {
            return $directValue;
        }

        $componentValues = collect(data_get($observation, 'components', []))
            ->map(function (array $component): ?string {
                $value = $this->resolveObservationValue($component);

                if ($value === null) {
                    return null;
                }

                $code = $this->displayCodeableConcept(data_get($component, 'code'));

                return $code ? $code . ': ' . $value : $value;
            })
            ->filter()
            ->values()
            ->toArray();

        return $componentValues ? implode('; ', $componentValues) : '-';
    }

    private function resolveObservationValue(array $item): ?string
    {
        $quantity = data_get($item, 'valueQuantity') ?? data_get($item, 'value.valueQuantity');

        if (is_array($quantity)) {
            return collect([
                data_get($quantity, 'value'),
                data_get($quantity, 'unit') ?: data_get($quantity, 'code'),
            ])->filter(static fn($value) => $value !== null && $value !== '')->implode(' ') ?: null;
        }

        $codeableConcept = data_get($item, 'valueCodeableConcept') ?? data_get($item, 'value.valueCodeableConcept');

        if (is_array($codeableConcept)) {
            return $this->displayCodeableConcept($codeableConcept);
        }

        foreach (['valueString', 'value.valueString'] as $path) {
            $value = data_get($item, $path);

            if ($value !== null && $value !== '') {
                return (string) $value;
            }
        }

        $missing = '__missing_observation_value__';
        foreach (['valueBoolean', 'value.valueBoolean'] as $path) {
            $value = data_get($item, $path, $missing);

            if ($value !== $missing && $value !== null && $value !== '') {
                return (bool) $value ? 'Так' : 'Ні';
            }
        }

        foreach (['valueDateTime', 'value.valueDateTime', 'valueTime', 'value.valueTime'] as $path) {
            $value = data_get($item, $path);

            if ($value !== null && $value !== '') {
                return $this->formatObservationValueDate((string) $value);
            }
        }

        return null;
    }

    private function displayCodeableConcept(?array $codeableConcept): ?string
    {
        if (!$codeableConcept) {
            return null;
        }

        $code = data_get($codeableConcept, 'coding.0.code');
        $system = data_get($codeableConcept, 'coding.0.system');

        if (!$code) {
            return data_get($codeableConcept, 'text');
        }

        return data_get(
            $this->dictionaries,
            $system . '.' . $code,
            data_get($codeableConcept, 'text', $code),
        );
    }

    private function formatObservationValueDate(string $value): string
    {
        try {
            if (preg_match('/^\d{2}:\d{2}/', $value)) {
                return substr($value, 0, 5);
            }

            return CarbonImmutable::parse($value)->format(str_contains($value, ':') ? 'd.m.Y H:i' : 'd.m.Y');
        } catch (Throwable) {
            return $value;
        }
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
            'code' => $this->filterCode ?: null,
            'encounter_id' => $this->filterEncounterId ?: null,
            'diagnostic_report_id' => $this->filterDiagnosticReportId ?: null,
            'episode_id' => $this->filterEpisodeId ?: null,
            'issued_from' => $this->filterIssuedFrom ?: null,
            'issued_to' => $this->filterIssuedTo ?: null,
            'device_id' => $this->filterDeviceId ?: null,
            'specimen_id' => $this->filterSpecimenId ?: null,
        ]);

        $this->isEHealthSearch = true;
    }

    protected function filterValidationRules(): array
    {
        return [
            'filterCode' => [
                'nullable',
                'string',
                new InDictionary(
                    ['eHealth/LOINC/observation_codes', 'eHealth/custom/observation_codes', 'eHealth/ICF/classifiers'],
                ),
            ],
            'filterEncounterId' => ['nullable', 'uuid'],
            'filterDiagnosticReportId' => ['nullable', 'uuid'],
            'filterEpisodeId' => ['nullable', 'uuid'],
            'filterIssuedFrom' => ['nullable', 'date_format:' . config('app.date_format')],
            'filterIssuedTo' => ['nullable', 'date_format:' . config('app.date_format')],
            'filterDeviceId' => ['nullable', 'uuid'],
            'filterSpecimenId' => ['nullable', 'uuid'],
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
            'filterCode' => __('observations.code'),
            'filterEncounterId' => __('encounters.label'),
            'filterDiagnosticReportId' => __('diagnostic-reports.label'),
            'filterEpisodeId' => __('episodes.plural'),
            'filterDeviceId' => __('devices.plural'),
            'filterSpecimenId' => __('observations.specimen'),
            'filterIssuedFrom' => __('forms.filter_date_range'),
            'filterIssuedTo' => __('forms.filter_date_range'),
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
        return view('livewire.observation.observations');
    }
}
