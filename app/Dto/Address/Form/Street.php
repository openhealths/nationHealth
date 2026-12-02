<?php

declare(strict_types=1);

namespace App\Dto\Address\Form;

use App\Classes\eHealth\Api\Responses\Collections\Addresses\StreetDetails;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;

#[Map(source: StreetDetails::class)]
class Street
{
    #[Map(source: '[id]', if: new SourceClass(StreetDetails::class))]
    #[Map(target: '[id]', if: new SourceClass(self::class))]
    public string $id;

    #[Map(source: '[name]', if: new SourceClass(StreetDetails::class), transform: [self::class, 'streetName'])]
    #[Map(target: '[name]', if: new SourceClass(self::class))]
    public string $name;

    #[Map(source: '[type]', if: new SourceClass(StreetDetails::class), transform: [self::class, 'streetType'])]
    #[Map(target: '[streetType]', if: new SourceClass(self::class))]
    public ?string $streetType = null;

    public static function streetName(?string $name, StreetDetails $street): string
    {
        return trim($name ?? '') !== '' ? $name : $street->get('street_name');
    }

    /**
     * The OpenAPI example uses the abbreviation "вул" for the dictionary code STREET.
     * @see https://docs.ehealth.gov.ua/general-mis/tag/public-medical-service-provider-integration-layer/GET/api/uaddresses/streets
     *
     * @param  string|null  $type
     * @param  StreetDetails  $street
     * @return string|null
     */
    public static function streetType(?string $type, StreetDetails $street): ?string
    {
        $type = trim($type ?? '');

        if ($type === '') {
            $type = trim($street->get('street_type') ?? '');
        }

        return match (mb_strtolower(rtrim($type, '.'))) {
            '' => null,
            'вул' => 'STREET',
            default => $type,
        };
    }
}
