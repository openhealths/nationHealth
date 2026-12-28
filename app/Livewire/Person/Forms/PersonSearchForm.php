<?php

declare(strict_types=1);

namespace App\Livewire\Person\Forms;

use App\Core\Arr;
use App\Livewire\Person\Traits\HasPersonSearchFields;
use Illuminate\Support\Collection;
use Livewire\Form;

class PersonSearchForm extends Form
{
    use HasPersonSearchFields;

    /**
     * Normalize the birth date for both searches without changing the date shown in the form.
     *
     * @return array<string, string|bool> Validated camelCase inputs with empty fields omitted.
     * @throws \Illuminate\Validation\ValidationException
     */
    public function searchParameters(): array
    {
        $parameters = $this->validate($this->rulesForSearch());
        $parameters['birthDate'] = convertToYmd($parameters['birthDate']);

        return removeEmptyKeys($parameters);
    }

    /**
     * Group the filters by table so patient and registration request queries use the same criteria.
     *
     * @param  array<string, string|bool>  $parameters  Validated inputs from searchParameters().
     * @return array{person: array, names: array, documents: array, phone: ?string}
     */
    public function localFilters(array $parameters): array
    {
        $filters = Arr::toSnakeCase($parameters);

        return [
            'person' => Arr::only($filters, ['birth_date', 'tax_id']),
            'names' => Arr::only($filters, ['language', 'first_name', 'last_name', 'second_name', 'no_last_name']),
            'documents' => Arr::whereNotNull([
                'type' => $filters['document_type'] ?? null,
                'number' => $filters['document_number'] ?? null,
            ]),
            'phone' => $filters['phone_number'] ?? null,
        ];
    }

    /**
     * eHealth may return people who match only the mandatory fields. Check each extra criterion
     * before displaying results, including the language of the patronymic and the document type.
     *
     * @param  array<int, array>  $persons  Validated eHealth rows with snake_case keys.
     * @param  array<string, string|bool>  $parameters  Validated inputs from searchParameters().
     * @return list<array>
     */
    public function filterByAdditionalParams(array $persons, array $parameters): array
    {
        $documentType = $parameters['documentType'] ?? null;
        $language = $parameters['language'];

        return collect($persons)
            ->when(
                $parameters['taxId'] ?? null,
                static fn(Collection $persons, string $taxId): Collection => $persons->where('tax_id', $taxId),
            )
            ->when(
                $parameters['phoneNumber'] ?? null,
                static fn(Collection $persons, string $phoneNumber): Collection => $persons->filter(
                    static fn(array $person): bool => collect($person['phones'] ?? [])->contains('number', $phoneNumber),
                ),
            )
            ->when(
                $parameters['documentNumber'] ?? null,
                static fn(Collection $persons, string $documentNumber): Collection => $persons->filter(
                    static fn(array $person): bool => collect($person['documents'] ?? [])->contains(
                        static fn(array $document): bool => $document['type'] === $documentType
                            && mb_strtolower($document['number']) === mb_strtolower($documentNumber),
                    ),
                ),
            )
            ->when(
                $parameters['secondName'] ?? null,
                static fn(Collection $persons, string $secondName): Collection => $persons->filter(
                    static fn(array $person): bool => collect($person['names'])->contains(
                        static fn(array $name): bool => $name['language'] === $language
                            && mb_strtolower($name['second_name'] ?? '') === mb_strtolower($secondName),
                    ),
                ),
            )
            ->values()
            ->all();
    }
}
