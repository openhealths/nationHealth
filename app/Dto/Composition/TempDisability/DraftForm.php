<?php

declare(strict_types=1);

namespace App\Dto\Composition\TempDisability;

use App\Dto\Composition\DraftForm as DraftFields;
use App\Models\MedicalEvents\Sql\Composition;
use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(source: Composition::class)]
final class DraftForm extends Details
{
    use DraftFields;

    #[Map(source: '[relatedIdentifiers][0?][value?]')]
    public ?string $relatesToTargetUuid = null;

    #[Map(source: '[relatedIdentifiers][0?][pivot?][code?]')]
    public ?string $relatesToCode = null;
}
