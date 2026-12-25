<?php

declare(strict_types=1);

namespace App\Dto\Declaration;

use App\Models\Person\Person as PersonModel;
use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: PersonModel::class)]
class Person
{
    public function __construct(
        #[Map(if: false)]
        public readonly array $attributes,
    ) {}

    #[Map(target: '[uuid]')]
    public string $uuid {
        get => $this->attributes['id'];
    }

    #[Map(target: '[birth_date]')]
    public ?string $birthDate {
        get => $this->attributes['birth_date'] ?? null;
    }

    #[Map(target: '[verification_status]')]
    public string $verificationStatus {
        get => $this->attributes['verification_status'];
    }

    #[Map(target: '[birth_country]')]
    public ?string $birthCountry {
        get => $this->attributes['birth_country'] ?? null;
    }

    #[Map(target: '[birth_settlement]')]
    public ?string $birthSettlement {
        get => $this->attributes['birth_settlement'] ?? null;
    }

    #[Map(target: '[gender]')]
    public string $gender {
        get => $this->attributes['gender'] ?? 'MALE';
    }

    #[Map(target: '[no_tax_id]')]
    public ?bool $noTaxId {
        get => $this->attributes['no_tax_id'] ?? null;
    }

    #[Map(target: '[secret]')]
    public ?string $secret {
        get => $this->attributes['secret'] ?? null;
    }

    #[Map(target: '[emergency_contact]')]
    public ?array $emergencyContact {
        get => $this->attributes['emergency_contact'] ?? null;
    }

    public static function map(?array $person): ?self
    {
        return $person === null ? null : new self($person);
    }
}
