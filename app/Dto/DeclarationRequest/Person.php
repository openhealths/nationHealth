<?php

declare(strict_types=1);

namespace App\Dto\DeclarationRequest;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: Model::class)]
class Person
{
    public function __construct(
        #[Map(target: 'personUuid')]
        public string $uuid,
        #[Map(target: 'personId')]
        public int $id,
    ) {}
}
