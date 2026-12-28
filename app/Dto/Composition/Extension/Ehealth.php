<?php

declare(strict_types=1);

namespace App\Dto\Composition\Extension;

use App\Dto\Input\FormCompositionExtension;
use App\Dto\Transform\LocalDateTime;
use App\Enums\Composition\CompositionExtension;
use InvalidArgumentException;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\IsNotNull;

/**
 * One outgoing extension contains a code and exactly one typed value.
 * The parent decides which extensions to include and skips null properties when serializing.
 */
#[Map(source: FormCompositionExtension::class)]
class Ehealth
{
    #[Map(source: '[valueCode]')]
    public string $valueCode;

    #[Map(source: '[valueUuid?]')]
    public ?string $valueUuid = null;

    #[Map(source: '[valueString?]')]
    public ?string $valueString = null;

    #[Map(source: '[valueDate?]', if: new IsNotNull(), transform: [LocalDateTime::class, 'toDate'])]
    public ?string $valueDate = null;

    #[Map(source: '[valueBoolean?]')]
    public ?bool $valueBoolean = null;

    /**
     * The enum selects the value key. The form wrapper checks the pair and gives
     * ObjectMapper the object source it needs.
     *
     * @throws InvalidArgumentException If the value type does not match the extension code.
     */
    public static function map(CompositionExtension $field, string|bool $value): static
    {
        return objectMapper()->map(new FormCompositionExtension([
            'valueCode' => $field->value,
            $field->valueKey() => $value,
        ]), static::class);
    }
}
