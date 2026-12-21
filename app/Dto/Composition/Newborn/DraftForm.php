<?php

declare(strict_types=1);

namespace App\Dto\Composition\Newborn;

use App\Dto\Composition\DraftForm as DraftFields;
use App\Dto\Transform\LocalDateTime;
use App\Models\MedicalEvents\Sql\Composition;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\IsNotNull;

#[Map(source: Composition::class)]
final class DraftForm
{
    use DraftFields;

    #[Map(source: '[newbornBirthDate]', if: new IsNotNull(), transform: [LocalDateTime::class, 'toFormDate'])]
    public string $newbornBirthDate = '';

    public string $newbornSex = '';
}
