<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Classes\eHealth\EHealth;
use App\Dto\CarePlan\Ehealth as EhealthData;
use App\Dto\CarePlan\Model as CarePlanData;
use App\Enums\CarePlanStatus;
use App\Enums\CarePlanTermsOfService;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\CarePlan\Forms\CarePlanForm as Form;
use App\Models\CarePlan;
use App\Models\Declaration;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\Person\Person;
use App\Repositories\Repository;
use App\Traits\FormTrait;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Creates a care plan based on a finished encounter of the patient.
 */
class EncounterCarePlanCreate extends Component
{
    use FormTrait;

    public Form $form;

    /**
     * Local ID of the patient.
     *
     * @var int
     */
    #[Locked]
    public int $personId;

    /**
     * UUID of the patient.
     *
     * @var string
     */
    #[Locked]
    public string $uuid;

    /**
     * Full name of the patient.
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
     * UUID of the episode the encounter belongs to.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $encounterEpisodeUuid = null;

    /**
     * Local ID of the employee who authors the care plan, null when the user has no such employee.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $authorId = null;

    /**
     * Type of the medical record selected in the supporting info picker.
     *
     * @var string
     */
    public string $medicalRecordType = 'CONDITION';

    /**
     * Whether the signature modal is open.
     *
     * @var bool
     */
    public bool $showSignatureModal = false;

    protected array $dictionaryNames = ['eHealth/care_plan_categories', 'eHealth/encounter_classes', 'POSITION'];

    /**
     * Load the dictionaries and fill the form from the patient and the encounter.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Person  $person
     * @param  Encounter  $encounter
     * @return void
     */
    public function mount(LegalEntity $legalEntity, Person $person, Encounter $encounter): void
    {
        $this->personId = $person->id;
        $this->uuid = $person->uuid;
        $this->patientFullName = $person->fullName;
        $this->encounterId = $encounter->id;
        $this->encounterEpisodeUuid = $encounter->episode?->value;

        $this->getDictionary();

        $this->fillForm($person, $encounter);
        $this->loadAuthor();
    }

    /**
     * Patient the care plan is for.
     *
     * @return Person
     */
    #[Computed]
    public function person(): Person
    {
        return Person::findOrFail($this->personId);
    }

    /**
     * Whether the user has access to all the data of the patient, not only to the records of the current legal entity.
     *
     * @return bool
     */
    #[Computed]
    public function hasPatientAccess(): bool
    {
        return Declaration::accessGrantedTo(Auth::user(), $this->person, legalEntity())->exists()
            || Approval::accessGrantedTo(Auth::user(), $this->person, legalEntity())->exists();
    }

    /**
     * Employees of the current legal entity that can be picked as co-authors.
     *
     * @return list<array{uuid: string, name: string}>
     */
    #[Computed]
    public function doctors(): array
    {
        return Employee::carePlanContributors(legalEntity()->id)
            ->get()
            ->map(fn(Employee $employee): array => [
                'uuid' => $employee->uuid,
                'name' => $employee->fullName . ' - ' . ($this->dictionaries['POSITION'][$employee->position] ?? ''),
            ])
            ->all();
    }

    /**
     * Episodes of the patient that can be attached as supporting info.
     *
     * @return list<array{uuid: string, name: string, date: string}>
     */
    #[Computed]
    public function availableEpisodes(): array
    {
        return Episode::readableFor($this->person, $this->hasPatientAccess)
            ->attachableToCarePlan($this->encounterEpisodeUuid)
            ->get()
            ->map(fn(Episode $episode): array => [
                'uuid' => $episode->uuid,
                'name' => $episode->name,
                'date' => $this->formatDate($episode->period?->start),
            ])
            ->all();
    }

    /**
     * Diagnoses of the encounter.
     *
     * @return list<array{date: string, name: string}>
     */
    #[Computed]
    public function diagnoses(): array
    {
        return Condition::readableFor($this->person, $this->hasPatientAccess)
            ->diagnosedInEncounter($this->encounterId)
            ->get()
            ->map(fn(Condition $condition): array => [
                'date' => $this->formatDate($condition->assertedDate),
                'name' => ($condition->code?->text ?: $condition->code?->coding->first()?->code) ?? '-',
            ])
            ->all();
    }

    /**
     * Validate the form and keep the care plan as a local draft.
     *
     * @return void
     */
    public function save(): void
    {
        if ($this->validateForm($this->form->rulesForCreate(array_column($this->availableEpisodes, 'uuid'))) === null) {
            return;
        }

        try {
            $carePlan = $this->storeCarePlan();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store care plan draft');

            return;
        }

        Session::flash('success', __('care-plan.draft_saved'));

        $this->redirectRoute('care-plans.edit', [legalEntity(), $carePlan->id], navigate: true);
    }

    /**
     * Validate and sign the form, store the care plan as a draft and submit it to eHealth.
     * The content is signed before the care plan is stored, so a wrong key or password leaves no record behind.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        $validated = $this->validateForm([
            ...$this->form->rulesForCreate(array_column($this->availableEpisodes, 'uuid')),
            ...$this->form->signingRules(),
        ]);

        if ($validated === null) {
            $this->showSignatureModal = $this->getErrorBag()->hasAny(['form.knedp', 'form.keyContainer', 'form.password']);

            return;
        }

        try {
            $signedContent = signatureService()->signData(
                objectMapper()->map($this->form, EhealthData::class)->toArray(),
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException $exception) {
            $exception->handle('Error when signing care plan');

            return;
        }

        $this->showSignatureModal = false;

        try {
            $carePlan = $this->storeCarePlan();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store care plan draft');

            return;
        }

        $this->submitToEHealth($carePlan, $signedContent);
    }

    /**
     * Fill the fields taken from the patient and the encounter, and start the care plan now by default.
     * The only allowed category is selected, while among several the user chooses.
     * The episode of the encounter is attached as supporting info.
     *
     * @param  Person  $person
     * @param  Encounter  $encounter
     * @return void
     */
    protected function fillForm(Person $person, Encounter $encounter): void
    {
        $this->form->uuid = Str::uuid()->toString();
        $this->form->patient = $person->fullName;
        $this->form->patientUuid = $person->uuid;
        $this->form->legalEntityUuid = legalEntity()->uuid;
        $this->form->encounter = $encounter->uuid;
        $this->form->medical_number = (string) $encounter->id;
        $this->form->termsOfService = (CarePlanTermsOfService::tryFrom((string) $encounter->class?->code)
            ?? CarePlanTermsOfService::OUTPATIENT)->value;
        $this->form->title = __('care-plan.default_title', ['date' => $this->formatDate($encounter->period?->start)]);
        $this->form->periodStart = now()->format(config('app.date_format'));
        $this->form->periodStartTime = now()->format('H:i');

        $this->form->addresses = Repository::carePlan()->encounterData($encounter->uuid, $person->id)['addresses'];
        $this->form->allowedCategories = Repository::carePlan()->categoryCodesForEncounter($encounter->uuid, $person->id);

        if (count($this->form->allowedCategories) === 1) {
            $this->form->category = $this->form->allowedCategories[0];
        }

        $this->form->episodes = array_values(
            array_filter($this->availableEpisodes, fn(array $episode): bool => $episode['uuid'] === $this->encounterEpisodeUuid),
        );
    }

    /**
     * Set the employee of the user who provides care on the terms of service of the encounter as the author.
     *
     * @return void
     */
    protected function loadAuthor(): void
    {
        $author = Auth::user()->getCarePlanWriterEmployee($this->form->termsOfService);

        if ($author === null) {
            return;
        }

        $this->authorId = $author->id;
        $this->form->authorUuid = $author->uuid;
        $this->form->author = $author->fullName;
    }

    /**
     * Validate the form against the given rules, flashing the first error;
     * returns `null` when the data is invalid.
     *
     * @param  array  $rules
     * @return array|null
     */
    protected function validateForm(array $rules): ?array
    {
        try {
            return $this->form->validate($rules);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return null;
        }
    }

    /**
     * Store the care plan mapped from the form as a draft.
     *
     * @return CarePlan
     * @throws Throwable
     */
    protected function storeCarePlan(): CarePlan
    {
        return Repository::carePlan()->save(
            objectMapper()->map($this->form, CarePlanData::class),
            new CarePlan([
                'person_id' => $this->personId,
                'legal_entity_id' => legalEntity()->id,
                'author_id' => $this->authorId,
                'encounter_id' => $this->encounterId,
            ]),
        );
    }

    /**
     * Submit the stored draft to eHealth with its signed content. eHealth either creates the care plan at once
     * or processes it with a job, which is followed until it is finished.
     *
     * @param  CarePlan  $carePlan
     * @param  string  $signedContent
     * @return void
     */
    protected function submitToEHealth(CarePlan $carePlan, string $signedContent): void
    {
        try {
            $submission = Repository::carePlan()->beginSubmission($carePlan, ['status' => CarePlanStatus::PENDING->value]);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while starting care plan submission');
            $this->redirectToCarePlan($carePlan->id);

            return;
        }

        try {
            $response = EHealth::carePlan()->create($this->uuid, [
                'signed_data' => $signedContent,
                'signed_data_encoding' => 'base64',
            ]);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while creating care plan');
            $submission->markAsFailed();
            $this->redirectToCarePlan($carePlan->id);

            return;
        }

        try {
            $responseData = $response->validate();

            if ($response->getStatusCode() === Response::HTTP_CREATED) {
                RemoteEHealthLinksProcessing::finishSubmission(
                    $submission,
                    ['status' => JobStatus::PROCESSED->value, 'response_data' => $responseData],
                    Auth::user(),
                    legalEntity(),
                    Session::get(config('ehealth.api.oauth.bearer_token')),
                );

                Session::flash('success', __('care-plan.submission_confirmed'));
            } else {
                RemoteEHealthLinksProcessing::track($submission, $responseData);

                Session::flash('success', __('care-plan.submission_pending'));
            }
        } catch (Throwable $exception) {
            Log::channel('e_health_errors')->error('Submitted care plan is not tracked', [
                'carePlanId' => $carePlan->id,
                'statusCode' => $response->getStatusCode(),
                'exception' => $exception->getMessage(),
            ]);
            Session::flash('error', __('errors.ehealth.messages.submission_not_tracked'));
        }

        $this->redirectToCarePlan($carePlan->id);
    }

    /**
     * Open the view page of the stored care plan.
     *
     * @param  int  $carePlanId
     * @return void
     */
    protected function redirectToCarePlan(int $carePlanId): void
    {
        $this->redirectRoute('care-plans.show', [legalEntity(), $carePlanId], navigate: true);
    }

    /**
     * Date of the stored moment in the format shown on the page, a dash when there is none.
     *
     * @param  string|null  $moment
     * @return string
     */
    protected function formatDate(?string $moment): string
    {
        return $moment ? CarbonImmutable::parse($moment)->format(config('app.date_format')) : '-';
    }

    public function render(): View
    {
        return view('livewire.care-plan.encounter-care-plan-create');
    }
}
