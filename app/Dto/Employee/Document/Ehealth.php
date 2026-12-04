<?php

declare(strict_types=1);

namespace App\Dto\Employee\Document;

use App\Dto\EhealthMapping;
use App\Dto\Input\FormCollection;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Identity document in a signed employee request.
 */
#[Map(source: FormCollection::class)]
class Ehealth
{
    use EhealthMapping;

    #[Map(source: '[type]')]
    public string $type;

    #[Map(source: '[number]')]
    public string $number;

    #[Map(source: '[issuedBy]')]
    public string $issuedBy;

    #[Map(source: '[issuedAt]', transform: 'toIsoDate')]
    public string $issuedAt;

    /**
     * @return list<string>
     */
    protected function keepWhenSet(): array
    {
        return ['type', 'number', 'issued_by', 'issued_at'];
    }
}
