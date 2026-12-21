<?php

declare(strict_types=1);

namespace App\Enums\Composition;

use App\Traits\EnumUtils;

/**
 * Composition (МВН / МВТН) status.
 *
 * Codes are upper-case, matching the live COMPOSITION_STATUS dictionary. Note that the
 * SwaggerHub search filter spells the error state `ENTERED-IN-ERROR` with hyphens while
 * every other source uses underscores; {@see fromEHealth()} accepts both.
 *
 * @see https://e-health-ua.atlassian.net/wiki/spaces/ESOZ/pages/18024529953
 */
enum CompositionStatus: string
{
    use EnumUtils;

    // A local draft has no eHealth identifier and cannot be signed yet.
    case DRAFT = 'DRAFT';

    /** Чернетка — created but not yet signed. */
    case PRELIMINARY = 'PRELIMINARY';

    /** Підписаний — signed with the author's electronic signature. */
    case FINAL = 'FINAL';

    /** Виправлений — superseded by a later conclusion in the same chain. */
    case AMENDED = 'AMENDED';

    /** Введений помилково. */
    case ENTERED_IN_ERROR = 'ENTERED_IN_ERROR';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => __('compositions.status.draft'),
            self::PRELIMINARY => __('compositions.status.preliminary'),
            self::FINAL => __('compositions.status.final'),
            self::AMENDED => __('compositions.status.amended'),
            self::ENTERED_IN_ERROR => __('compositions.status.entered_in_error'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::FINAL => 'badge-green',
            self::AMENDED => 'badge-yellow',
            self::DRAFT, self::PRELIMINARY => 'badge-dark',
            self::ENTERED_IN_ERROR => 'badge-red',
        };
    }

    /**
     * Accept both spellings of the error status. DRAFT exists only locally and must
     * never be accepted as an eHealth response status.
     */
    public static function fromEHealth(?string $status): ?self
    {
        if ($status === null || $status === '') {
            return null;
        }

        $status = self::tryFrom(str_replace('-', '_', strtoupper($status)));

        return $status === self::DRAFT ? null : $status;
    }

    /**
     * @return list<string> Canonical eHealth codes, excluding unsent local drafts.
     */
    public static function remoteValues(): array
    {
        return array_values(array_diff(self::values(), [self::DRAFT->value]));
    }

    /**
     * A refresh can skip intermediate states, but a delayed response cannot reopen a signed or closed record.
     */
    public function canSyncTo(self $next): bool
    {
        return match ($this) {
            self::DRAFT, self::PRELIMINARY => $next !== self::DRAFT,
            self::FINAL => in_array($next, [self::FINAL, self::AMENDED, self::ENTERED_IN_ERROR], true),
            self::AMENDED, self::ENTERED_IN_ERROR => $next === $this,
        };
    }

    /**
     * Only a preliminary conclusion already created in eHealth can be signed (TV 3.8.1.7, 3.8.2.9).
     */
    public function isSignable(): bool
    {
        return $this === self::PRELIMINARY;
    }

    /**
     * Only a signed conclusion may be marked as entered in error (TV 3.8.1.10.1, 3.8.2.15.1).
     */
    public function isCancellable(): bool
    {
        return $this === self::FINAL;
    }
}
