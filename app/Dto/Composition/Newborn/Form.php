<?php

declare(strict_types=1);

namespace App\Dto\Composition\Newborn;

use App\Enums\Person\Gender;
use App\Models\Preperson;
use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(source: Preperson::class)]
class Form
{
    #[Map(source: '[uuid]')]
    public string $subjectUuid;

    #[Map(source: '[birthDate]', transform: [self::class, 'mapBirthDate'])]
    public string $newbornBirthDate;

    #[Map(source: '[gender]', transform: [self::class, 'mapGender'])]
    public string $newbornSex;

    public static function mapBirthDate(?string $date): string
    {
        return $date ?? '';
    }

    public static function mapGender(?Gender $gender): string
    {
        return $gender?->value ?? '';
    }
}
