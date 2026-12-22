<?php

declare(strict_types=1);

namespace App\Livewire\Person\Records;

use App\Models\LegalEntity;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Traits\FormTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

abstract class BasePatientComponent extends Component
{
    use FormTrait;

    /**
     * Person ID (set when the patient is a person).
     *
     * @var int|null
     */
    #[Locked]
    public ?int $personId = null;

    /**
     * Preperson ID (set when the patient is a preperson).
     *
     * @var int|null
     */
    #[Locked]
    public ?int $prepersonId = null;

    /**
     * Request-scoped memoized patient model.
     *
     * @var Person|Preperson|null
     */
    private Person|Preperson|null $patientModel = null;

    /**
     * Patient full name.
     *
     * @var string
     */
    public string $patientFullName;

    /**
     * Whether the list is showing eHealth API search results instead of the local records.
     *
     * @var bool
     */
    #[Locked]
    #[Url(as: 'search', except: false)]
    public bool $isEHealthSearch = false;

    /**
     * Patient declaration number.
     *
     * @var string|null
     */
    public ?string $declarationNumber = null;

    /**
     * Patient UUID.
     *
     * @var string
     */
    #[Locked]
    public string $uuid;

    public function mount(LegalEntity $legalEntity, ?Person $person = null, ?Preperson $preperson = null): void
    {
        if ($preperson !== null) {
            $this->prepersonId = $preperson->id;
        } elseif ($person !== null) {
            $this->personId = $person->id;
        }

        $this->loadPatientData();
        $this->initializeComponent();
    }

    /**
     * Resolve the patient model (person or preperson) for the current context.
     *
     * @return Person|Preperson
     */
    protected function patient(): Person|Preperson
    {
        return $this->patientModel ??= ($this->prepersonId !== null
            ? Preperson::findOrFail($this->prepersonId)
            : Person::findOrFail($this->personId));
    }

    /**
     * Whether the user can create medical events for this patient. For a preperson they are created only by the roles
     * that create and update prepersons, and only while the preperson is active.
     *
     * @return bool
     */
    #[Computed]
    public function canCreateMedicalEvents(): bool
    {
        return $this->prepersonId === null || Auth::user()->can('createMedicalEvents', $this->patient());
    }

    /**
     * Whether the user can create the given medical record for this patient.
     *
     * @param  class-string<Model>  $modelClass
     * @return bool
     */
    public function canCreateMedicalEvent(string $modelClass): bool
    {
        return $this->canCreateMedicalEvents && Auth::user()->can('create', $modelClass);
    }

    /**
     * Resolve a human-readable dictionary label for a coding within a record.
     * Supports both a CodeableConcept (reads the first entry of `coding[]`) and a bare Coding located directly at the given path.
     * A code is worded as it was when the record was created, including a code withdrawn since then.
     *
     * @param  array|null  $record  The record holding the coding (e.g. an observation or encounter).
     * @param  string  $path  Dot path to the codeable concept or coding (e.g. 'method', 'code', 'categories.0', 'class').
     * @param  array|null  $parentRecord  The record $record is a part of, such as a specimen for its container; its creation moment gives the wording
     * @return string
     */
    #[Computed]
    public function dictionaryLabel(?array $record, string $path, ?array $parentRecord = null): string
    {
        if (empty($record)) {
            return '-';
        }

        $coding = data_get($record, $path . '.coding.0') ?: data_get($record, $path);
        $system = data_get($coding, 'system');
        $code = data_get($coding, 'code');

        if ($system === null || $code === null) {
            return '-';
        }

        // A record found in eHealth carries inserted_at and a stored one ehealth_inserted_at, while a draft has neither
        // and reads the current wording
        $datedRecord = $parentRecord ?? $record;
        $description = dictionary()->basics()->descriptionAt(
            $system,
            $code,
            data_get($datedRecord, 'insertedAt') ?? data_get($datedRecord, 'ehealthInsertedAt'),
        );

        // Dictionaries kept apart from the basic ones, such as ICD-10-AM from its table or the nested ICF codes, are
        // named by the page. Codes are read by key rather than by a dot path, since ICD-10 codes contain dots.
        return $description ?? ($this->dictionaries[$system][$code] ?? '-');
    }

    /**
     * Get all needed data from DB about patient.
     *
     * @return void
     */
    protected function loadPatientData(): void
    {
        if ($this->prepersonId !== null) {
            $preperson = $this->patient();

            $this->patientFullName = $preperson->fullName;
            $this->uuid = $preperson->uuid;

            return;
        }

        // Memoized the same way the preperson branch above does it, so that a component needing the patient
        // itself does not read the row a second time
        $patient = $this->patientModel = Person::whereId($this->personId)
            ->with([
                'names',
                'declarations' => fn(HasMany $declaration) => $declaration->active()->latest()->take(1),
            ])
            ->firstOrFail();

        $this->patientFullName = $patient->fullName;
        $this->uuid = $patient->uuid;
        $this->declarationNumber = $patient->declarations->first()?->declarationNumber ?? null;
    }

    /**
     * A method that can be overridden in child classes for additional initialization.
     *
     * @return void
     */
    protected function initializeComponent(): void {}
}
