<?php

declare(strict_types=1);

namespace App\Dto\Composition;

use App\Classes\eHealth\Api\Responses\Collections\CompositionDetails;
use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Dto\Composition\Event\Model as EventModel;
use App\Dto\Composition\Event\ValidityPeriod;
use App\Dto\Composition\Relation\Model as RelationModel;
use App\Dto\Identifier\Model as IdentifierModel;
use App\Dto\Reference\Model as ReferenceModel;
use App\Dto\Transform\Ehealth\DefaultCodingSystem;
use App\Dto\Transform\LocalDateTime;
use App\Dto\Transform\Model\CompositionIdentifier;
use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionStatus;
use App\Enums\ResourceType;
use App\Livewire\Composition\Forms\BaseCompositionForm;
use App\Livewire\Composition\Forms\CompositionNewbornForm;
use App\Livewire\Composition\Forms\CompositionTempDisabilityForm;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Person\Person;
use App\Models\Preperson;
use Illuminate\Support\Collection;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;
use Symfony\Component\ObjectMapper\Transform\MapCollection;

/** Form values replace the draft. Search results update only fields present in the response. */
#[Map(source: CompositionDetails::class, if: new SourceClass(CompositionDetails::class), transform: [self::class, 'providedFields'])]
#[Map(source: BaseCompositionForm::class, if: new SourceClass(BaseCompositionForm::class), transform: [self::class, 'draftFields'])]
#[Map(target: Composition::class, if: new SourceClass(self::class))]
final class Model
{
    public const array IDENTIFIER_PATHS = [
        'subject' => 'subject',
        'author' => 'author',
        'custodian' => 'custodian',
        'encounter' => 'encounter',
        'episodeOfCare' => 'episodeOfCare',
        'sectionFocus' => 'section.focus',
    ];

    #[Map(source: '[identifier][value]', if: new SourceClass(CompositionDetails::class))]
    #[Map(if: new TargetClass(Composition::class))]
    public ?string $uuid = null;

    #[Map(source: '[status]', if: new SourceClass(CompositionDetails::class), transform: [self::class, 'mapStatus'])]
    #[Map(if: new TargetClass(Composition::class))]
    public CompositionStatus $status = CompositionStatus::DRAFT;

    #[Map(source: '[title?]', if: new SourceClass(CompositionDetails::class))]
    #[Map(if: new TargetClass(Composition::class))]
    public ?string $title = null;

    #[Map(source: '[date?]', if: new SourceClass(CompositionDetails::class), transform: [LocalDateTime::class, 'utcTimestamp'])]
    #[Map(if: new TargetClass(Composition::class))]
    public ?string $date = null;

    #[Map(source: '[type?]', if: new SourceClass(CompositionDetails::class), transform: new DefaultCodingSystem('COMPOSITION_TYPES'))]
    #[Map(source: 'category', if: new SourceClass(BaseCompositionForm::class), transform: [self::class, 'mapType'])]
    public ?CodeableConceptModel $type = null;

    #[Map(source: '[category?]', if: new SourceClass(CompositionDetails::class), transform: new DefaultCodingSystem('COMPOSITION_CATEGORIES'))]
    #[Map(source: 'category', if: new SourceClass(BaseCompositionForm::class), transform: [self::class, 'mapCategory'])]
    public ?CodeableConceptModel $category = null;

    #[Map(source: '[type?][coding?][0?][code?]', if: new SourceClass(CompositionDetails::class))]
    #[Map(source: 'category', if: new SourceClass(BaseCompositionForm::class), transform: [self::class, 'mapTypeCode'])]
    public ?string $typeCode = null;

    #[Map(source: '[category?][coding?][0?][code?]', if: new SourceClass(CompositionDetails::class))]
    #[Map(source: 'category', if: new SourceClass(BaseCompositionForm::class))]
    public ?string $categoryCode = null;

    #[Map(source: '[subject?]', if: new SourceClass(CompositionDetails::class), transform: new CompositionIdentifier(ResourceType::PERSON, defaultFrom: 'subject'))]
    #[Map(source: 'subjectUuid', if: new SourceClass(BaseCompositionForm::class), transform: [self::class, 'mapSubject'])]
    public ?IdentifierModel $subject = null;

    #[Map(source: '[author?]', if: new SourceClass(CompositionDetails::class), transform: new CompositionIdentifier(ResourceType::EMPLOYEE))]
    public ?IdentifierModel $author = null;

    #[Map(source: '[custodian?]', if: new SourceClass(CompositionDetails::class), transform: new CompositionIdentifier(ResourceType::LEGAL_ENTITY))]
    public ?IdentifierModel $custodian = null;

    #[Map(source: '[encounter?]', if: new SourceClass(CompositionDetails::class), transform: new CompositionIdentifier(ResourceType::ENCOUNTER))]
    #[Map(source: 'encounterUuid', if: new SourceClass(BaseCompositionForm::class), transform: [self::class, 'mapEncounter'])]
    public ?IdentifierModel $encounter = null;

    #[Map(source: '[episodeOfCare?]', if: new SourceClass(CompositionDetails::class), transform: new CompositionIdentifier(ResourceType::EPISODE_OF_CARE, defaultFrom: 'episodeOfCare'))]
    public ?IdentifierModel $episodeOfCare = null;

    #[Map(source: '[section?][focus?]', if: new SourceClass(CompositionDetails::class), transform: new CompositionIdentifier(ResourceType::PERSON))]
    #[Map(source: 'sectionFocusUuid', if: new SourceClass(BaseCompositionForm::class), transform: [self::class, 'mapFocus'])]
    public ?IdentifierModel $sectionFocus = null;

    /** @var list<RelationModel> */
    #[Map(source: '[relatesTo?]', if: new SourceClass(CompositionDetails::class), transform: ['collect', new MapCollection(targetClass: RelationModel::class)])]
    #[Map(source: 'relatesToTargetUuid', if: new SourceClass(CompositionTempDisabilityForm::class), transform: [self::class, 'draftRelations'])]
    public array $relatesTo = [];

    /** @var list<EventModel> */
    #[Map(source: '[event?]', if: new SourceClass(CompositionDetails::class), transform: ['collect', new MapCollection(targetClass: EventModel::class)])]
    #[Map(source: 'newbornBirthDate', if: new SourceClass(CompositionNewbornForm::class), transform: [self::class, 'newbornEvent'])]
    #[Map(source: 'eventPeriodStart', if: new SourceClass(CompositionTempDisabilityForm::class), transform: [self::class, 'disabilityEvent'])]
    public array $event = [];

    #[Map(source: '[extension?]', if: new SourceClass(CompositionDetails::class), transform: [self::class, 'mapInformWith'])]
    #[Map(source: 'informWithUuid', if: new SourceClass(BaseCompositionForm::class), transform: [self::class, 'optionalString'])]
    #[Map(if: new TargetClass(Composition::class))]
    public ?string $informWithUuid = null;

    #[Map(source: '[extension?][ERLN_DISABILITY_TICKET?][valueString?]', if: new SourceClass(CompositionDetails::class))]
    #[Map(if: new TargetClass(Composition::class))]
    public ?string $erlnDisabilityTicket = null;

    #[Map(source: '[extension?][NEWBORN_BIRTH_DATE?][valueDate?]', if: new SourceClass(CompositionDetails::class))]
    #[Map(source: 'newbornBirthDate', if: new SourceClass(CompositionNewbornForm::class), transform: [LocalDateTime::class, 'toDate'])]
    #[Map(if: new TargetClass(Composition::class))]
    public ?string $newbornBirthDate = null;

    #[Map(source: '[extension?][NEWBORN_SEX?][valueString?]', if: new SourceClass(CompositionDetails::class))]
    #[Map(source: 'newbornSex', if: new SourceClass(CompositionNewbornForm::class))]
    #[Map(if: new TargetClass(Composition::class))]
    public ?string $newbornSex = null;

    #[Map(source: '[extension?][IS_ACCIDENT?][valueBoolean?]', if: new SourceClass(CompositionDetails::class))]
    #[Map(source: 'isAccident', if: new SourceClass(CompositionTempDisabilityForm::class))]
    #[Map(if: new TargetClass(Composition::class))]
    public ?bool $isAccident = null;

    #[Map(source: '[extension?][IS_INTOXICATED?][valueBoolean?]', if: new SourceClass(CompositionDetails::class))]
    #[Map(source: 'isIntoxicated', if: new SourceClass(CompositionTempDisabilityForm::class))]
    #[Map(if: new TargetClass(Composition::class))]
    public ?bool $isIntoxicated = null;

    #[Map(source: '[extension?][IS_FOREIGN_TREATMENT?][valueBoolean?]', if: new SourceClass(CompositionDetails::class))]
    #[Map(source: 'isForeignTreatment', if: new SourceClass(CompositionTempDisabilityForm::class))]
    #[Map(if: new TargetClass(Composition::class))]
    public ?bool $isForeignTreatment = null;

    #[Map(source: '[extension?][IS_FORCE_RENEW?][valueBoolean?]', if: new SourceClass(CompositionDetails::class))]
    #[Map(source: 'isForceRenew', if: new SourceClass(CompositionTempDisabilityForm::class))]
    #[Map(if: new TargetClass(Composition::class))]
    public ?bool $isForceRenew = null;

    #[Map(source: '[extension?][TREATMENT_VIOLATION?][valueString?]', if: new SourceClass(CompositionDetails::class))]
    #[Map(source: 'treatmentViolation', if: new SourceClass(CompositionTempDisabilityForm::class), transform: [self::class, 'optionalString'])]
    #[Map(if: new TargetClass(Composition::class))]
    public ?string $treatmentViolation = null;

    #[Map(source: '[extension?][TREATMENT_VIOLATION_DATE?][valueDate?]', if: new SourceClass(CompositionDetails::class))]
    #[Map(source: 'treatmentViolationDate', if: new SourceClass(CompositionTempDisabilityForm::class), transform: [self::class, 'violationDate'])]
    #[Map(if: new TargetClass(Composition::class))]
    public ?string $treatmentViolationDate = null;

    #[Map(if: false)]
    public private(set) ?string $prepersonUuid = null;

    /** @var array<string, true> */
    #[Map(if: false)]
    public private(set) array $provided = [];

    /** Search can omit the subject and a detail response can omit the requested episode. */
    public function __construct(Person|Preperson|null $patient = null, ?string $episodeUuid = null)
    {
        if ($patient) {
            $this->prepersonUuid = $patient instanceof Preperson ? $patient->uuid : null;
            $this->subject = ReferenceModel::patient($patient->uuid, $patient instanceof Preperson)->identifier;
        }
        if ($episodeUuid) {
            $this->episodeOfCare = ReferenceModel::episodeOfCare($episodeUuid)->identifier;
        }
    }

    /** Draft identities come from the verified encounter and organization, outside the editable form. */
    public static function forDraft(string $authorUuid, string $episodeUuid, string $legalEntityUuid): self
    {
        $draft = new self(episodeUuid: $episodeUuid);
        $draft->author = ReferenceModel::employee($authorUuid)->identifier;
        $draft->custodian = ReferenceModel::legalEntity($legalEntityUuid)->identifier;

        return $draft;
    }

    /**
     * A draft replaces all clinical fields, including cleared selections.
     */
    public static function draftFields(self $draft): self
    {
        $draft->provided = [
            'type.coding' => true,
            'category.coding' => true,
            'event' => true,
            'extension' => true,
            'relatesTo' => true,
        ];
        foreach (self::IDENTIFIER_PATHS as $path) {
            $draft->provided["$path.type.coding"] = true;
            $draft->provided["$path.type.text"] = true;
        }

        return $draft;
    }

    /**
     * An explicit null or empty list must remain distinguishable from an omitted search field.
     */
    public static function providedFields(self $data, CompositionDetails $details): self
    {
        $data->provided = array_fill_keys(array_keys($details->all()), true);
        if ($details->has('section') && ($details->get('section') === null || array_key_exists('focus', $details->get('section')))) {
            $data->provided['section.focus'] = true;
        }
        $concepts = ['type', 'category'];
        foreach (self::IDENTIFIER_PATHS as $path) {
            $concepts[] = "$path.type";
        }
        foreach ($concepts as $field) {
            $concept = data_get($details, $field);
            foreach (['coding', 'text'] as $key) {
                if ($concept?->has($key)) {
                    $data->provided["$field.$key"] = true;
                }
            }
        }

        return $data;
    }

    public static function mapInformWith(?Collection $extensions): ?string
    {
        $extension = $extensions?->get('INFORM_WITH') ?? $extensions?->get('AUTHORIZE_WITH');

        return $extension?->get('valueUuid');
    }

    public static function mapStatus(string|CompositionStatus $status): CompositionStatus
    {
        return $status instanceof CompositionStatus ? $status : CompositionStatus::fromEHealth($status);
    }

    /**
     * Drafts derive the conclusion type from the selected category.
     */
    public static function mapTypeCode(string $category): string
    {
        return CompositionCategory::from($category)->type()->value;
    }

    public static function mapType(string $category): CodeableConceptModel
    {
        return CodeableConceptModel::map(['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => self::mapTypeCode($category)]]]);
    }

    public static function mapCategory(string $code): CodeableConceptModel
    {
        return CodeableConceptModel::map(['coding' => [['system' => CompositionCategory::DICTIONARY, 'code' => $code]]]);
    }

    public static function mapSubject(string $uuid, BaseCompositionForm $form): IdentifierModel
    {
        return ReferenceModel::patient($uuid, $form->isUnidentified)->identifier;
    }

    public static function mapEncounter(string $uuid): IdentifierModel
    {
        return ReferenceModel::encounter($uuid)->identifier;
    }

    public static function mapFocus(string $uuid, BaseCompositionForm $form): IdentifierModel
    {
        return ReferenceModel::patient($uuid, $form->isFocusUnidentified())->identifier;
    }

    /** @return list<RelationModel> */
    public static function draftRelations(?string $uuid, CompositionTempDisabilityForm $form): array
    {
        return $uuid ? [objectMapper()->map($form, RelationModel::class)] : [];
    }

    /** @return list<EventModel> */
    public static function newbornEvent(string $birthDate): array
    {
        return [EventModel::map(ValidityPeriod::event($birthDate))];
    }

    /** @return list<EventModel> */
    public static function disabilityEvent(string $start, CompositionTempDisabilityForm $form): array
    {
        return [EventModel::map(ValidityPeriod::event($start, $form->eventPeriodEnd))];
    }

    public static function optionalString(?string $value): ?string
    {
        return filled($value) ? $value : null;
    }

    public static function violationDate(?string $date, CompositionTempDisabilityForm $form): ?string
    {
        return filled($form->treatmentViolation) && $date ? LocalDateTime::toDate($date) : null;
    }
}
