<?php

declare(strict_types=1);

namespace App\Dto\CodeableConcept;

use App\Classes\eHealth\Api\Responses\Collections\EhealthCodeableConcept;
use App\Dto\Coding\Model as CodingModel;
use App\Dto\Input\FormCodeableConcept;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Transform\MapCollection;

/**
 * Codeable concept from the form or a validated eHealth response mapped to database attributes.
 */
#[Map(source: EhealthCodeableConcept::class)]
#[Map(source: FormCodeableConcept::class)]
class Model
{
    /** @var list<CodingModel> */
    #[Map(source: '[coding]', transform: new MapCollection(targetClass: CodingModel::class))]
    public array $coding = [];

    #[Map(source: '[text]')]
    public ?string $text = null;

    /**
     * Form value mapped to this DTO, null when no value is selected and the form keeps an empty coding structure.
     * The array is wrapped as FormCodeableConcept, since the mapper maps only objects.
     * A nested response needs no transform: the mapper maps it by the class of the property it is mapped to.
     *
     * @param  array|null  $codeableConcept
     * @return self|null
     */
    public static function map(?array $codeableConcept): ?self
    {
        return empty($codeableConcept['coding'][0]['code'])
            ? null
            : objectMapper()->map(new FormCodeableConcept($codeableConcept), self::class);
    }

    /**
     * Codeable concept as database attributes.
     *
     * @return array{coding: list<array{system: string, code: string}>, text: string|null}
     */
    public function toArray(): array
    {
        return [
            'coding' => array_map(static fn (CodingModel $coding): array => $coding->toArray(), $this->coding),
            'text' => $this->text
        ];
    }
}
