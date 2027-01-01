<?php

declare(strict_types=1);

namespace App\Livewire\DiagnosticReport;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Enums\JobStatus;
use App\Enums\Person\DiagnosticReportStatus;
use App\Enums\Person\ObservationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Jobs\DiagnosticReportSync;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\DiagnosticReport\Forms\DiagnosticReportCancellationForm as Form;
use App\Livewire\Person\Records\BasePatientComponent;
use App\Models\Declaration;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Repositories\MedicalEvents\Repository;
use App\Services\MedicalEvents\Fhir;
use App\Services\MedicalEvents\FhirResource;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\HandlesSyncBatch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Throwable;

class DiagnosticReportIndex extends BasePatientComponent
{
    use BatchLegalEntityQueries;
    use HandlesSyncBatch;
    use WithFileUploads;
    use WithPagination;

    public Form $form;

    public bool $showCancellationModal = false;

    public bool $showSignatureModal = false;

    public ?int $cancellingDiagnosticReportId = null;

    public array $services = [];

    public array $encounters = [];

    public array $episodes = [];

    public array $basedOnRequests = [];

    public array $specimens = [];

    public array $managingOrganizations = [];

    #[Url(as: 'category', except: '')]
    public string $filterCategory = '';

    #[Url(as: 'code', except: '')]
    public string $filterCode = '';

    #[Url(as: 'encounter', except: '')]
    public string $filterEncounterId = '';

    #[Url(as: 'context_episode', except: '')]
    public string $filterContextEpisodeId = '';

    #[Url(as: 'origin_episode', except: '')]
    public string $filterOriginEpisodeId = '';

    #[Url(as: 'based_on', except: '')]
    public string $filterBasedOn = '';

    #[Url(as: 'specimen', except: '')]
    public string $filterSpecimenId = '';

    #[Url(as: 'managing_organization', except: '')]
    public string $filterManagingOrganizationId = '';

    #[Url(as: 'issued_from', except: '')]
    public string $filterIssuedFrom = '';

    #[Url(as: 'issued_to', except: '')]
    public string $filterIssuedTo = '';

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
        'eHealth/diagnostic_report_categories',
        'eHealth/cancellation_reasons',
    ];

    protected function getSyncStatus(string $entityType): ?string
    {
        return $this->syncStatus ?: null;
    }

    protected function getBatchName(string $entityType): string
    {
        return DiagnosticReportSync::BATCH_NAME;
    }

    protected function getJobClass(string $entityType): string
    {
        return DiagnosticReportSync::class;
    }

    protected function getEntityConstant(string $entityType): string
    {
        return LegalEntity::ENTITY_DIAGNOSTIC_REPORT;
    }

    protected function onSyncStatusChanged(string $entityType, JobStatus $status): void
    {
        $this->syncStatus = $status->value;
    }

    protected function initializeComponent(): void
    {
        $this->getDictionary();

        $this->syncStatus = legalEntity()->getEntityStatus(LegalEntity::ENTITY_DIAGNOSTIC_REPORT) ?? '';

        $this->loadFilterOptions();

        if ($this->isEHealthSearch) {
            $this->isEHealthSearch = false;
            $this->applySearchFilters();
        }
    }

    /**
     * Narrow the service list down to the picked category and drop the service that no longer belongs to it.
     *
     * @return void
     */
    public function updatedFilterCategory(): void
    {
        $this->filterCode = '';

        $this->loadServices();
    }

    /**
     * Whether the user has an active declaration or approval on the patient, which opens the diagnostic reports of
     * every legal entity.
     *
     * @return bool
     */
    #[Computed]
    public function hasPatientAccess(): bool
    {
        return Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists()
            || Approval::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists();
    }

    /**
     * Diagnostic reports for the current page, either from the eHealth search or from the local database.
     *
     * @return LengthAwarePaginator
     */
    #[Computed]
    public function paginatedDiagnosticReports(): LengthAwarePaginator
    {
        return $this->isEHealthSearch
            ? $this->searchDiagnosticReportsFromEHealth()
            : $this->paginateLocalDiagnosticReports();
    }

    public function search(): void
    {
        $this->applySearchFilters();
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset([
            'filterCategory',
            'filterCode',
            'filterEncounterId',
            'filterContextEpisodeId',
            'filterOriginEpisodeId',
            'filterIssuedFrom',
            'filterIssuedTo',
            'filterBasedOn',
            'filterSpecimenId',
            'filterManagingOrganizationId',
            'isEHealthSearch',
            'appliedFilters',
        ]);

        $this->resetValidation();
        $this->loadServices();

        $this->resetPage();
    }

    public function sync(): void
    {
        if ($this->cannotStartSync('diagnostic_report')) {
            return;
        }

        if ($this->shouldResumeSync('diagnostic_report') && $this->handleResumeLogic('diagnostic_report')) {
            return;
        }

        try {
            $response = EHealth::diagnosticReport()->getBySearchParams(
                $this->uuid,
                $this->hasPatientAccess ? [] : ['managing_organization_id' => legalEntity()->uuid],
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing diagnostic report');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::diagnosticReport()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing diagnostic report');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages('diagnostic_report');
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_DIAGNOSTIC_REPORT);
            Session::flash('success', __('diagnostic-reports.messages.synced_successfully'));
        }

        $this->loadFilterOptions();

        $this->isEHealthSearch = false;
        $this->resetPage();
    }

    public function openDiagnosticReportView(string $diagnosticReportUuid): void
    {
        $diagnosticReport = $this->findDiagnosticReportForAction($diagnosticReportUuid);

        if (!$diagnosticReport) {
            return;
        }

        if ($this->prepersonId !== null) {
            $this->redirectRoute(
                'prepersons.diagnostic-report.view',
                [
                    legalEntity(),
                    'preperson' => $this->prepersonId,
                    'diagnosticReport' => $diagnosticReport->id,
                ],
                navigate: true,
            );

            return;
        }

        $this->redirectRoute(
            'diagnostic-report.view',
            [
                legalEntity(),
                'person' => $this->personId,
                'diagnosticReport' => $diagnosticReport->id,
            ],
            navigate: true,
        );
    }

    public function openDiagnosticReportCancellation(string $diagnosticReportUuid): void
    {
        $diagnosticReport = $this->findDiagnosticReportForAction($diagnosticReportUuid);

        if (!$diagnosticReport) {
            return;
        }

        if ($message = $this->getCancellationForbiddenMessage($diagnosticReport)) {
            Session::flash('error', $message);

            return;
        }

        $this->resetCancellationState();

        $this->cancellingDiagnosticReportId = $diagnosticReport->id;
        $this->showCancellationModal = true;
    }

    public function closeDiagnosticReportCancellationModal(): void
    {
        $this->resetCancellationState();
    }

    public function proceedToSignature(): void
    {
        if ($this->cancellingDiagnosticReportId === null) {
            Session::flash('error', __('diagnostic-reports.messages.not_found'));

            return;
        }

        $diagnosticReport = Repository::diagnosticReport()->findById($this->cancellingDiagnosticReportId);

        if ($message = $this->getCancellationForbiddenMessage($diagnosticReport)) {
            $this->resetCancellationState();
            Session::flash('error', $message);

            return;
        }

        try {
            $this->form->validate($this->form->cancellationRules());
        } catch (ValidationException $exception) {
            $this->showCancellationModal = true;
            $this->showSignatureModal = false;

            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $this->showCancellationModal = false;
        $this->showSignatureModal = true;
    }

    /**
     * Sign the report package, send it to eHealth as entered in error and follow the job it is processed with.
     * The report stays final until the job is processed, so a rejected cancellation leaves it as it was.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     */
    public function cancelSelectedDiagnosticReport(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        if ($this->cancellingDiagnosticReportId === null) {
            Session::flash('error', __('diagnostic-reports.messages.not_found'));

            return;
        }

        try {
            $validated = $this->form->validate([
                ...$this->form->cancellationRules(),
                ...$this->form->signingRules(),
            ]);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $diagnosticReport = Repository::diagnosticReport()->findById($this->cancellingDiagnosticReportId);

        if ($message = $this->getCancellationForbiddenMessage($diagnosticReport)) {
            $this->showSignatureModal = false;
            Session::flash('error', $message);

            return;
        }

        try {
            $signedPayload = $this->buildCancellationPackage(
                $diagnosticReport,
                $validated['cancellationReason'],
                $validated['explanatoryLetter'],
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle(
                'Error while building diagnostic report cancellation package',
                __('diagnostic-reports.messages.cancel_package_prepare_error'),
            );

            return;
        }

        try {
            $signedContent = signatureService()->signData(
                $signedPayload,
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException $exception) {
            // Signing fields are kept, so after a failed signature the KNEDP and key do not have to be chosen again
            $exception->handle('Error while signing diagnostic report cancellation package');

            return;
        }

        $cancellationReason = FhirResource::make()
            ->coding('eHealth/cancellation_reasons', $validated['cancellationReason'])
            ->toCodeableConcept(
                data_get($this->dictionaries, 'eHealth/cancellation_reasons.' . $validated['cancellationReason'], ''),
            );

        try {
            // Stored with everything the report gets once the job is processed, since the form is gone by then
            $submission = RemoteEHealthLinksProcessing::startSubmission($diagnosticReport, [
                'cancellation' => [
                    'reason' => $cancellationReason,
                    'explanatoryLetter' => $validated['explanatoryLetter'],
                ],
            ]);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while starting diagnostic report cancellation');

            return;
        }

        try {
            $response = EHealth::diagnosticReport()->cancel($this->uuid, [
                'signed_data' => $signedContent,
                'signed_data_encoding' => 'base64',
            ]);
        } catch (EHealthException|EHealthConnectionException $exception) {
            if ($exception->isOutcomeUnknown()) {
                // The request may have been accepted, so the report stays locked until a sync shows the result
                $exception->handle('Error while sending diagnostic report cancellation package', __('diagnostic-reports.messages.cancel_unconfirmed'));
                $this->resetCancellationState();

                return;
            }

            $exception->handle('Error while sending diagnostic report cancellation package');
            $submission->markAsFailed();

            return;
        }

        // The request is received already, so the report stays locked against another cancellation until its result is known
        try {
            RemoteEHealthLinksProcessing::track($submission, $response->validate());

            Session::flash('success', __('diagnostic-reports.messages.cancel_request_sent'));
        } catch (Throwable $exception) {
            Log::channel('e_health_errors')->error('Diagnostic report cancellation is not tracked', [
                'diagnosticReportId' => $diagnosticReport->id,
                'statusCode' => $response->getStatusCode(),
                'exception' => $exception->getMessage(),
            ]);
            Session::flash('warning', __('diagnostic-reports.messages.cancel_unconfirmed'));
        }

        $this->resetCancellationState();
    }

    private function findDiagnosticReportForAction(string $diagnosticReportUuid): ?DiagnosticReport
    {
        if (blank($diagnosticReportUuid)) {
            Session::flash('error', __('diagnostic-reports.messages.not_found'));

            return null;
        }

        try {
            return Repository::diagnosticReport()->findByUuid($diagnosticReportUuid);
        } catch (ModelNotFoundException) {
            Session::flash('error', __('diagnostic-reports.messages.not_found_in_db'));

            return null;
        }
    }

    private function getCancellationForbiddenMessage(DiagnosticReport $diagnosticReport): ?string
    {
        if ($diagnosticReport->status === DiagnosticReportStatus::ENTERED_IN_ERROR) {
            return __('diagnostic-reports.messages.already_entered_in_error');
        }

        if ($diagnosticReport->status !== DiagnosticReportStatus::FINAL) {
            return __('diagnostic-reports.messages.only_final_can_be_cancelled');
        }

        if ($diagnosticReport->encounter_id !== null) {
            return __('diagnostic-reports.messages.with_encounter_cannot_be_cancelled');
        }

        if (Auth::user()->cannot('cancel', $diagnosticReport)) {
            $currentEmployeeUuid = Auth::user()->getDiagnosticReportWriterEmployee()?->uuid;

            return $currentEmployeeUuid !== null && $diagnosticReport->recordedBy?->value === $currentEmployeeUuid
                ? __('diagnostic-reports.policy.cancel')
                : __('diagnostic-reports.messages.created_by_another_employee_cannot_be_cancelled');
        }

        if (Repository::diagnosticReport()->hasPendingCancellation($diagnosticReport)) {
            return __('diagnostic-reports.messages.cancel_pending');
        }

        $minIssuedDate = CarbonImmutable::today()->subDays(config('ehealth.diagnostic_report.max_days_passed'));

        // Reports of a patient who has died can be cancelled only for a limited time
        if ($this->patient()->deathDate !== null && CarbonImmutable::parse($diagnosticReport->issued)->isBefore($minIssuedDate)) {
            return __('medical-events.api_errors.diagnostic_report_cancel_period_expired');
        }

        return null;
    }

    private function buildCancellationPackage(
        DiagnosticReport $diagnosticReport,
        string $cancellationReason,
        string $explanatoryLetter,
    ): array {
        $reportRaw = EHealth::diagnosticReport()
            ->getById($this->uuid, $diagnosticReport->uuid)
            ->getData();

        try {
            $observationsRaw = $this->loadObservationRawData($diagnosticReport->uuid, onlyActive: true);
        } catch (EHealthException|EHealthConnectionException $exception) {
            report($exception);

            $observationsRaw = collect(Repository::observation()->getByDiagnosticReportId($diagnosticReport->id))
                ->filter(static fn(array $observation): bool => data_get($observation, 'status') !== ObservationStatus::ENTERED_IN_ERROR->value)
                ->values()
                ->toArray();
        }

        return Fhir::diagnosticReport()->toCancellationPackage(
            $reportRaw,
            $observationsRaw,
            $cancellationReason,
            $explanatoryLetter,
            data_get($this->dictionaries, 'eHealth/cancellation_reasons.' . $cancellationReason),
        );
    }

    private function loadObservationRawData(string $diagnosticReportUuid, bool $onlyActive = false): array
    {
        $page = 1;
        $observations = [];

        do {
            $response = EHealth::observation()->getBySearchParams($this->uuid, [
                'diagnostic_report_id' => $diagnosticReportUuid,
                'page' => $page,
            ]);

            $pageData = collect($response->getData());

            if ($onlyActive) {
                $pageData = $pageData->filter(
                    static fn(array $observation): bool => data_get($observation, 'status') !== ObservationStatus::ENTERED_IN_ERROR->value,
                );
            }

            $observations = [
                ...$observations,
                ...$pageData->values()->toArray(),
            ];

            $page++;
        } while ($response->isNotLast());

        return $observations;
    }

    private function resetCancellationState(): void
    {
        $this->showCancellationModal = false;
        $this->showSignatureModal = false;
        $this->cancellingDiagnosticReportId = null;
        $this->form->resetCancellationFields();

        if (isset($this->form->knedp)) {
            $this->form->knedp = '';
        }

        $this->resetErrorBag();
        $this->resetValidation();
    }

    /**
     * Paginate locally stored (synced) diagnostic reports straight from the database.
     *
     * @return LengthAwarePaginator
     */
    protected function paginateLocalDiagnosticReports(): LengthAwarePaginator
    {
        $paginator = DiagnosticReport::readableFor($this->patient(), $this->hasPatientAccess)
            ->notInDraftEncounter($this->patient())
            ->withAllRelations()
            // The list refreshes once the submission a report is waiting for is processed
            ->withMax([
                'ehealthLinks as pending_submission_id' => static fn(Builder $query): Builder => $query->whereStatus(JobStatus::PENDING->value),
            ], 'id')
            ->recentlyUpdatedFirst()
            ->paginate(config('pagination.per_page'));

        $paginator->setCollection(
            collect($this->formatDatesForDisplay(Arr::toCamelCase($paginator->getCollection()->toArray()))),
        );

        return $paginator;
    }

    /**
     * Fetch a single page of diagnostic reports from the eHealth API for the active search filters.
     *
     * @return LengthAwarePaginator
     */
    protected function searchDiagnosticReportsFromEHealth(): LengthAwarePaginator
    {
        $perPage = config('pagination.per_page');
        $page = $this->getPage();

        try {
            $response = EHealth::diagnosticReport()->getBySearchParams($this->uuid, $this->buildSearchParams());
            $diagnosticReports = Arr::toCamelCase($response->validate());
            $total = $response->getPaging()['total_entries'];
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while loading diagnostic reports');
            $diagnosticReports = [];
            $total = 0;
        }

        return new LengthAwarePaginator(collect($diagnosticReports), $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
    }

    /**
     * Load the dropdown options the user can filter diagnostic reports by.
     *
     * @return void
     */
    private function loadFilterOptions(): void
    {
        $this->loadServices();

        $this->episodes = Repository::episode()->getByPersonId($this->patient());

        $this->encounters = Repository::encounter()->getByPersonId($this->patient());

        $this->loadBasedOnRequestsFromDb();

        $this->managingOrganizations = LegalEntity::get()->map->only(['uuid', 'name'])->toArray();
    }

    /**
     * Build the service request options out of the referrals the stored diagnostic reports were based on.
     *
     * @return void
     */
    private function loadBasedOnRequestsFromDb(): void
    {
        $this->basedOnRequests = DiagnosticReport::forPatient($this->patient())
            ->with('basedOn')
            ->get()
            ->pluck('basedOn')
            ->filter(static fn(?Identifier $basedOn): bool => (bool) $basedOn?->value)
            ->map(static fn(Identifier $basedOn): array => [
                'uuid' => $basedOn->value,
                'name' => $basedOn->displayValue ?: $basedOn->value,
            ])
            ->unique('uuid')
            ->values()
            ->toArray();
    }

    /**
     * Build the service options for the code combobox, limited to the picked category when there is one.
     *
     * @return void
     */
    private function loadServices(): void
    {
        $this->services = collect(dictionary()->services()->flattened()->toArray())
            ->when(
                $this->filterCategory !== '',
                fn(Collection $services): Collection => $services->where('category', $this->filterCategory),
            )
            ->map(static function (array $service): ?array {
                $serviceId = data_get($service, 'id');

                if (!$serviceId) {
                    return null;
                }

                $serviceCode = data_get($service, 'code');
                $serviceName = data_get($service, 'name') ?: $serviceId;

                return [
                    'id' => $serviceId,
                    'name' => $serviceCode
                        ? $serviceCode . ' | ' . $serviceName
                        : $serviceName,
                ];
            })
            ->filter()
            ->unique('id')
            ->sortBy('name')
            ->values()
            ->toArray();
    }

    private function buildSearchParams(): array
    {
        $managingOrganizationId = $this->hasPatientAccess ? null : legalEntity()->uuid;

        return array_filter([
            ...$this->appliedFilters,
            'managing_organization_id' => $this->appliedFilters['managing_organization_id'] ?? $managingOrganizationId,
            'page' => $this->getPage(),
            'page_size' => config('pagination.per_page'),
        ], static fn(mixed $value): bool => $value !== null && $value !== '');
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
            'context_episode_id' => $this->filterContextEpisodeId ?: null,
            'origin_episode_id' => $this->filterOriginEpisodeId ?: null,
            'issued_from' => $this->filterIssuedFrom ?: null,
            'issued_to' => $this->filterIssuedTo ?: null,
            'based_on' => $this->filterBasedOn ?: null,
            'managing_organization_id' => $this->filterManagingOrganizationId ?: null,
            'specimen_id' => $this->filterSpecimenId ?: null,
        ]);

        $this->isEHealthSearch = true;
    }

    protected function filterValidationRules(): array
    {
        return [
            'filterCategory' => ['nullable', 'string', 'max:255'],
            'filterCode' => ['nullable', 'uuid'],
            'filterEncounterId' => ['nullable', 'uuid'],
            'filterContextEpisodeId' => ['nullable', 'uuid'],
            'filterOriginEpisodeId' => ['nullable', 'uuid'],
            'filterIssuedFrom' => ['nullable', 'date_format:' . config('app.date_format')],
            'filterIssuedTo' => ['nullable', 'date_format:' . config('app.date_format')],
            'filterBasedOn' => ['nullable', 'uuid'],
            'filterSpecimenId' => ['nullable', 'uuid'],
            'filterManagingOrganizationId' => ['nullable', 'uuid'],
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
            'filterCategory' => __('diagnostic-reports.category'),
            'filterCode' => __('diagnostic-reports.code'),
            'filterEncounterId' => __('diagnostic-reports.encounter_id'),
            'filterContextEpisodeId' => __('diagnostic-reports.context_episode_id'),
            'filterOriginEpisodeId' => __('diagnostic-reports.origin_episode_id'),
            'filterBasedOn' => __('diagnostic-reports.based_on'),
            'filterSpecimenId' => __('diagnostic-reports.specimen_id'),
            'filterManagingOrganizationId' => __('diagnostic-reports.managing_organization_id'),
            'filterIssuedFrom' => __('forms.filter_date_range'),
            'filterIssuedTo' => __('forms.filter_date_range'),
        ];
    }

    public function render(): View
    {
        return view('livewire.diagnostic-report.diagnostic-reports');
    }
}
