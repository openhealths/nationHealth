<?php

declare(strict_types=1);

namespace App\Dto;

/**
 * Class EmailDTO
 *
 * The EmailDTO class is a Data Transfer Object used for encapsulating email-related data.
 * It contains properties for the sender's email and phone number, providing a structured
 * way to pass this data within the application.
 *
 * @package App\DTO
 */
class EmailDTO
{
    public function __construct(
        public string $email,
        public string $phone,
    ) {}
}
