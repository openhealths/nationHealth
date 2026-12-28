<?php

declare(strict_types=1);

namespace App\Traits;

trait ResolvesDictionaryLabels
{
    /**
     * Show a Coding or the first coding of a CodeableConcept as it was worded when
     * the record was created. The current label may have changed or been withdrawn.
     *
     * Pass the parent record for nested items that have no creation date of their own.
     * Codes outside the basic catalog, such as ICD-10, use the page's dictionaries.
     *
     * @param  string  $path  Dot-separated path to the coding or concept in the record
     * @return string The label, or '-' if the coding is incomplete or unknown
     */
    protected function resolveDictionaryLabel(?array $record, string $path, ?array $parentRecord = null): string
    {
        $coding = data_get($record, $path . '.coding.0') ?: data_get($record, $path);
        $system = data_get($coding, 'system');
        $code = data_get($coding, 'code');

        if ($system === null || $code === null) {
            return '-';
        }

        $source = $parentRecord ?? $record;
        $at = $source['insertedAt'] ?? $source['ehealthInsertedAt'] ?? $source['inserted_at'] ?? $source['ehealth_inserted_at'] ?? null;
        $description = dictionary()->basics()->descriptionAt($system, $code, $at);

        // Use the literal key for page-specific dictionaries. ICD-10 codes can contain dots.
        return $description ?? ($this->dictionaries[$system][$code] ?? '-');
    }
}
