<?php

declare(strict_types=1);

namespace App\Enums\Composition;

use App\Traits\EnumUtils;

/**
 * The status of an asynchronous eHealth request is separate from the conclusion's status.
 *
 * @see https://app.swaggerhub.com/apis/ehealthua/compositions/2.39.2
 */
enum CompositionJobStatus: string
{
    use EnumUtils;

    case PENDING = 'PENDING';
    case DONE = 'DONE';
    case FAILED = 'FAILED';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => __('compositions.async.status.pending'),
            self::DONE => __('compositions.async.status.done'),
            self::FAILED => __('compositions.async.status.failed'),
        };
    }
}
