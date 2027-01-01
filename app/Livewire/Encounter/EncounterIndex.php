<?php

declare(strict_types=1);

namespace App\Livewire\Encounter;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\EncounterFullSync;
use App\Livewire\EncounterPackage\Forms\EncounterCancellationForm;
use App\Livewire\Person\Records\BasePatientComponent;
use App\Models\Declaration;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Repositories\MedicalEvents\Repository;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\HandlesEncounterCancellation;
use App\Traits\HandlesSyncBatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Throwable;

class EncounterIndex extends BasePatientComponent
{
    use BatchLegalEntityQueries;
    use HandlesEncounterCancellation;
    use HandlesSyncBatch;
    use WithFileUploads;
    use WithPagination;

    public array $episodes = [];

    public array $originEpisodes = [];

    public array $incomingReferrals = [];

    public string $syncStatus = '';

    #[Url(as: 'period_start', except: '')]
    public string $filterStartDateRange = '';

    #[Url(as: 'period_end', except: '')]
    public string $filterEndDateRange = '';

    #[Url(as: 'episode', except: '')]
    public string $filterEpisodeId = '';

    #[Url(as: 'incoming_referral', except: '')]
    public string $filterIncomingReferralId = '';

    #[Url(as: 'origin_episode', except: '')]
    public string $filterOriginEpisodeId = '';

    /**
     * Validated filters of the active eHealth search, used for every page of its results.
     *
     * @var array
     */
    #[Locked]
    public array $appliedFilters = [];

    public bool $showAdditionalParams = false;

    public EncounterCancellationForm $form;

    public array $dictionaryNames = [
        'eHealth/encounter_classes',
        'eHealth/encounter_types',
        'eHealth/cancellation_reasons',
        'SPECIALITY_TYPE',
    ];

    protected function initializeComponent(): void
    {
        $this->getDictionary();

        $this->syncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_ENCOUNTER) ?? '';

        $this->loadFilterOptions();

        if ($this->isEHealthSearch) {
            $this->isEHealthSearch = false;
            $this->applySearchFilters();
        }
    }

    /**
     * Whether the user has an active declaration or approval on the patient, which opens the encounters of every legal entity.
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
    public function paginatedEncounters(): LengthAwarePaginator
    {
        return $this->isEHealthSearch
            ? $this->searchEncountersFromEHealth()
            : $this->paginateLocalEncounters();
    }

    protected function getSyncStatus(string $entityType): ?string
    {
        return $this->syncStatus ?: null;
    }

    protected function getBatchName(string $entityType): string
    {
        return EncounterFullSync::BATCH_NAME;
    }

    protected function getJobClass(string $entityType): string
    {
        return EncounterFullSync::class;
    }

    protected function getEntityConstant(string $entityType): string
    {
        return LegalEntity::ENTITY_ENCOUNTER;
    }

    protected function onSyncStatusChanged(string $entityType, JobStatus $status): void
    {
        $this->syncStatus = $status->value;
    }

    public function sync(): void
    {
        if ($this->cannotStartSync('encounter')) {
            return;
        }

        if ($this->shouldResumeSync('encounter') && $this->handleResumeLogic('encounter')) {
            return;
        }

        try {
            $response = EHealth::encounter()->getBySearchParams(
                $this->uuid,
                $this->hasPatientAccess ? [] : ['managing_organization_id' => legalEntity()->uuid],
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing encounters');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::encounter()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing encounters');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages('encounter');
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_ENCOUNTER);
            Session::flash('success', __('encounters.messages.synced_successfully'));
        }

        $this->loadFilterOptions();

        $this->isEHealthSearch = false;
        $this->resetPage();
    }

    public function search(): void
    {
        $this->applySearchFilters();
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset([
            'filterStartDateRange',
            'filterEndDateRange',
            'filterEpisodeId',
            'filterIncomingReferralId',
            'filterOriginEpisodeId',
            'isEHealthSearch',
            'appliedFilters',
        ]);
        $this->resetValidation();
        $this->resetPage();
    }

    /**
     * Delete the draft encounter package of the patient together with its records.
     *
     * @param  string  $uuid  UUID of the encounter
     * @return void
     */
    public function deleteDraft(string $uuid): void
    {
        $encounter = Encounter::forPatient($this->patient())->whereUuid($uuid)->firstOrFail();

        if (Auth::user()->cannot('delete', $encounter)) {
            Session::flash('error', __('encounters.policy.delete'));

            return;
        }

        try {
            Repository::encounter()->deleteDraft($encounter);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to delete encounter draft');

            return;
        }

        Session::flash('success', __('encounters.messages.draft_deleted'));

        $this->loadFilterOptions();
    }

    /**
     * Validate the search filters and keep them for every page of the eHealth search.
     *
     * @return void
     */
    protected function applySearchFilters(): void
    {
        $this->validate($this->filterValidationRules());

        // The pickers keep both bounds in one field, the API takes them as separate params
        $periodStart = array_map('trim', explode('—', $this->filterStartDateRange));
        $periodEnd = array_map('trim', explode('—', $this->filterEndDateRange));

        $this->appliedFilters = array_filter([
            'episode_id' => $this->filterEpisodeId ?: null,
            'incoming_referral_id' => $this->filterIncomingReferralId ?: null,
            'origin_episode_id' => $this->filterOriginEpisodeId ?: null,
            'period_start_from' => convertToYmd($periodStart[0] ?? ''),
            'period_start_to' => convertToYmd($periodStart[1] ?? ''),
            'period_end_from' => convertToYmd($periodEnd[0] ?? ''),
            'period_end_to' => convertToYmd($periodEnd[1] ?? ''),
        ]);

        $this->isEHealthSearch = true;
    }

    /**
     * Validation rules for the encounter search filters.
     *
     * @return array
     */
    protected function filterValidationRules(): array
    {
        return [
            'filterStartDateRange' => [
                'nullable',
                'string',
                'regex:/^(0[1-9]|[12]\d|3[01])\.(0[1-9]|1[0-2])\.\d{4}( — (0[1-9]|[12]\d|3[01])\.(0[1-9]|1[0-2])\.\d{4})?$/u',
            ],
            'filterEndDateRange' => [
                'nullable',
                'string',
                'regex:/^(0[1-9]|[12]\d|3[01])\.(0[1-9]|1[0-2])\.\d{4}( — (0[1-9]|[12]\d|3[01])\.(0[1-9]|1[0-2])\.\d{4})?$/u',
            ],
            'filterEpisodeId' => ['nullable', 'uuid'],
            'filterIncomingReferralId' => ['nullable', 'uuid'],
            'filterOriginEpisodeId' => ['nullable', 'uuid'],
        ];
    }

    /**
     * Redefine filter names for error messages.
     *
     * @return array
     */
    public function validationAttributes(): array
    {
        return [
            'filterStartDateRange' => __('forms.filter_period_start_range'),
            'filterEndDateRange' => __('forms.filter_period_end_range'),
            'filterEpisodeId' => __('episodes.label'),
            'filterIncomingReferralId' => __('encounters.incoming_referral'),
            'filterOriginEpisodeId' => __('encounters.origin_episode'),
        ];
    }

    /**
     * Load the episode and referral options used to populate the search filters.
     *
     * @return void
     */
    protected function loadFilterOptions(): void
    {
        $this->episodes = Episode::readableFor($this->patient(), $this->hasPatientAccess)
            ->recentlyUpdatedFirst()
            ->get()
            ->toArray();

        $encounters = Encounter::readableFor($this->patient(), $this->hasPatientAccess)
            ->with(['incomingReferral.type.coding', 'originEpisode.type.coding'])
            ->get();

        // Name from the record, with the value as a fallback.
        $this->incomingReferrals = $encounters->pluck('incomingReferral')
            ->filter()
            ->map(static fn(Identifier $referral): array => [
                'uuid' => $referral->value,
                'displayValue' => $referral->displayValue ?? $referral->value,
            ])
            ->unique('uuid')
            ->values()
            ->toArray();

        // Name from the record, with the value as a fallback.
        $this->originEpisodes = $encounters->pluck('originEpisode')
            ->filter()
            ->map(static fn(Identifier $episode): array => [
                'uuid' => $episode->value,
                'displayValue' => $episode->displayValue ?? $episode->value,
            ])
            ->unique('uuid')
            ->values()
            ->toArray();
    }

    /**
     * Paginate locally stored (synced) encounters straight from the database.
     *
     * @return LengthAwarePaginator
     */
    protected function paginateLocalEncounters(): LengthAwarePaginator
    {
        $paginator = Encounter::readableFor($this->patient(), $this->hasPatientAccess)
            ->withRelationships()
            // The list refreshes once the submission an encounter is waiting for is processed
            ->withMax([
                'ehealthLinks as pending_submission_id' => static fn(Builder $query): Builder => $query->whereStatus(JobStatus::PENDING->value),
            ], 'id')
            ->recentlyUpdatedFirst()
            ->paginate(config('pagination.per_page'));

        $paginator->setCollection(
            $this->hydrateEncounterReferralLabels(
                $paginator->getCollection()->map(function (Encounter $encounter) {
                    $data = Arr::toCamelCase($encounter->toArray());
                    $data['id'] = $encounter->id;
                    $data['canDelete'] = Auth::user()->can('delete', $encounter);

                    return $data;
                }),
            ),
        );

        return $paginator;
    }

    /**
     * Fetch a single page of encounters from the eHealth API for the active search filters.
     *
     * @return LengthAwarePaginator
     */
    protected function searchEncountersFromEHealth(): LengthAwarePaginator
    {
        $perPage = config('pagination.per_page');
        $page = $this->getPage();

        $params = array_filter([
            'managing_organization_id' => $this->hasPatientAccess ? null : legalEntity()->uuid,
            ...$this->appliedFilters,
            'page' => $page,
            'page_size' => $perPage,
        ]);

        try {
            $response = EHealth::encounter()->getBySearchParams($this->uuid, $params);
            $encounters = Arr::toCamelCase($this->formatDatesForDisplay($response->validate()));
            $total = $response->getPaging()['total_entries'];
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while searching encounters');
            $encounters = [];
            $total = 0;
        }

        return new LengthAwarePaginator(
            $this->hydrateEncounterReferralLabels(collect($encounters)),
            $total,
            $perPage,
            $page,
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
            ],
        );
    }

    /**
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $encounters
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    protected function hydrateEncounterReferralLabels(\Illuminate\Support\Collection $encounters): \Illuminate\Support\Collection
    {
        $repository = Repository::serviceRequest();
        $requestNumbers = $repository->requestNumbersForEncounters($encounters->all());

        return $encounters->map(static function (array $encounter) use ($repository, $requestNumbers): array {
            $encounter['referralDisplay'] = $repository->encounterReferralLabel($encounter, $requestNumbers);

            return $encounter;
        });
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
        return view('livewire.encounter.encounters');
    }
}
