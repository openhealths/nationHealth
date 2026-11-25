<?php

declare(strict_types=1);

namespace App\Dto\DeclarationRequest;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: Model::class)]
class ModelReorganization
{
    public function __construct(
        public ?string $authorizeWith,
        #[Map(target: 'parentDeclarationUuid')]
        public ?string $declarationUuid,
        public Person $person,
        public Employee $currentEmployee,
    ) {}
}
