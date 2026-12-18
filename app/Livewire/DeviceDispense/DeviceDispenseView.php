<?php

declare(strict_types=1);

namespace App\Livewire\DeviceDispense;

use App\Classes\eHealth\EHealth;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\Person\Records\BasePatientComponent;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\DeviceDispense;
use App\Models\MedicalEvents\Sql\DeviceDispenseDetail;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;
use App\Services\Dictionary\Collections\ServiceCollection;
use App\Services\Dictionary\Dictionaries\ServiceDictionary;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Throwable;

class DeviceDispenseView extends BasePatientComponent
{
    /**
     * ID of the device dispense being displayed.
     *
     * @var int
     */
    #[Locked]
    public int $deviceDispenseId;

    /**
     * Number of the linked Device Request.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $deviceRequestNumber = null;

    /**
     * Request-scoped memoized device dispense.
     *
     * @var DeviceDispense|null
     */
    private ?DeviceDispense $deviceDispenseModel = null;

    protected array $dictionaryNames = [
        'device_definition_classification_type',
        'device_unit',
        'eHealth/report_origins',
    ];

    /**
     * Bind the route models and load the device dispense being displayed.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Person|null  $person
     * @param  Preperson|null  $preperson
     * @param  DeviceDispense|null  $deviceDispense
     * @return void
     */
    public function mount(
        LegalEntity $legalEntity,
        ?Person $person = null,
        ?Preperson $preperson = null,
        ?DeviceDispense $deviceDispense = null,
    ): void {
        parent::mount($legalEntity, $person, $preperson);

        $this->getDictionary($deviceDispense->ehealthInsertedAt);
        $this->loadCustomDictionaries();

        $this->deviceDispenseId = $deviceDispense->id;

        $this->deviceRequestNumber = $this->resolveDeviceRequestNumber($this->deviceDispense());
    }

    /**
     * Resolve the encounter associated with the device dispense.
     *
     * @param  DeviceDispense  $deviceDispense
     * @return Encounter|null
     */
    protected function encounter(DeviceDispense $deviceDispense): ?Encounter
    {
        $uuid = $deviceDispense->encounter?->value;

        if ($uuid === null) {
            return null;
        }

        $encounter = Encounter::readableFor($this->patient(), true)
            ->whereUuid($uuid)
            ->first();

        return $encounter !== null && Auth::user()->can('view', [$encounter, $this->patient()]) ? $encounter : null;
    }

    /**
     * Resolve the linked Device Request number.
     *
     * @param  DeviceDispense  $deviceDispense
     * @return string|null
     */
    protected function resolveDeviceRequestNumber(DeviceDispense $deviceDispense): ?string
    {
        $uuid = $deviceDispense->basedOn?->value;

        if ($this->personId === null || !is_string($uuid) || !Str::isUuid($uuid)) {
            return null;
        }

        $numbers = Repository::deviceRequest()
            ->requestNumbersByUuids($this->personId, [$uuid]);

        if (filled($numbers[$uuid] ?? null)) {
            return $numbers[$uuid];
        }

        try {
            $request = EHealth::deviceRequest()
                ->getById($this->uuid, $uuid)
                ->getData();

            return $request['requisition'] ?? null;
        } catch (EHealthException|EHealthConnectionException $exception) {
            Log::warning('Unable to load saved Device Request number', [
                'exceptionType' => $exception::class,
            ]);

            return null;
        }
    }

    /**
     * Resolve the linked encounter name.
     *
     * @param  DeviceDispense  $deviceDispense
     * @return string|null
     */
    protected function encounterName(DeviceDispense $deviceDispense): ?string
    {
        if ($deviceDispense->encounter?->displayValue) {
            return $deviceDispense->encounter->displayValue;
        }

        $uuid = $deviceDispense->encounter?->value;

        if ($uuid === null) {
            return null;
        }

        $encounter = collect(
            Repository::encounter()->getByPersonId($this->patient(), true),
        )->firstWhere('uuid', $uuid);

        return $encounter['name'] ?? $uuid;
    }

    /**
     * Load dictionaries that are not part of the standard basic dictionary list.
     *
     * @return void
     */
    protected function loadCustomDictionaries(): void
    {
        $this->dictionaries['eHealth/assistive_devices'] = dictionary()
            ->basics()
            ->byName('eHealth/assistive_devices', false)
            ->flattenedChildValues()
            ->toArray();
    }

    /**
     * Synchronize the device dispense with eHealth.
     *
     * @return void
     */
    public function sync(): void
    {
        $deviceDispense = $this->deviceDispense();

        if (Auth::user()->cannot('view', [$deviceDispense, $this->patient()])) {
            Session::flash('error', __('device-dispenses.policy.view'));

            return;
        }

        try {
            $response = EHealth::deviceDispense()->getById($this->uuid, $deviceDispense->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing the device dispense');

            return;
        }

        try {
            Repository::deviceDispense()->sync($this->patient(), [$response->validate()]);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing the device dispense');

            return;
        }

        $this->deviceDispenseModel = null;
        $this->deviceRequestNumber = $this->resolveDeviceRequestNumber($this->deviceDispense());

        Session::flash('success', __('device-dispenses.messages.record_synced_successfully'));
    }

    /**
     * Resolve the device dispense being displayed, scoped to the patient and the persons merged into it so that a
     * record belonging to somebody else is not reachable by its ID.
     *
     * @return DeviceDispense
     */
    protected function deviceDispense(): DeviceDispense
    {
        return $this->deviceDispenseModel ??= DeviceDispense::readableFor($this->patient(), true)
            ->withAllRelations()
            ->whereId($this->deviceDispenseId)
            ->firstOrFail();
    }

    /**
     * Resolve the medical device name for a dispense detail.
     *
     * @param  DeviceDispenseDetail  $detail
     * @return string|null
     */
    protected function deviceName(DeviceDispenseDetail $detail): ?string
    {
        if ($detail->device?->displayValue) {
            return $detail->device->displayValue;
        }

        $deviceDefinitionId = $detail->device?->value;
        $deviceCode = $detail->deviceCode?->coding->first()?->code;

        if ($deviceDefinitionId) {
            $deviceDefinition = dictionary()
                ->deviceDefinitions()
                ->firstWhere('id', $deviceDefinitionId);

            return data_get($deviceDefinition, 'device_names.0.name') ?? $deviceDefinitionId;
        }

        $system = $detail->deviceCode?->coding->first()?->system;

        return $this->dictionaries[$system][$deviceCode] ?? $deviceCode;
    }

    /**
     * Resolve the report origin name.
     *
     * @param  DeviceDispense  $deviceDispense
     * @return string|null
     */
    protected function reportOriginName(DeviceDispense $deviceDispense): ?string
    {
        $code = $deviceDispense->reportOrigin?->coding->first()?->code;

        return $this->dictionaries['eHealth/report_origins'][$code] ?? $deviceDispense->reportOrigin?->text ?? $code;
    }

    /**
     * Resolve the medical program name.
     *
     * @param  DeviceDispense  $deviceDispense
     * @return string|null
     */
    protected function programName(DeviceDispense $deviceDispense): ?string
    {
        if ($deviceDispense->program?->displayValue) {
            return $deviceDispense->program->displayValue;
        }

        $uuid = $deviceDispense->program?->value;

        if ($uuid === null) {
            return null;
        }

        $program = dictionary()
            ->medicalPrograms()
            ->firstWhere('id', $uuid);

        return data_get($program, 'name') ?? $uuid;
    }

    /**
     * Resolve the performer full name.
     *
     * @param  DeviceDispense  $deviceDispense
     * @return string|null
     */
    protected function performerName(DeviceDispense $deviceDispense): ?string
    {
        if ($deviceDispense->performer?->displayValue) {
            return $deviceDispense->performer->displayValue;
        }

        $uuid = $deviceDispense->performer?->value;

        if ($uuid === null) {
            return null;
        }

        return Employee::with('party:id,last_name,first_name,second_name')
            ->firstWhere('uuid', $uuid)?->fullName ?? $uuid;
    }

    /**
     * Resolve the performer legal entity name.
     *
     * @param  DeviceDispense  $deviceDispense
     * @return string|null
     */
    protected function legalEntityName(DeviceDispense $deviceDispense): ?string
    {
        if ($deviceDispense->performerLegalEntity?->displayValue) {
            return $deviceDispense->performerLegalEntity->displayValue;
        }

        $uuid = $deviceDispense->performerLegalEntity?->value;

        if ($uuid === null) {
            return null;
        }

        return LegalEntity::query()->whereUuid($uuid)->first()?->name ?? $uuid;
    }

    /**
     * Resolve the dispense location name.
     *
     * @param  DeviceDispense  $deviceDispense
     * @return string|null
     */
    protected function locationName(DeviceDispense $deviceDispense): ?string
    {
        if ($deviceDispense->location?->displayValue) {
            return $deviceDispense->location->displayValue;
        }

        $uuid = $deviceDispense->location?->value;

        if ($uuid === null) {
            return null;
        }

        return Division::query()->whereUuid($uuid)->value('name') ?? $uuid;
    }

    /**
     * Resolve the linked procedure name.
     *
     * @param  DeviceDispense  $deviceDispense
     * @return string|null
     */
    protected function procedureName(DeviceDispense $deviceDispense): ?string
    {
        $uuid = $deviceDispense->partOf?->value;

        if ($uuid === null) {
            return null;
        }

        $procedure = Procedure::forPatient($this->patient())
            ->whereUuid($uuid)
            ->first();

        if ($procedure === null) {
            return $uuid;
        }

        return __('procedures.label') . ' ' . $procedure->created_at->format(config('app.date_format'));
    }

    /**
     * Prepare supporting medical records for display.
     *
     * @param  DeviceDispense  $deviceDispense
     * @return array
     */
    private function supportingInfo(DeviceDispense $deviceDispense): array
    {
        $supportingInfo = $deviceDispense->supportingInfo;

        if ($supportingInfo->isEmpty()) {
            return [];
        }

        $uuidsByType = $supportingInfo
            ->groupBy(
                static fn($supporting): ?string
                    => $supporting->type->first()?->coding->first()?->code,
            )
            ->map(
                static fn($group): array => $group
                    ->pluck('value')
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray(),
            );

        $detailsMap = array_merge(
            Repository::condition()->getDetailsMapByUuids($uuidsByType->get('condition', [])),
            Repository::observation()->getDetailsMapByUuids($uuidsByType->get('observation', [])),
            Repository::diagnosticReport()->getDetailsMapByUuids($uuidsByType->get('diagnostic_report', [])),
            Repository::procedure()->getDetailsMapByUuids($uuidsByType->get('procedure', [])),
            Repository::encounter()->getDetailsMapByUuids($uuidsByType->get('encounter', [])),
            Repository::episode()->getDetailsMapByUuids(array_merge($uuidsByType->get('episode', []), $uuidsByType->get('episode_of_care', []))),
        );

        $serviceIds = collect($detailsMap)
            ->whereIn('type', ['procedure', 'diagnostic_report'])
            ->pluck('codeCode')
            ->filter()
            ->unique()
            ->all();

        $services = $serviceIds === []
            ? collect()
            : ServiceCollection::make(Cache::get(ServiceDictionary::KEY, []))
                ->flattened()
                ->whereIn('id', $serviceIds)
                ->keyBy('id');

        $codeSystems = collect($detailsMap)
            ->pluck('codeSystem')
            ->intersect([
                'eHealth/LOINC/observation_codes',
                'eHealth/ICPC2/condition_codes',
                'eHealth/ICF/classifiers',
            ])
            ->unique()
            ->all();

        $descriptions = [];

        if ($codeSystems !== []) {
            $basics = dictionary()->basics();

            $descriptions = $basics->getMultipleFormatted(
                array_diff($codeSystems, ['eHealth/ICF/classifiers']),
                onlyActive: false,
            )->toArray();

            if (in_array('eHealth/ICF/classifiers', $codeSystems, true)
                && $basics->contains('name', 'eHealth/ICF/classifiers')) {
                $descriptions['eHealth/ICF/classifiers'] = $basics
                    ->byName('eHealth/ICF/classifiers', false)
                    ->flattenedChildValues()
                    ->toArray();
            }
        }

        return $supportingInfo
            ->map(static function ($supporting) use ($detailsMap, $services, $descriptions): array {
                $uuid = $supporting->value;
                $details = $detailsMap[$uuid] ?? [];
                $code = $details['codeCode'] ?? '';
                $type = $supporting->type->first()?->coding->first()?->code;
                $service = $services->get($code);
                $description = $descriptions[$details['codeSystem'] ?? ''][$code] ?? null;

                // Each referenced record keeps the wording in force when it was created. An encounter is named by its
                // primary diagnosis, so the moment that diagnosis was created is used instead of the encounter's date.
                // The nested classifiers are kept apart from the basic dictionaries, so they keep the description found above.
                if ($description !== null) {
                    $description = dictionary()->basics()->descriptionAt(
                        $details['codeSystem'],
                        $code,
                        $details['codeInsertedAt'] ?? ($details['ehealthInsertedAt'] ?? null),
                    ) ?? $description;
                }

                $name = match (true) {
                    $service !== null => "{$service['code']} / {$service['name']}",
                    filled($details['codeDisplayValue'] ?? null) => $details['codeDisplayValue'],
                    $description !== null => "$code - $description",
                    default => $code ?: $uuid ?: '-',
                };

                return [
                    'uuid' => $uuid,
                    'type' => $type,
                    'recordDate' => $details['recordDate']
                        ?? convertToAppDateFormat($details['ehealthInsertedAt'] ?? null),
                    'name' => $name,
                ];
            })
            ->values()
            ->toArray();
    }

    /**
     * Render the device dispense details page.
     *
     * @return View
     */
    public function render(): View
    {
        $deviceDispense = $this->deviceDispense()->loadMissing([
            'insertedByUser.party',
            'updatedByUser.party',
        ]);

        return view('livewire.device-dispense.device-dispense-view')->with([
            'deviceDispense' => $deviceDispense,
            'encounter' => $this->encounter($deviceDispense),
            'deviceNames' => $deviceDispense->details->mapWithKeys(
                fn(DeviceDispenseDetail $detail): array => [
                    $detail->id => $this->deviceName($detail),
                ],
            ),
            'deviceUnits' => $this->dictionaries['device_unit'] ?? [],
            'programName' => $this->programName($deviceDispense),
            'reportOriginName' => $this->reportOriginName($deviceDispense),
            'performerName' => $this->performerName($deviceDispense),
            'legalEntityName' => $this->legalEntityName($deviceDispense),
            'locationName' => $this->locationName($deviceDispense),
            'procedureName' => $this->procedureName($deviceDispense),
            'encounterName' => $this->encounterName($deviceDispense),
            'supportingInfo' => $this->supportingInfo($deviceDispense),
        ]);
    }
}
