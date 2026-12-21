<?php

declare(strict_types=1);

namespace App\Dto\Composition;

use Symfony\Component\ObjectMapper\Attribute\Map;

trait DraftForm
{
    public string $subjectUuid = '';

    public string $sectionFocusUuid = '';

    #[Map(source: '[prepersonId]', transform: [self::class, 'unidentified'])]
    public bool $isUnidentified;

    public static function unidentified(?int $id): bool
    {
        return $id !== null;
    }
}
