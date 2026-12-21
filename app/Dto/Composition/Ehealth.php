<?php

declare(strict_types=1);

namespace App\Dto\Composition;

use App\Dto\CodeableConcept\Ehealth as Concept;
use App\Dto\Composition\Extension\Ehealth as ExtensionEhealth;
use App\Dto\Identifier\Ehealth as Identifier;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionExtension;
use App\Livewire\Composition\Forms\BaseCompositionForm;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

abstract class Ehealth
{
    public Concept $type;

    #[Map(source: 'category', transform: [self::class, 'category'])]
    public Concept $category;

    #[Map(source: 'subjectUuid', transform: [self::class, 'subject'])]
    public Identifier $subject;

    /** @var array{focus: Identifier} */
    #[Map(source: 'sectionFocusUuid', transform: [self::class, 'section'])]
    public array $section;

    #[Map(source: 'encounterUuid', transform: [self::class, 'mapEncounter'])]
    public Identifier $encounter;

    public Identifier $author;

    public function __construct(?string $authorUuid = null)
    {
        $this->type = self::concept('COMPOSITION_TYPES', static::TYPE->value);
        if ($authorUuid !== null) {
            $this->author = ReferenceEhealth::employee($authorUuid)->identifier;
        }
    }

    public static function category(string $category): Concept
    {
        return self::concept(CompositionCategory::DICTIONARY, $category);
    }

    public static function subject(string $uuid, BaseCompositionForm $form): Identifier
    {
        return ReferenceEhealth::patient($uuid, $form->isUnidentified)->identifier;
    }

    public static function mapEncounter(string $uuid): Identifier
    {
        return ReferenceEhealth::encounter($uuid)->identifier;
    }

    public static function section(string $uuid, BaseCompositionForm $form): array
    {
        return ['focus' => ReferenceEhealth::patient($uuid, $form->isFocusUnidentified())->identifier];
    }

    /** Compositions use camelCase and retain the explicit null end in the newborn period. */
    public function toArray(): array
    {
        return (new Serializer([new ObjectNormalizer()]))->normalize($this, context: [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ]);
    }

    protected static function concept(string $system, string $code): Concept
    {
        return Concept::map(['coding' => [compact('system', 'code')]]);
    }

    /** @return list<ExtensionEhealth> */
    protected static function informWith(?string $uuid): array
    {
        return $uuid ? [ExtensionEhealth::map(CompositionExtension::INFORM_WITH, $uuid)] : [];
    }
}
