<?php

declare(strict_types=1);

namespace App\Livewire\Person\Records;

use App\Classes\eHealth\EHealth;
use App\Enums\Episode\Status as EpisodeStatus;
use App\Enums\JobStatus;
use App\Enums\Person\DiagnosticReportStatus;
use App\Enums\Person\EncounterStatus;
use App\Enums\Person\ProcedureStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Jobs\ClinicalImpressionSync;
use App\Jobs\ConditionSync;
use App\Jobs\DeviceSync;
use App\Jobs\DiagnosticReportSync;
use App\Jobs\EncounterShortSync;
use App\Jobs\EpisodeSync;
use App\Jobs\ImmunizationSync;
use App\Jobs\ObservationSync;
use App\Livewire\Person\Traits\InteractsWithMergedPersons;
use App\Models\Declaration;
use App\Models\Icd10;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\ClinicalImpression;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\Device;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Immunization;
use App\Models\MedicalEvents\Sql\Observation;
use App\Models\MedicalEvents\Sql\PersonCurrentDiagnosis;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Repositories\MedicalEvents\Repository;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\HandlesSyncBatch;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Throwable;

class PatientSummary extends BasePatientComponent
{
    use BatchLegalEntityQueries;
    use HandlesSyncBatch;
    use InteractsWithMergedPersons;

    public const string ENTITY_TYPE_EPISODE = 'episode';
    public const string ENTITY_TYPE_ENCOUNTER = 'encounter';
    public const string ENTITY_TYPE_CLINICAL_IMPRESSION = 'clinical_impression';
    public const string ENTITY_TYPE_IMMUNIZATION = 'immunization';
    public const string ENTITY_TYPE_OBSERVATION = 'observation';
    public const string ENTITY_TYPE_CONDITION = 'condition';
    public const string ENTITY_TYPE_DIAGNOSTIC_REPORT = 'diagnostic_report';
    public const string ENTITY_TYPE_DEVICE = 'device';

    public const int SUMMARY_PAGE_SIZE = 5;

    private const array SYNC_SECTIONS = [
        self::ENTITY_TYPE_EPISODE => 'episodes',
        self::ENTITY_TYPE_ENCOUNTER => 'encounters',
        self::ENTITY_TYPE_CLINICAL_IMPRESSION => 'clinicalImpressions',
        self::ENTITY_TYPE_IMMUNIZATION => 'immunizations',
        self::ENTITY_TYPE_OBSERVATION => 'observations',
        self::ENTITY_TYPE_CONDITION => 'conditions',
        self::ENTITY_TYPE_DIAGNOSTIC_REPORT => 'diagnosticReports',
        self::ENTITY_TYPE_DEVICE => 'devices',
    ];

    public array $summaryLimits = [
        'episodes' => self::SUMMARY_PAGE_SIZE,
        'encounters' => self::SUMMARY_PAGE_SIZE,
        'clinicalImpressions' => self::SUMMARY_PAGE_SIZE,
        'immunizations' => self::SUMMARY_PAGE_SIZE,
        'observations' => self::SUMMARY_PAGE_SIZE,
        'diagnoses' => self::SUMMARY_PAGE_SIZE,
        'conditions' => self::SUMMARY_PAGE_SIZE,
        'diagnosticReports' => self::SUMMARY_PAGE_SIZE,
        'procedures' => self::SUMMARY_PAGE_SIZE,
        'devices' => self::SUMMARY_PAGE_SIZE,
    ];

    public array $hasMore = [
        'episodes' => false,
        'encounters' => false,
        'clinicalImpressions' => false,
        'immunizations' => false,
        'observations' => false,
        'diagnoses' => false,
        'conditions' => false,
        'diagnosticReports' => false,
        'procedures' => false,
        'devices' => false,
    ];

    public array $episodes = [];

    public array $encounters = [];

    public array $clinicalImpressions = [];

    public array $immunizations = [];

    public array $observations = [];

    public array $diagnoses = [];

    public array $conditions = [];

    public array $diagnosticReports = [];

    public array $procedures = [];

    public array $devices = [];

    #[Locked]
    public array $syncBatches = [];

    protected array $dictionaryNames = [
        'eHealth/encounter_classes',
        'eHealth/encounter_types',
        'SPECIALITY_TYPE',
        'eHealth/clinical_impression_patient_categories',
        'eHealth/vaccine_codes',
        'eHealth/vaccination_routes',
        'eHealth/reason_explanations',
        'eHealth/immunization_body_sites',
        'eHealth/observation_categories',
        'eHealth/ICF/observation_categories',
        'eHealth/LOINC/observation_codes',
        'eHealth/custom/observation_codes',
        'eHealth/report_origins',
        'eHealth/observation_methods',
        'eHealth/observation_interpretations',
        'eHealth/body_sites',
        'eHealth/occupation_type',
        'eHealth/ICPC2/condition_codes',
        'eHealth/diagnosis_roles',
        'eHealth/condition_severities',
        'eHealth/diagnostic_report_categories',
        'eHealth/procedure_categories',
        'eHealth/procedure_outcomes',
        'device_definition_classification_type',
        'device_properties',
        'device_status_reasons',
    ];

    protected function getSyncStatus(string $entityType): ?string
    {
        return legalEntity()->getEntityStatus($this->getEntityConstant($entityType));
    }

    /**
     * Generic method to check if any entity is currently syncing.
     *
     * @param  string  $entityConstant  The entity constant from LegalEntity class (e.g., 'episode')
     * @return bool
     */
    public function isEntitySyncing(string $entityConstant): bool
    {
        return isset($this->syncBatches[$entityConstant]);
    }

    public function loadMore(string $section): void
    {
        if (!array_key_exists($section, $this->summaryLimits)) {
            return;
        }

        $this->summaryLimits[$section] += self::SUMMARY_PAGE_SIZE;
        $this->loadSummarySection($section);
    }

    private function resetSummarySection(string $section): void
    {
        if (!array_key_exists($section, $this->summaryLimits)) {
            return;
        }

        $this->summaryLimits[$section] = self::SUMMARY_PAGE_SIZE;
    }

    private function loadSummarySection(string $section): void
    {
        match ($section) {
            'episodes' => $this->getEpisodes(),
            'encounters' => $this->getEncounters(),
            'clinicalImpressions' => $this->getClinicalImpressions(),
            'immunizations' => $this->getImmunizations(),
            'observations' => $this->getObservations(),
            'diagnoses' => $this->getDiagnoses(),
            'conditions' => $this->getConditions(),
            'diagnosticReports' => $this->getDiagnosticReports(),
            'procedures' => $this->getProcedures(),
            'devices' => $this->getDevices(),
            default => null,
        };
    }

    private function setPaginatedRecords(
        string $section,
        Builder $query,
        string $property,
        ?callable $afterLoad = null,
        array $visible = [],
    ): void {
        $limit = $this->summaryLimits[$section] ?? self::SUMMARY_PAGE_SIZE;

        $this->hasMore[$section] = (clone $query)->count() > $limit;
        $this->{$property} = $query->limit($limit)->get()->makeVisible($visible)->toArray();

        if ($afterLoad !== null) {
            $afterLoad($this->{$property});
        }
    }

    protected function initializeComponent(): void
    {
        // The summary only displays local sections, even when opened from a search URL.
        $this->isEHealthSearch = false;
        $this->getDictionary();

        $this->dictionaries['eHealth/ICF/classifiers'] = dictionary()->basics()
            ->byName('eHealth/ICF/classifiers')
            ->flattenedChildValues()
            ->toArray();

        $this->loadMergedPersons();
    }

    /**
     * Sync patient episodes from eHealth API to database.
     *
     * @return void
     */
    public function syncEpisodes(): void
    {
        if ($this->cannotStartSync(self::ENTITY_TYPE_EPISODE)) {
            return;
        }

        if ($this->shouldResumeSync(self::ENTITY_TYPE_EPISODE) && $this->handleResumeLogic(self::ENTITY_TYPE_EPISODE)) {
            return;
        }

        try {
            $response = EHealth::episode()->getShortEpisodes($this->uuid);
        } catch (EHealthConnectionException|EHealthValidationException|EHealthResponseException $exception) {
            $exception->handle('Error while synchronizing episodes');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::episode()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing episodes');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages(self::ENTITY_TYPE_EPISODE);
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_EPISODE);
            Session::flash('success', __('episodes.messages.synced_successfully'));
        }

        $this->resetSummarySection('episodes');
        $this->getEpisodes();
    }

    public function getEpisodes(): void
    {
        $this->setPaginatedRecords(
            'episodes',
            Episode::with(['period', 'managingOrganization.type.coding', 'careManager.type.coding'])
                ->readableFor(
                    $this->patient(),
                    Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists(),
                )
                ->whereNot('status', EpisodeStatus::DRAFT),
            'episodes',
            visible: ['id'],
        );
    }

    public function syncEncounters(): void
    {
        if ($this->cannotStartSync(self::ENTITY_TYPE_ENCOUNTER)) {
            return;
        }

        if ($this->shouldResumeSync(self::ENTITY_TYPE_ENCOUNTER) && $this->handleResumeLogic(self::ENTITY_TYPE_ENCOUNTER)) {
            return;
        }

        try {
            $response = EHealth::encounter()->getShortBySearchParams($this->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing encounters');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::encounter()->syncShort($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing encounters');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages(self::ENTITY_TYPE_ENCOUNTER);
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_ENCOUNTER);
            Session::flash('success', __('encounters.messages.synced_successfully'));
        }

        $this->resetSummarySection('encounters');
        $this->getEncounters();
    }

    public function getEncounters(): void
    {
        // Short encounters are open by a declaration (rule 1) or by the managing organization (rule 2) only
        $encounters = Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists()
            ? Encounter::readableFor($this->patient(), true)
            : Encounter::forLegalEntity($this->patient());

        $this->setPaginatedRecords(
            'encounters',
            $encounters->whereNot('status', EncounterStatus::DRAFT)
                ->with(['class', 'episode.type.coding', 'type.coding', 'period', 'performerSpeciality.coding']),
            'encounters',
            visible: ['id'],
        );
    }

    public function syncClinicalImpressions(): void
    {
        if ($this->cannotStartSync(self::ENTITY_TYPE_CLINICAL_IMPRESSION)) {
            return;
        }

        if ($this->shouldResumeSync(self::ENTITY_TYPE_CLINICAL_IMPRESSION) && $this->handleResumeLogic(self::ENTITY_TYPE_CLINICAL_IMPRESSION)) {
            return;
        }

        try {
            $response = EHealth::clinicalImpression()->getSummary($this->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing clinical impressions');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::clinicalImpression()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing clinical impressions');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages(self::ENTITY_TYPE_CLINICAL_IMPRESSION);
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_CLINICAL_IMPRESSION);
            Session::flash('success', __('clinical-impressions.messages.synced_successfully'));
        }

        $this->resetSummarySection('clinicalImpressions');
        $this->getClinicalImpressions();
    }

    public function getClinicalImpressions(): void
    {
        // Short clinical impressions are open by a declaration (rule 1) only
        $clinicalImpressions = Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists()
            ? ClinicalImpression::readableFor($this->patient(), true)
            : ClinicalImpression::whereRaw('1 = 0');

        $this->setPaginatedRecords(
            'clinicalImpressions',
            $clinicalImpressions->notInDraftEncounter($this->patient())->allowedForSummary()->withAllRelations(),
            'clinicalImpressions',
            visible: ['id'],
        );
    }

    public function syncImmunizations(): void
    {
        if ($this->cannotStartSync(self::ENTITY_TYPE_IMMUNIZATION)) {
            return;
        }

        if ($this->shouldResumeSync(self::ENTITY_TYPE_IMMUNIZATION) && $this->handleResumeLogic(self::ENTITY_TYPE_IMMUNIZATION)) {
            return;
        }

        try {
            $response = EHealth::immunization()->getSummary($this->uuid);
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
            $this->dispatchRemainingPages(self::ENTITY_TYPE_IMMUNIZATION);
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_IMMUNIZATION);
        }

        $this->resetSummarySection('immunizations');
        $this->getImmunizations();
    }

    public function getImmunizations(): void
    {
        $this->setPaginatedRecords(
            'immunizations',
            Immunization::forPatient($this->patient())->notInDraftEncounter($this->patient())->withAllRelations(),
            'immunizations',
            visible: ['id'],
        );
    }

    public function syncObservations(): void
    {
        if ($this->cannotStartSync(self::ENTITY_TYPE_OBSERVATION)) {
            return;
        }

        if ($this->shouldResumeSync(self::ENTITY_TYPE_OBSERVATION) && $this->handleResumeLogic(self::ENTITY_TYPE_OBSERVATION)) {
            return;
        }

        try {
            $response = EHealth::observation()->getSummary($this->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing observations');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::observation()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing observations');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages(self::ENTITY_TYPE_OBSERVATION);
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_OBSERVATION);
            Session::flash('success', __('observations.messages.synced_successfully'));
        }

        $this->resetSummarySection('observations');
        $this->getObservations();
    }

    public function getObservations(): void
    {
        // Short observations are open by a declaration (rule 1) or by the managing organization (rule 2) only
        $observations = Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists()
            ? Observation::readableFor($this->patient(), true, Auth::user())
            : Observation::forLegalEntity($this->patient());

        $this->setPaginatedRecords(
            'observations',
            $observations->notInDraftEncounter($this->patient())->notInDraftDiagnosticReport($this->patient())->allowedForSummary()->withAllRelations(),
            'observations',
            visible: ['id'],
        );
    }

    public function syncDiagnoses(): void
    {
        try {
            $response = EHealth::patient()->getActiveDiagnoses($this->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when getting diagnoses');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::personCurrentDiagnosis()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing diagnoses');

            return;
        }

        $this->resetSummarySection('diagnoses');
        $this->getDiagnoses();
    }

    public function getDiagnoses(): void
    {
        $this->setPaginatedRecords(
            'diagnoses',
            PersonCurrentDiagnosis::forPatient($this->patient())
                ->allowedForSummary()
                ->withAllRelations(),
            'diagnoses',
        );

        // A current diagnosis carries no creation moment, so its code and role are worded as they were when its
        // condition was created. A condition not synced yet leaves the current wording.
        $insertedAtByUuid = Repository::condition()->insertedAtByUuids(
            array_filter(array_map(static fn(array $diagnosis): ?string => data_get($diagnosis, 'condition.identifier.value'), $this->diagnoses)),
        );
        $this->diagnoses = array_map(
            static fn(array $diagnosis): array => [
                ...$diagnosis,
                'conditionInsertedAt' => $insertedAtByUuid[data_get($diagnosis, 'condition.identifier.value')] ?? null,
            ],
            $this->diagnoses,
        );
    }

    public function syncConditions(): void
    {
        if ($this->cannotStartSync(self::ENTITY_TYPE_CONDITION)) {
            return;
        }

        if ($this->shouldResumeSync(self::ENTITY_TYPE_CONDITION) && $this->handleResumeLogic(self::ENTITY_TYPE_CONDITION)) {
            return;
        }

        try {
            $response = EHealth::condition()->getSummary($this->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing conditions');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::condition()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing conditions');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages(self::ENTITY_TYPE_CONDITION);
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_CONDITION);
            Session::flash('success', __('conditions.messages.synced_successfully'));
        }

        $this->resetSummarySection('conditions');
        $this->getConditions();
    }

    public function getConditions(): void
    {
        // Short conditions are open by a declaration (rule 1) or by the managing organization (rule 2) only
        $conditions = Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists()
            ? Condition::readableFor($this->patient(), true)
            : Condition::forLegalEntity($this->patient());

        $this->setPaginatedRecords(
            'conditions',
            $conditions->notInDraftEncounter($this->patient())->allowedForSummary()->withAllRelations(),
            'conditions',
            fn(array $conditions) => $this->populateIcd10Descriptions($conditions),
            visible: ['id'],
        );
    }

    public function syncDiagnosticReports(): void
    {
        if ($this->cannotStartSync(self::ENTITY_TYPE_DIAGNOSTIC_REPORT)) {
            return;
        }

        if ($this->shouldResumeSync(self::ENTITY_TYPE_DIAGNOSTIC_REPORT) && $this->handleResumeLogic(self::ENTITY_TYPE_DIAGNOSTIC_REPORT)) {
            return;
        }

        try {
            $response = EHealth::diagnosticReport()->getSummary($this->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing diagnostic reports');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::diagnosticReport()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing diagnostic reports');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages(self::ENTITY_TYPE_DIAGNOSTIC_REPORT);
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_DIAGNOSTIC_REPORT);
            Session::flash('success', __('diagnostic-reports.messages.synced_successfully'));
        }

        $this->resetSummarySection('diagnosticReports');
        $this->getDiagnosticReports();
    }

    public function getDiagnosticReports(): void
    {
        // Short diagnostic reports are open by a declaration (rule 1) or by the managing organization (rule 2) only
        $diagnosticReports = Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists()
            ? DiagnosticReport::readableFor($this->patient(), true)
            : DiagnosticReport::forLegalEntity($this->patient());

        $this->setPaginatedRecords(
            'diagnosticReports',
            $diagnosticReports->whereNot('status', DiagnosticReportStatus::DRAFT)
                ->notInDraftEncounter($this->patient())
                ->allowedForSummary()
                ->withAllRelations(),
            'diagnosticReports',
            visible: ['id'],
        );

        // Unlike the other records, a report reads its creation moment without a cast, so the UTC value comes without
        // an offset and would be taken as local time. Marked as UTC, the card shows it in local time and words the
        // codes as they were at that moment.
        $this->diagnosticReports = array_map(
            static fn(array $diagnosticReport): array => [
                ...$diagnosticReport,
                'ehealthInsertedAt' => blank($diagnosticReport['ehealthInsertedAt'] ?? null)
                    ? null
                    : CarbonImmutable::parse($diagnosticReport['ehealthInsertedAt'], 'UTC')->toIso8601ZuluString(),
            ],
            $this->diagnosticReports,
        );
    }

    public function syncDevices(): void
    {
        if ($this->cannotStartSync(self::ENTITY_TYPE_DEVICE)) {
            return;
        }

        if ($this->shouldResumeSync(self::ENTITY_TYPE_DEVICE) && $this->handleResumeLogic(self::ENTITY_TYPE_DEVICE)) {
            return;
        }

        try {
            $response = EHealth::device()->getSummary($this->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing devices');

            return;
        }

        try {
            $validatedData = $response->validate();
            Repository::device()->sync($this->patient(), $validatedData);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing devices');

            return;
        }

        if ($response->isNotLast()) {
            $this->dispatchRemainingPages(self::ENTITY_TYPE_DEVICE);
        } else {
            legalEntity()->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_DEVICE);
            Session::flash('success', __('devices.messages.synced_successfully'));
        }

        $this->resetSummarySection('devices');
        $this->getDevices();
    }

    public function getDevices(): void
    {
        // Short devices are open by a declaration (rule 1) or by the recorder's legal entity (rule 2) only
        $devices = Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists()
            ? Device::readableFor($this->patient(), true)
            : Device::forLegalEntity($this->patient());

        $this->setPaginatedRecords(
            'devices',
            $devices->notInDraftEncounter($this->patient())->allowedForSummary()->withAllRelations(),
            'devices',
            visible: ['id'],
        );
    }

    /**
     * Fetch the care plans of the patient summary.
     *
     * @return void
     */
    public function syncCarePlans(): void
    {
        try {
            $response = EHealth::carePlan()->getSummary($this->uuid);
            $validatedData = $response->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when getting care plans');

            return;
        }
    }

    public function syncProcedures(): void
    {
        try {
            $response = EHealth::procedure()->getSummary($this->uuid);

            Repository::procedure()->sync($this->patient(), $response->validate());
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing procedures');

            return;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing procedures');

            return;
        }

        $this->resetSummarySection('procedures');
        $this->getProcedures();

        Session::flash('success', __('procedures.messages.synced_successfully'));
    }

    public function getProcedures(): void
    {
        // Short procedures are open by a declaration (rule 1) or by the managing organization (rule 2) only
        $procedures = Declaration::accessGrantedTo(Auth::user(), $this->patient(), legalEntity())->exists()
            ? Procedure::readableFor($this->patient(), true)
            : Procedure::forLegalEntity($this->patient());

        $this->setPaginatedRecords(
            'procedures',
            $procedures->whereNot('status', ProcedureStatus::DRAFT)
                ->notInDraftEncounter($this->patient())
                ->allowedForSummary()
                ->withAllRelations(),
            'procedures',
            visible: ['id'],
        );
    }

    private function populateIcd10Descriptions(array $conditions): void
    {
        $icd10Codes = collect($conditions)
            ->filter(
                fn(array $condition) => data_get(
                    $condition,
                    'code.coding.0.system',
                ) === 'eHealth/ICD10_AM/condition_codes',
            )
            ->map(fn(array $condition) => data_get($condition, 'code.coding.0.code'))
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        if (empty($icd10Codes)) {
            return;
        }

        $this->dictionaries['eHealth/ICD10_AM/condition_codes'] = Icd10::whereIn('code', $icd10Codes)
            ->pluck('description', 'code')
            ->toArray();
    }

    /**
     * Get batch name for entity type.
     *
     * @param  string  $entityType
     * @return string
     */
    protected function getBatchName(string $entityType): string
    {
        return match ($entityType) {
            self::ENTITY_TYPE_EPISODE => EpisodeSync::BATCH_NAME,
            self::ENTITY_TYPE_ENCOUNTER => EncounterShortSync::BATCH_NAME,
            self::ENTITY_TYPE_CLINICAL_IMPRESSION => ClinicalImpressionSync::BATCH_NAME,
            self::ENTITY_TYPE_IMMUNIZATION => ImmunizationSync::BATCH_NAME,
            self::ENTITY_TYPE_OBSERVATION => ObservationSync::BATCH_NAME,
            self::ENTITY_TYPE_CONDITION => ConditionSync::BATCH_NAME,
            self::ENTITY_TYPE_DIAGNOSTIC_REPORT => DiagnosticReportSync::BATCH_NAME,
            self::ENTITY_TYPE_DEVICE => DeviceSync::BATCH_NAME,
            default => throw new InvalidArgumentException('Unknown entity type: ' . $entityType),
        };
    }

    /**
     * Get job class for entity type.
     *
     * @param  string  $entityType
     * @return string
     */
    protected function getJobClass(string $entityType): string
    {
        return match ($entityType) {
            self::ENTITY_TYPE_EPISODE => EpisodeSync::class,
            self::ENTITY_TYPE_ENCOUNTER => EncounterShortSync::class,
            self::ENTITY_TYPE_CLINICAL_IMPRESSION => ClinicalImpressionSync::class,
            self::ENTITY_TYPE_IMMUNIZATION => ImmunizationSync::class,
            self::ENTITY_TYPE_OBSERVATION => ObservationSync::class,
            self::ENTITY_TYPE_CONDITION => ConditionSync::class,
            self::ENTITY_TYPE_DIAGNOSTIC_REPORT => DiagnosticReportSync::class,
            self::ENTITY_TYPE_DEVICE => DeviceSync::class,
            default => throw new InvalidArgumentException('Unknown entity type: ' . $entityType),
        };
    }

    /**
     * Get entity constant for entity type.
     *
     * @param  string  $entityType
     * @return string
     */
    protected function getEntityConstant(string $entityType): string
    {
        return match ($entityType) {
            self::ENTITY_TYPE_EPISODE => LegalEntity::ENTITY_EPISODE,
            self::ENTITY_TYPE_ENCOUNTER => LegalEntity::ENTITY_ENCOUNTER,
            self::ENTITY_TYPE_CLINICAL_IMPRESSION => LegalEntity::ENTITY_CLINICAL_IMPRESSION,
            self::ENTITY_TYPE_IMMUNIZATION => LegalEntity::ENTITY_IMMUNIZATION,
            self::ENTITY_TYPE_OBSERVATION => LegalEntity::ENTITY_OBSERVATION,
            self::ENTITY_TYPE_CONDITION => LegalEntity::ENTITY_CONDITION,
            self::ENTITY_TYPE_DIAGNOSTIC_REPORT => LegalEntity::ENTITY_DIAGNOSTIC_REPORT,
            self::ENTITY_TYPE_DEVICE => LegalEntity::ENTITY_DEVICE,
            default => throw new InvalidArgumentException('Unknown entity type: ' . $entityType),
        };
    }

    public function render(): View
    {
        // A batch can finish during any request, including one that opens another section.
        foreach (self::SYNC_SECTIONS as $entity => $section) {
            $ids = $this->patientSyncBatchIds($entity);
            if ($ids !== []) {
                $this->syncBatches[$entity] = $ids;
            } elseif (isset($this->syncBatches[$entity])) {
                unset($this->syncBatches[$entity]);
                $this->loadSummarySection($section);
            }
        }

        return view('livewire.person.records.summary');
    }
}
