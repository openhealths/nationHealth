<?php

declare(strict_types=1);

namespace App\Dto\Composition\Integration;

use App\Classes\eHealth\Api\Responses\Collections\CompositionIntegrationDetails;
use App\Classes\eHealth\Api\Responses\Collections\CompositionIntegrationGetMany;
use App\Models\MedicalEvents\Sql\CompositionIntegration;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

#[Map(source: CompositionIntegrationDetails::class, target: CompositionIntegration::class)]
class Model
{
    #[Map(source: '[component]', if: new SourceClass(CompositionIntegrationDetails::class))]
    #[Map(if: new TargetClass(CompositionIntegration::class))]
    public string $component;

    #[Map(source: '[type]', if: new SourceClass(CompositionIntegrationDetails::class))]
    #[Map(if: new TargetClass(CompositionIntegration::class))]
    public string $type;

    #[Map(source: '[integrationStatus?]', if: new SourceClass(CompositionIntegrationDetails::class))]
    #[Map(if: new TargetClass(CompositionIntegration::class))]
    public ?string $integrationStatus = null;

    #[Map(source: '[taskStatus?]', if: new SourceClass(CompositionIntegrationDetails::class))]
    #[Map(if: new TargetClass(CompositionIntegration::class))]
    public ?string $taskStatus = null;

    #[Map(source: '[details?][SL_NUM?]', if: new SourceClass(CompositionIntegrationDetails::class), transform: [self::class, 'mapRecordNumber'])]
    #[Map(if: new TargetClass(CompositionIntegration::class))]
    public ?string $recordNumber = null;

    #[Map(source: '[statusMessage?]', if: new SourceClass(CompositionIntegrationDetails::class))]
    #[Map(if: new TargetClass(CompositionIntegration::class))]
    public ?string $statusMessage = null;

    #[Map(source: '[statusCode?]', if: new SourceClass(CompositionIntegrationDetails::class), transform: [self::class, 'mapRecordNumber'])]
    #[Map(if: new TargetClass(CompositionIntegration::class))]
    public ?string $statusCode = null;

    #[Map(source: '[details?]', if: new SourceClass(CompositionIntegrationDetails::class))]
    #[Map(if: new TargetClass(CompositionIntegration::class))]
    public ?array $details = null;

    #[Map(source: '[updatedAt?]', if: new SourceClass(CompositionIntegrationDetails::class))]
    #[Map(if: new TargetClass(CompositionIntegration::class))]
    public ?string $ehealthUpdatedAt = null;

    /**
     * Manual refresh and recovery share this mapping for the standalone integration list.
     * Recovery needs the DTOs to check whether the ERLN result is fresh before saving.
     *
     * Use all() because map() would rebuild CompositionIntegrationGetMany with DTOs
     * its constructor rejects.
     *
     * @return list<static>
     */
    public static function mapMany(CompositionIntegrationGetMany $items): array
    {
        return array_map(static fn(CompositionIntegrationDetails $item): static => objectMapper()->map($item, static::class), $items->all());
    }

    public static function mapRecordNumber(string|int|null $number): ?string
    {
        return $number === null ? null : (string) $number;
    }
}
