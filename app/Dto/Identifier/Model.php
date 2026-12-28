<?php

declare(strict_types=1);

namespace App\Dto\Identifier;

use App\Classes\eHealth\Api\Responses\Collections\EhealthIdentifier;
use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Dto\Input\FormIdentifier;
use App\Dto\Transform\Ehealth\DefaultCodingSystem;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;

#[Map(source: EhealthIdentifier::class, if: new SourceClass(EhealthIdentifier::class))]
#[Map(source: FormIdentifier::class, if: new SourceClass(FormIdentifier::class))]
class Model
{
    #[Map(source: '[value]')]
    public string $value;

    #[Map(source: '[type]', if: new SourceClass(EhealthIdentifier::class), transform: new DefaultCodingSystem('eHealth/resources'))]
    #[Map(source: '[type]', if: new SourceClass(FormIdentifier::class), transform: [CodeableConceptModel::class, 'map'])]
    public CodeableConceptModel $type;

    /**
     * Form value mapped to this DTO.
     * The array is wrapped as FormIdentifier, since the mapper maps only objects.
     *
     * @param  array  $identifier
     * @return self
     */
    public static function map(array $identifier): self
    {
        return objectMapper()->map(new FormIdentifier($identifier), self::class);
    }
}
