<?php

declare(strict_types=1);

use App\Classes\eHealth\Services\SchemaService;
use App\Contracts\SignatureProvider;
use App\Models\LegalEntity;
use App\Providers\AppServiceProvider;
use App\Services\Dictionary\DictionaryManager;
use Carbon\CarbonImmutable;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;

if (!function_exists('removeEmptyKeys')) {
    /**
     * Remove null, empty strings, numeric zeros and empty arrays, recursively. False and the string "0" are values
     * the user gave, such as a serial number "0", so they stay.
     *
     * @param  array  $array
     * @return array
     */
    function removeEmptyKeys(array $array): array
    {
        foreach ($array as $key => $value) {
            if (is_array($value)) {
                $array[$key] = removeEmptyKeys($value);
                if (empty($array[$key])) {
                    unset($array[$key]);
                }
            } elseif ((empty($value) && $value !== false && $value !== '0') || $value === '') {
                unset($array[$key]);
            }
        }

        return $array;
    }
}

if (!function_exists('convertToLocalTimezone')) {
    function convertToLocalTimezone(string $dateString): string
    {
        if (empty($dateString)) {
            return '';
        }

        return CarbonImmutable::parse($dateString, 'UTC')->setTimezone(config('app.timezone'))->toDateTimeString();
    }
}

if (!function_exists('convertToYmd')) {
    function convertToYmd(string $dateString): string
    {
        if (empty($dateString)) {
            return '';
        }

        return CarbonImmutable::parse($dateString)->format('Y-m-d');
    }
}

if (!function_exists('convertToISO8601')) {
    function convertToISO8601(?string $dateString): string
    {
        if (empty($dateString)) {
            return '';
        }

        return CarbonImmutable::parse($dateString)->avoidMutation()
            ->rawFormat('Y-m-d\T' . CarbonImmutable::getTimeFormatByPrecision('second') . '\Z');
    }
}

if (!function_exists('convertToEHealthISO8601')) {
    function convertToEHealthISO8601(?string $dateString): string
    {
        if (empty($dateString)) {
            return '';
        }

        return CarbonImmutable::parse($dateString, config('app.timezone'))->utc()->toIso8601ZuluString();
    }
}

if (!function_exists('convertToAppDateFormat')) {
    function convertToAppDateFormat(?string $dateString): string
    {
        if (empty($dateString)) {
            return '';
        }

        return CarbonImmutable::parse($dateString)->format(config('app.date_format'));
    }
}

if (!function_exists('toIsoDate')) {
    /**
     * Normalize Carbon / app date strings / ISO dates to Y-m-d for API payloads and comparisons.
     */
    function toIsoDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $string = trim((string) $value);

        if ($string === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $string) === 1) {
            return $string;
        }

        try {
            return CarbonImmutable::parse($string)->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }
}

if (!function_exists('formatDisplayDate')) {
    /**
     * Formats a model/API date for read-only views (handles Carbon, strings, null).
     */
    function formatDisplayDate(mixed $value, ?string $format = null): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $format ??= config('app.date_format');

        if ($value instanceof DateTimeInterface) {
            return $value->format($format);
        }

        if (is_string($value)) {
            return CarbonImmutable::parse($value)->format($format);
        }

        return '';
    }
}

if (!function_exists('formatDisplayDateTime')) {
    /**
     * Formats a datetime value for read-only views (handles Carbon, ISO strings, null).
     */
    function formatDisplayDateTime(mixed $value, string $format = 'd.m.Y H:i'): string
    {
        return formatDisplayDate($value, $format);
    }
}

if (!function_exists('frontendDateFormat')) {
    function frontendDateFormat(): string
    {
        return config('ehealth.frontend_date_format')[config('app.date_format')] ?? 'dd.mm.yyyy';
    }
}

if (!function_exists('schemaService')) {
    function schemaService(): SchemaService
    {
        return app(SchemaService::class);
    }
}

if (!function_exists('dictionary')) {
    function dictionary(): DictionaryManager
    {
        return app(DictionaryManager::class);
    }
}

if (!function_exists('objectMapper')) {
    /**
     * Use for DTOs whose mapped source properties are expected to exist.
     * A misspelled object property in #[Map] raises an exception.
     *
     * @return ObjectMapperInterface
     */
    function objectMapper(): ObjectMapperInterface
    {
        return app(ObjectMapperInterface::class);
    }
}

if (!function_exists('propertyObjectMapper')) {
    /**
     * Use when a mapped object property can be absent from the source.
     * The accessor reads a missing property as null, so the mapping must accept that value.
     *
     * @return ObjectMapperInterface
     */
    function propertyObjectMapper(): ObjectMapperInterface
    {
        return app(AppServiceProvider::PROPERTY_OBJECT_MAPPER);
    }
}

if (!function_exists('legalEntity')) {
    function legalEntity(): ?LegalEntity
    {
        // The app('legalEntity') shouldn't be called without condition.
        // We must check if the LegalEntity already has in container.
        // It works, if policy access already has been called and binded to 'legalEntity'.
        if (app()->bound('legalEntity')) {
            return app('legalEntity');
        }

        // If LegalEntity hasn't binded to the container (like 'legal_entity.new.create' route),
        // return null, to avoid an error.
        return null;
    }
}

if (!function_exists('signatureService')) {
    /**
     * The configured qualified electronic signature provider.
     *
     * @return SignatureProvider
     */
    function signatureService(): SignatureProvider
    {
        return app(SignatureProvider::class);
    }
}

if (!function_exists('realtimeUpdatesEnabled')) {
    function realtimeUpdatesEnabled(): bool
    {
        if (config('broadcasting.default') !== 'reverb') {
            return false;
        }

        $connection = config('broadcasting.connections.reverb');

        return filled($connection['app_id'] ?? null)
            && filled($connection['key'] ?? null)
            && filled($connection['secret'] ?? null)
            && filled($connection['options']['host'] ?? null);
    }
}

if (!function_exists('activeGuards')) {
    /**
     * Guards whose roles and permissions are managed by the application:
     * return only available guard from config/auth.php except those listed in auth.scope_sync_excluded_guards.
     *
     * @return list<string>
     */
    function activeGuards(): array
    {
        return array_values(array_diff(
            array_keys((array) config('auth.guards', [])),
            (array) config('auth.scope_sync_excluded_guards', []),
        ));
    }
}
