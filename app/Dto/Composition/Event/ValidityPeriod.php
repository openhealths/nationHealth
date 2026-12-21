<?php

declare(strict_types=1);

namespace App\Dto\Composition\Event;

use App\Dto\Transform\LocalDateTime;

class ValidityPeriod
{
    public const array CODE = ['system' => 'COMPOSITION_EVENTS', 'code' => 'COMPOSITION_VALIDITY_PERIOD'];

    /** @return array{code: array{coding: list<array{system: string, code: string}>}, period: array{start: string, end: ?string}} */
    public static function event(string $start, ?string $end = null): array
    {
        return [
            'code' => ['coding' => [self::CODE]],
            'period' => self::fromDates($start, $end),
        ];
    }

    /** @return array{start: string, end: ?string} */
    private static function fromDates(string $start, ?string $end): array
    {
        return [
            'start' => LocalDateTime::toDate($start) . 'T00:00:01Z',
            'end' => $end === null ? null : LocalDateTime::toDate($end) . 'T20:59:59Z',
        ];
    }
}
