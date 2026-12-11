<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Classes\eHealth\EHealth;
use App\Dto\CarePlan\Ehealth as CarePlanEhealth;
use App\Dto\CarePlan\Model as CarePlanData;
use App\Enums\CarePlanStatus;
use App\Enums\Person\ProcedureStatus;
use App\Enums\User\Role;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Exceptions\Signature\SignatureException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\CarePlan\Forms\CarePlanForm;
use App\Models\CarePlan;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Repositories\Repository;
use App\Traits\FormTrait;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Creates a care plan based on a finished encounter of the patient.
 * The route checks access with EncounterPolicy::createCarePlan(), CarePlanForm validates the fields,
 * the DTOs map the form and the repository stores the care plan.
 */
class EncounterCarePlanCreate extends Component
{
    use FormTrait;

    /**
     * Fields of the care plan.
     *
     * @var CarePlanForm
     */
    public CarePlanForm $form;

    /**
     * Local ID of the patient.
     *
     * @var int
     */
    #[Locked]
    public int $personId;

    /**
     * eHealth UUID of the patient, shown by the patient layout.
     *
     * @var string
     */
    #[Locked]
    public string $uuid;

    /**
     * Full name of the patient, shown by the patient layout.
     *
     * @var string
     */
    #[Locked]
    public string $patientFullName;

    /**
     * Local ID of the encounter the care plan is based on.
     *
     * @var int
     */
    #[Locked]
    public int $encounterId;

    /**
     * Local ID of the employee who authors the care plan, null when the user has no employee for the terms of service.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $authorId = null;

    /**
     * Category codes allowed for the diagnoses of the encounter.
     *
     * @var list<string>
     */
    #[Locked]
    public array $allowedCategoryCodes = [];

    /**
     * Doctors and specialists of the legal entity who may be co-authors.
     *
     * @var list<array{uuid: string, name: string}>
     */
    #[Locked]
    public array $doctors = [];

    /**
     * Episodes which may be attached as supporting info.
     *
     * @var list<array{uuid: string, name: string, date: string}>
     */
    #[Locked]
    public array $availableEpisodes = [];

    /**
     * Diagnoses of the encounter, shown read-only.
     *
     * @var list<array{date: string, name: string}>
     */
    #[Locked]
    public array $diagnoses = [];

    /**
     * Kind of the medical record selected in the supporting info picker.
     *
     * @var string
     */
    public string $medicalRecordType = 'CONDITION';

    /**
     * Whether the KEP signature modal is open.
     *
     * @var bool
     */
    public bool $showSignatureModal = false;

    /**
     * Dictionaries to load via FormTrait::getDictionary().
     *
     * @var list<string>
     */
    protected array $dictionaryNames = [
        'eHealth/care_plan_categories',
        'eHealth/encounter_classes',
        'PROVIDING_CONDITION',
    ];

    /**
     * Fill the form from the encounter: the fields the user cannot change and the options the form validates against.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Person  $person
     * @param  Encounter  $encounter
     * @return void
     */
    public function mount(LegalEntity $legalEntity, Person $person, Encounter $encounter): void
    {
        $user = Auth::user();
        $encounter->loadMissing(['period', 'episode', 'class', 'diagnoses.condition']);

        $this->personId = $person->id;
        $this->uuid = $person->uuid;
        $this->patientFullName = $person->fullName;
        $this->encounterId = $encounter->id;

        $this->form->uuid = Str::uuid()->toString();
        $this->form->patient = $person->fullName;
        $this->form->patientUuid = $person->uuid;
        $this->form->legalEntityUuid = $legalEntity->uuid;
        $this->form->encounter = $encounter->uuid;
        $this->form->medical_number = (string) $encounter->id;
        $this->form->termsOfService = $encounter->class?->code === 'INPATIENT' ? 'INPATIENT' : 'OUTPATIENT';
        $this->form->title = __('care-plan.default_title', [
            'date' => Carbon::parse($encounter->period?->start ?? now())->format('d.m.Y'),
        ]);
        $this->form->periodStart = now()->format(config('app.date_format'));
        $this->form->periodStartTime = now()->format('H:i');

        // The care plan addresses the condition of the primary diagnosis of the encounter
        $this->form->addresses = MedicalEventsRepository::encounter()->primaryDiagnosisConditions($encounter)
            ->map(static fn (Condition $condition): ?array => MedicalEventsRepository::codeableConcept()->toResource($condition->code))
            ->filter()
            ->values()
            ->all();
        $this->allowedCategoryCodes = $this->form->categoryCodes();
        $this->form->category = count($this->allowedCategoryCodes) === 1 ? $this->allowedCategoryCodes[0] : '';

        // eHealth ties the author to the terms of service of the encounter
        $author = $user->getCarePlanWriterEmployee($this->form->termsOfService);
        $this->authorId = $author?->id;
        $this->form->authorUuid = (string) $author?->uuid;
        $this->form->author = (string) $author?->party?->fullName;

        $this->doctors = Employee::active()
            ->whereLegalEntityId($legalEntity->id)
            ->whereIn('employee_type', [Role::DOCTOR, Role::SPECIALIST])
            ->with('party')
            ->get()
            ->filter(static fn (Employee $employee): bool => $employee->party !== null)
            ->map(static fn (Employee $employee): array => [
                'uuid' => $employee->uuid,
                'name' => $employee->party->fullName.' ('.($employee->position ?? '').')',
            ])
            ->values()
            ->all();

        $this->availableEpisodes = $person->filterRecordsWithMerged(Episode::attachableToCarePlan($encounter))
            ->with('period')
            ->get()
            ->filter(static fn (Episode $episode): bool => $user->can('view', [$episode, $person]))
            ->map(static fn (Episode $episode): array => [
                'uuid' => $episode->uuid,
                'name' => $episode->name,
                'date' => $episode->period?->start ? Carbon::parse($episode->period->start)->format('d.m.Y') : '',
            ])
            ->values()
            ->all();
        $this->form->episodes = array_values(array_filter(
            $this->availableEpisodes,
            static fn (array $episode): bool => $episode['uuid'] === $encounter->episode?->value
        ));

        // Completed procedures and final diagnostic reports of the encounter may be attached, keyed by "type:uuid"
        $procedures = $person->filterRecordsWithMerged(Procedure::forEncounter($encounter->uuid))
            ->whereStatus(ProcedureStatus::COMPLETED)
            ->with('code')
            ->get()
            ->toBase();
        $reports = $person->filterRecordsWithMerged(DiagnosticReport::forEncounter($encounter->uuid))
            ->final()
            ->with('code')
            ->get()
            ->toBase();
        $this->form->medicalRecordLabels = $procedures->concat($reports)
            ->filter(static fn (Procedure|DiagnosticReport $record): bool => $user->can('view', [$record, $person]))
            ->mapWithKeys(static function (Procedure|DiagnosticReport $record): array {
                $type = $record instanceof Procedure ? 'procedure' : 'diagnostic_report';
                $label = $record->code?->displayValue ?: ($record->code?->value ?: $record->uuid);

                return [$type.':'.$record->uuid => __('care-plan.emz_type.'.$type).' — '.$label];
            })
            ->all();

        // A condition of a merged patient is shown only when the user may view it
        $this->diagnoses = $person->filterRecordsWithMerged(Condition::diagnosedInEncounter($encounter))
            ->with('code.coding')
            ->get()
            ->filter(static fn (Condition $condition): bool => (int) $condition->personId === $person->id
                || $user->can('view', [$condition, $person]))
            ->map(static fn (Condition $condition): array => [
                'date' => $condition->assertedDate ? Carbon::parse($condition->assertedDate)->format('d.m.Y') : '-',
                'name' => ($condition->code?->text ?: null) ?? ($condition->code?->coding?->first()?->code ?: null) ?? '-',
            ])
            ->values()
            ->all();

        $this->getDictionary();
    }

    /**
     * Validate the form and store the care plan locally with the draft status, to be signed later.
     *
     * @return void
     */
    public function save(): void
    {
        try {
            $this->form->validate($this->form->rulesForCreate(array_column($this->doctors, 'uuid'), array_column($this->availableEpisodes, 'uuid')));
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        try {
            $carePlan = Repository::carePlan()->save(
                objectMapper()->map($this->form, CarePlanData::class),
                new CarePlan([
                    'uuid' => $this->form->uuid,
                    'person_id' => $this->personId,
                    'legal_entity_id' => legalEntity()->id,
                    'author_id' => $this->authorId,
                    'encounter_id' => $this->encounterId,
                ])
            );
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store care plan');

            return;
        }

        Session::flash('success', __('care-plan.draft_saved'));
        $this->redirectRoute('care-plans.edit', [legalEntity(), $carePlan->id], navigate: true);
    }

    /**
     * Sign the care plan with KEP, store it locally and send it to eHealth.
     * The payload is signed before anything is stored, so a wrong key or password leaves no record behind.
     * Once stored, the page always moves to the care plan, whose page shows whether eHealth confirmed it.
     *
     * @param  string  $keyContainer  Key container in base64, passed by the signature modal
     * @param  string  $password  Password of the key container
     * @return void
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        try {
            $validated = $this->form->validate([
                ...$this->form->rulesForCreate(array_column($this->doctors, 'uuid'), array_column($this->availableEpisodes, 'uuid')),
                ...$this->form->signingRules(),
            ]);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());
            // An error of a signing field keeps the modal open, so the key can be fixed
            $this->showSignatureModal = $exception->validator->errors()->hasAny(['form.knedp', 'form.keyContainer', 'form.password']);

            return;
        }

        try {
            $signedContent = signatureService()->signData(
                objectMapper()->map($this->form, CarePlanEhealth::class)->toArray(),
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password'],
                Auth::user()->party->taxId
            );
        } catch (SignatureException $exception) {
            $exception->handle('Error while signing care plan');

            return;
        }

        $this->showSignatureModal = false;

        try {
            $carePlan = Repository::carePlan()->save(
                objectMapper()->map($this->form, CarePlanData::class),
                new CarePlan([
                    'uuid' => $this->form->uuid,
                    'person_id' => $this->personId,
                    'legal_entity_id' => legalEntity()->id,
                    'author_id' => $this->authorId,
                    'encounter_id' => $this->encounterId,
                ])
            );
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store care plan');

            return;
        }

        // The care plan is marked as submitted before it is sent, so it is not signed again while the result is unknown
        try {
            $submission = Repository::carePlan()->beginSubmission($carePlan, ['status' => CarePlanStatus::PENDING->value]);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while starting care plan submission');
            $this->redirectRoute('care-plans.show', [legalEntity(), $carePlan->id], navigate: true);

            return;
        }

        try {
            $response = EHealth::carePlan()->create($this->form->patientUuid, [
                'signed_data' => $signedContent,
                'signed_data_encoding' => 'base64'
            ]);
        } catch (EHealthValidationException|EHealthResponseException|EHealthConnectionException $exception) {
            $exception->handle('Error while creating care plan');
            RemoteEHealthLinksProcessing::markSubmissionFailed($submission);
            $this->redirectRoute('care-plans.show', [legalEntity(), $carePlan->id], navigate: true);

            return;
        }

        // The request is received already, so the care plan stays submitted even if following its result fails
        try {
            $result = $response->validate();

            if ($response->getStatusCode() !== 201) {
                // 202, the default: eHealth processes the request in a job, which is followed in the queue
                RemoteEHealthLinksProcessing::track($submission, $result);
                Session::flash('info', __('care-plan.submission_pending'));
            } else {
                // 201: eHealth has created the care plan at once, so it is confirmed with the returned one
                RemoteEHealthLinksProcessing::finishSubmission(
                    $submission,
                    ['status' => 'processed', 'response_data' => $result],
                    Auth::user(),
                    legalEntity(),
                    Session::get(config('ehealth.api.oauth.bearer_token'))
                );
                Session::flash('success', __('care-plan.submission_confirmed'));
            }
        } catch (Throwable $exception) {
            Log::channel('e_health_errors')->error('Submitted care plan is not tracked', [
                'carePlanId' => $carePlan->id,
                'statusCode' => $response->getStatusCode(),
                'exception' => $exception->getMessage()
            ]);
            Session::flash('error', __('errors.ehealth.messages.submission_not_tracked'));
        }

        $this->redirectRoute('care-plans.show', [legalEntity(), $carePlan->id], navigate: true);
    }

    /**
     * Render the care plan form.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.encounter-care-plan-create', [
            'categories' => $this->dictionaries['eHealth/care_plan_categories'] ?? [],
        ]);
    }
}
