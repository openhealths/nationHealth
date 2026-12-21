<?php

declare(strict_types=1);

namespace App\Livewire\Person\Traits;

use App\Rules\AlphaNumericWithSymbols;
use App\Rules\InDictionary;
use App\Rules\NameFields;
use App\Rules\TwoLettersFourToSixDigitsOrComplex;
use App\Rules\TwoLettersSixDigits;
use Illuminate\Validation\ValidationException;

/**
 * The standalone search and searches embedded in registration use the same inputs.
 */
trait HasPersonSearchFields
{
    public string $language = 'uk';
    public string $firstName = '';
    public string $lastName = '';
    public bool $noLastName = false;
    public string $birthDate = '';
    public string $secondName = '';
    public string $taxId = '';
    public string $phoneNumber = '';
    public string $documentType = '';
    public string $documentNumber = '';

    /**
     * Check names against the selected language and require a document type and number together.
     *
     * @return array<string, list<mixed>>
     * @throws ValidationException When the search omits a surname without enough identifying information.
     */
    public function rulesForSearch(): array
    {
        $language = $this->language ?: 'uk';
        $documentNumberRules = ['nullable', 'required_with:documentType', 'string', 'max:100'];
        $documentNumberFormatRule = $this->documentNumberFormatRule($this->documentType);

        if ($documentNumberFormatRule !== null) {
            $documentNumberRules[] = $documentNumberFormatRule;
        }

        $this->validateSearchWithoutLastName();

        return [
            'language' => ['required', new InDictionary('LANGUAGE')],
            'firstName' => ['required', 'string', 'max:255', new NameFields($language)],
            'lastName' => $this->noLastName
                ? ['prohibited']
                : ['nullable', 'string', 'max:255', new NameFields($language)],
            'noLastName' => ['boolean'],
            'secondName' => ['nullable', 'string', 'max:255', new NameFields($language)],
            'birthDate' => ['required', 'date_format:' . config('app.date_format')],
            'taxId' => ['nullable', 'digits:10'],
            'phoneNumber' => ['nullable', 'string', 'min:13', 'max:13'],
            'documentType' => ['nullable', 'required_with:documentNumber', new InDictionary('DOCUMENT_TYPE')],
            'documentNumber' => $documentNumberRules,
        ];
    }

    /**
     * Omitting the surname requires a tax ID or a complete document. Explicitly marking that
     * the person has no surname is different: eHealth searches for an empty surname.
     * Let the required field rules report a missing first name or birth date first.
     *
     * @throws ValidationException
     */
    protected function validateSearchWithoutLastName(): void
    {
        if (blank($this->firstName) || blank($this->birthDate)) {
            return;
        }

        if ($this->noLastName || filled($this->lastName) || filled($this->taxId)) {
            return;
        }

        if (filled($this->documentType) && filled($this->documentNumber)) {
            return;
        }

        throw ValidationException::withMessages([
            'form.lastName' => __('validation.custom.person.search_without_last_name_requires_document_or_tax_id'),
        ]);
    }

    /**
     * Use the same number format for search and registration. Return null when the document
     * type has no additional format restrictions.
     */
    protected function documentNumberFormatRule(string $documentType): mixed
    {
        return match ($documentType) {
            'PASSPORT', 'REFUGEE_CERTIFICATE', 'COMPLEMENTARY_PROTECTION_CERTIFICATE' => new TwoLettersSixDigits(),
            'NATIONAL_ID' => 'digits:9',
            'BIRTH_CERTIFICATE', 'TEMPORARY_PASSPORT', 'CHILD_BIRTH_CERTIFICATE', 'MARRIAGE_CERTIFICATE',
            'DIVORCE_CERTIFICATE' => new AlphaNumericWithSymbols(),
            'TEMPORARY_CERTIFICATE' => new TwoLettersFourToSixDigitsOrComplex(),
            'BIRTH_CERTIFICATE_FOREIGN', 'PERMANENT_RESIDENCE_PERMIT' => 'string',
            default => null,
        };
    }
}
