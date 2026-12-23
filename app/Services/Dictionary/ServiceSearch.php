<?php

declare(strict_types=1);

namespace App\Services\Dictionary;

/**
 * Search of the service dictionary for referral pickers.
 */
final class ServiceSearch
{
    /**
     * Active services and service groups allowed in referrals that contain every searched word in the code or the name.
     *
     * @param  string  $query
     * @return list<array<string, mixed>>
     */
    public static function search(string $query): array
    {
        $words = preg_split('/\s+/u', trim($query), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return [];
        }

        return dictionary()->services()->flattened()
            ->where('request_allowed', true)
            ->filter(static fn(array $service): bool => array_all(
                $words,
                static fn(string $word): bool => mb_stripos($service['code'] . ' ' . $service['name'], $word) !== false,
            ))
            ->values()
            ->all();
    }

    /**
     * Service-request category from an eHealth catalog node (same codes as
     * eHealth/SNOMED/service_request_categories).
     *
     * @param  array<string, mixed>  $service
     */
    public static function requestCategory(array $service): ?string
    {
        $category = $service['category'] ?? null;
        if (!is_string($category) || trim($category) === '') {
            return null;
        }

        return strtolower(trim($category));
    }
}
