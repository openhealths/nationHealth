<?php

declare(strict_types=1);

namespace App\Dto\DeclarationRequest;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: Model::class)]
class Employee
{
    public function __construct(
        #[Map(target: 'employeeUuid')]
        public string $uuid,
        #[Map(target: 'divisionUuid')]
        public string $divisionUuid,
        #[Map(target: 'employeeId')]
        public int $id,
        public int $divisionId,
    ) {}
}
