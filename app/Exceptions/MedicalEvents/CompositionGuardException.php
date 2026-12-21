<?php

declare(strict_types=1);

namespace App\Exceptions\MedicalEvents;

use RuntimeException;

/**
 * A clinical or workflow rule prevents the requested operation.
 * The translated message can be shown directly to the user.
 */
class CompositionGuardException extends RuntimeException {}
