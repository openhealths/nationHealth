<?php

declare(strict_types=1);

namespace App\Livewire\Preperson\Forms;

use App\Core\Arr;
use App\Core\BaseForm;
use App\Enums\Preperson\Reason;
use App\Models\Preperson;
use App\Rules\InDictionary;
use App\Rules\NameFields;
use App\Rules\PhoneNumber;
use Illuminate\Validation\Rule;

class PrepersonForm extends BaseForm
{
    public array $person = [
        'emergencyContact' => [
            'phones' => [['type' => null, 'number' => null]],
        ],
    ];

    public array $reasonContext = [
        'reason' => '',
        'ambulanceCardNumber' => '',
        'policeReportId' => '',
        'policeReportDate' => '',
        'childBirthTime' => '',
        'otherReason' => '',
    ];

    public ?string $deathDate = null;

    /**
     * Fill in the editable fields from the saved record of a registered preperson.
     *
     * @param  Preperson  $preperson
     * @return void
     */
    public function fillFromPreperson(Preperson $preperson): void
    {
        $person = Arr::only(
            Arr::toCamelCase($preperson->toArray()),
            ['uuid', 'firstName', 'lastName', 'secondName', 'birthDate', 'gender', 'emergencyContact'],
        );

        if (!empty($person['birthDate'])) {
            $person['birthDate'] = convertToAppDateFormat($person['birthDate']);
        }

        // keep the phones row the emergency-contact inputs bind to even when no contact was stored
        $person['emergencyContact'] ??= [];
        $person['emergencyContact']['phones'] ??= [['type' => null, 'number' => null]];

        $this->person = $person;
        // the reason is never edited here, but it drives the "newborn requires a contact person" update rule
        $this->reasonContext['reason'] = $preperson->reasonContext['reason'] ?? '';
    }

    /**
     * Messages for the fields that are optional, but can't be cleared once they are registered.
     *
     * @return array
     */
    public function messages(): array
    {
        return array_fill_keys(
            ['person.firstName.required', 'person.lastName.required', 'person.birthDate.required'],
            __('preperson.messages.registered_field_not_clearable'),
        );
    }

    /**
     * Validation rules for creating an unidentified patient (preperson).
     *
     * @return array
     */
    public function rulesForCreate(): array
    {
        $reason = $this->reasonContext['reason'];
        $emergencyContactRequired = $this->hasEmergencyContactData()
            || $reason === Reason::NEWBORN_WITHOUT_CERTIFICATE->value;

        return [
            'person.firstName' => ['nullable', new NameFields()],
            'person.lastName' => ['nullable', new NameFields()],
            'person.secondName' => ['nullable', new NameFields()],
            'person.birthDate' => ['nullable', 'date_format:' . config('app.date_format'), 'before_or_equal:today'],
            'person.gender' => ['required', 'string', new InDictionary('GENDER')],
            'person.emergencyContact.firstName' => [
                Rule::requiredIf($emergencyContactRequired),
                new NameFields(),
            ],
            'person.emergencyContact.lastName' => [
                Rule::requiredIf($emergencyContactRequired),
                new NameFields(),
            ],
            'person.emergencyContact.secondName' => ['nullable', new NameFields()],
            'person.emergencyContact.phones.*.type' => [
                'nullable',
                Rule::requiredIf($emergencyContactRequired),
                'string',
                'distinct',
            ],
            'person.emergencyContact.phones.*.number' => [
                'nullable',
                Rule::requiredIf($emergencyContactRequired),
                'string',
                new PhoneNumber(),
                'distinct',
            ],

            // The note eHealth receives is built from the reason, so it is always filled in
            'reasonContext.reason' => ['required', Rule::enum(Reason::class)],
            'reasonContext.ambulanceCardNumber' => [
                'nullable',
                Rule::requiredIf($reason === Reason::EMERGENCY_HOSPITALIZATION->value),
                'string',
                'max:255',
            ],
            // Filled in only when the police has actually been appealed to
            'reasonContext.policeReportId' => ['nullable', 'string', 'max:255'],
            'reasonContext.policeReportDate' => ['nullable', 'date_format:' . config('app.date_format')],
            'reasonContext.childBirthTime' => [
                'nullable',
                Rule::requiredIf($reason === Reason::NEWBORN_WITHOUT_CERTIFICATE->value),
                'date_format:H:i',
            ],
            'reasonContext.otherReason' => [
                'nullable',
                Rule::requiredIf($reason === Reason::OTHER_HOSPITALIZATION->value),
                'string',
                'max:255',
            ],
        ];
    }

    /**
     * Validation rules for updating a registered preperson.
     * Covers every editable field of the record except note (derived from the reason) and status (system-managed).
     * Of the registered values only the second name and the contact's second name can be cleared.
     *
     * @param  Preperson  $preperson
     * @return array
     */
    public function rulesForUpdate(Preperson $preperson): array
    {
        $emergencyContactRequired = $this->hasEmergencyContactData()
            || filled($preperson->emergencyContact)
            || ($this->reasonContext['reason'] ?? null) === Reason::NEWBORN_WITHOUT_CERTIFICATE->value;

        return [
            'person.firstName' => [
                'nullable',
                Rule::requiredIf(filled($preperson->firstName)),
                new NameFields(),
            ],
            'person.lastName' => [
                'nullable',
                Rule::requiredIf(filled($preperson->lastName)),
                new NameFields(),
            ],
            'person.secondName' => ['nullable', new NameFields()],
            'person.birthDate' => [
                'nullable',
                Rule::requiredIf(filled($preperson->birthDate)),
                'date_format:' . config('app.date_format'),
                'before_or_equal:today',
            ],
            'person.gender' => ['required', 'string', new InDictionary('GENDER')],
            'person.emergencyContact.firstName' => [
                Rule::requiredIf($emergencyContactRequired),
                new NameFields(),
            ],
            'person.emergencyContact.lastName' => [
                Rule::requiredIf($emergencyContactRequired),
                new NameFields(),
            ],
            'person.emergencyContact.secondName' => ['nullable', new NameFields()],
            'person.emergencyContact.phones.*.type' => [
                'nullable',
                Rule::requiredIf($emergencyContactRequired),
                'string',
                'distinct',
            ],
            'person.emergencyContact.phones.*.number' => [
                'nullable',
                Rule::requiredIf($emergencyContactRequired),
                'string',
                new PhoneNumber(),
                'distinct',
            ],
        ];
    }

    /**
     * Validation rules for registering the death date of a preperson.
     *
     * @return array
     */
    public function rulesForDeath(): array
    {
        return [
            'deathDate' => ['required', 'date_format:' . config('app.date_format'), 'before_or_equal:today'],
        ];
    }

    /**
     * Determine whether any emergency contact field was filled in.
     *
     * @return bool
     */
    public function hasEmergencyContactData(): bool
    {
        $contact = $this->person['emergencyContact'] ?? [];

        return filled($contact['firstName'] ?? null)
            || filled($contact['lastName'] ?? null)
            || filled($contact['secondName'] ?? null)
            || filled(array_filter($contact['phones'][0] ?? []));
    }

    /**
     * Assemble the eHealth "notes" text from the selected reason and its context fields.
     *
     * @return string
     */
    public function buildNote(): string
    {
        $reason = Reason::tryFrom($this->reasonContext['reason']);

        if ($reason === null) {
            return '';
        }

        return match ($reason) {
            Reason::EMERGENCY_HOSPITALIZATION => __('preperson.notes.ambulance', [
                'number' => $this->reasonContext['ambulanceCardNumber'],
            ]),
            // Without an appeal to the police the reason itself is the note
            Reason::POLICE_HOSPITALIZATION => implode('; ', array_filter([
                filled($this->reasonContext['policeReportId'])
                    ? __('preperson.notes.police_report_id', ['id' => $this->reasonContext['policeReportId']])
                    : null,
                filled($this->reasonContext['policeReportDate'])
                    ? __('preperson.notes.police_report_date', ['date' => $this->reasonContext['policeReportDate']])
                    : null,
            ])) ?: $reason->label(),
            Reason::NEWBORN_WITHOUT_CERTIFICATE => __('preperson.notes.newborn', [
                'time' => $this->reasonContext['childBirthTime'],
            ]),
            Reason::OTHER_HOSPITALIZATION => $this->reasonContext['otherReason'],
        };
    }
}
