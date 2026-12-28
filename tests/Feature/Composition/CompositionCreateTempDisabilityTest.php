<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionStatus;
use App\Livewire\Composition\CompositionCreateTempDisability;
use App\Livewire\Composition\CompositionView;
use App\Livewire\Composition\Forms\CompositionTempDisabilityForm;
use App\Livewire\Person\Records\PatientCompositions;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class CompositionCreateTempDisabilityTest extends TestCase
{
    use CompositionTestFixtures;
    use RefreshCompositionDatabase;
    use StoresCompositionDocuments;

    public function test_continuation_and_clarification_cannot_open_together(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $this->fakeEHealth([]);

        Livewire::withQueryParams(['continueFrom' => (string) Str::uuid(), 'refineFrom' => (string) Str::uuid()])
            ->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_switching_categories_clears_only_incompatible_extensions(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $this->fakeEncounters();

        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->set('form.isAccident', true)->set('form.isIntoxicated', true)->set('form.isForceRenew', true)
            ->set('form.treatmentViolation', 'hospital_leave')->set('form.treatmentViolationDate', '01.09.2026')
            ->set('form.category', 'TEMP_TRANSFER')
            ->assertSet('form.isAccident', true)->assertSet('form.isForceRenew', true)
            ->assertSet('form.isIntoxicated', false)->assertSet('form.treatmentViolation', null)
            ->assertSet('form.treatmentViolationDate', null);
    }

    public function test_a_new_form_requires_an_encounter_before_saving(): void
    {
        ['legalEntity' => $legalEntity] = $this->compositionFixture();
        $this->fakeEncounters();

        Livewire::test(CompositionCreateTempDisability::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $this->compositionPreperson(),
        ])
            ->assertOk()
            ->assertSet('selectedEncounter', null)->assertDontSeeHtml('wire:click="save"');
    }

    public function test_imported_preliminary_conclusion_can_be_reviewed_from_either_patient_context(): void
    {
        ['person' => $person, 'employee' => $employee, 'legalEntity' => $legalEntity] = $this->compositionFixture(
            scopes: ['composition:read', 'composition:search', 'composition:create', 'composition:sign'],
        );
        foreach (['person' => $person, 'preperson' => $this->compositionPreperson()] as $key => $patient) {
            $record = $this->storeDocument([
                'identifier' => ['value' => (string) Str::uuid()], 'title' => 'ТН-0001', 'status' => 'PRELIMINARY',
                'author' => ['value' => $employee->uuid], 'encounter' => ['value' => (string) Str::uuid()],
                'type' => ['coding' => [['code' => 'TEMP_DISABILITY']]],
                'category' => ['coding' => [['code' => 'SICKNESS']]],
                'extension' => [
                    ['valueCode' => 'IS_ACCIDENT', 'valueBoolean' => true],
                    ['valueCode' => 'TREATMENT_VIOLATION', 'valueString' => 'reject_hospitalization'],
                    ['valueCode' => 'TREATMENT_VIOLATION_DATE', 'valueDate' => '2026-08-05'],
                ],
            ], $patient, (string) Str::uuid());
            $params = ['legalEntity' => $legalEntity, $key => $patient];
            Livewire::test(PatientCompositions::class, $params)->assertSee('?draft=' . $record->uuid);
            $wizard = Livewire::withQueryParams(['draft' => $record->uuid])->test(CompositionCreateTempDisability::class, $params)
                ->assertSeeHtml('wire:click="loadPrintForm"')
                ->assertSet('selectedEncounter.authorName', auth()->user()->party->fullName)
                ->assertSee('ТН-0001')->assertSee(CompositionStatus::PRELIMINARY->label())
                ->assertSee(__('forms.sign_with_KEP'))->assertSee('відмова від госпіталізації')
                ->assertSee('05.08.2026')->assertSee(__('compositions.detail.flags.is_accident') . ': ' . __('forms.yes'))
                ->assertDontSeeText('reject_hospitalization')
                ->assertDontSee(__('compositions.create_temp_disability.created'));
            if ($key === 'preperson') {
                $wizard->assertSee(__('compositions.create_temp_disability.unidentified_erln_warning'));
            }
            $wizard->call('openSigningModal')->assertSet('showSignatureModal', true);
            $record->update(['status' => CompositionStatus::FINAL]);
            $wizard->call('sign')->assertSet('showSignatureModal', false)->assertSee(CompositionStatus::FINAL->label())
                ->assertDontSeeHtml('wire:click="openSigningModal"')->assertDontSee(__('compositions.create_temp_disability.signed'));
        }
        Http::assertNothingSent();
    }

    public function test_stored_categories_and_violations_keep_historical_wording_while_editing_uses_active_codes(): void
    {
        ['person' => $person, 'employee' => $employee, 'legalEntity' => $legalEntity] = $this->compositionFixture();
        $dictionaries = Cache::get(BasicDictionary::KEY);
        $key = array_search('COMPOSITION_TREATMENT_VIOLATION', array_column($dictionaries, 'name'), true);
        $dictionaries[$key]['values'] = [
            ['code' => 'refusal', 'description' => 'Original wording', 'inserted_at' => '2025-01-01', 'is_active' => false],
            ['code' => 'refusal', 'description' => 'Current wording', 'inserted_at' => '2026-01-01', 'is_active' => true],
            ['code' => 'withdrawn', 'description' => 'Withdrawn wording', 'is_active' => false],
        ];
        $key = array_search(CompositionCategory::DICTIONARY, array_column($dictionaries, 'name'), true);
        $dictionaries[$key]['values'] = [
            ['code' => 'SICKNESS', 'description' => 'Original category', 'inserted_at' => '2025-01-01', 'is_active' => false],
            ['code' => 'SICKNESS', 'description' => 'Current category', 'inserted_at' => '2026-01-01', 'is_active' => true],
        ];
        Cache::forever(BasicDictionary::KEY, $dictionaries);
        $composition = $this->storeDocument([
            'identifier' => ['value' => (string) Str::uuid()], 'status' => 'FINAL', 'date' => '2025-08-05T10:00:00Z',
            'author' => ['value' => $employee->uuid], 'encounter' => ['value' => (string) Str::uuid()],
            'type' => ['coding' => [['code' => 'TEMP_DISABILITY']]],
            'category' => ['coding' => [['code' => 'SICKNESS']]],
            'extension' => [['valueCode' => 'TREATMENT_VIOLATION', 'valueString' => 'refusal']],
        ], $person, (string) Str::uuid());

        $params = compact('legalEntity', 'person', 'composition');
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))->assertSeeText('Original category');
        Livewire::test(CompositionView::class, $params)->assertSeeText('Original category')
            ->assertSeeText('Original wording')->assertDontSeeText('Current wording');
        $composition->update(['ehealth_inserted_at' => '2026-02-01 10:00:00']);
        Livewire::test(CompositionView::class, $params)->assertSeeText('Current category')
            ->assertSeeText('Current wording')->assertDontSeeText('Original wording');

        $this->fakeEncounters();
        $form = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))->instance()->form;
        $this->assertSame(['refusal' => 'Current wording'], $form->violationOptions());
        $this->assertSame('Current category', $form->categoryOptions()['SICKNESS']);
    }

    public function test_a_withdrawn_category_is_neither_offered_nor_accepted_for_creation(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $dictionaries = Cache::get(BasicDictionary::KEY);
        $key = array_search(CompositionCategory::DICTIONARY, array_column($dictionaries, 'name'), true);
        $dictionaries[$key]['values'] = [
            ['code' => 'SICKNESS', 'description' => 'Withdrawn', 'is_active' => false],
            ['code' => 'PREGNANCY', 'description' => 'Current', 'is_active' => true],
            ['code' => 'UNKNOWN', 'description' => 'Unsupported', 'is_active' => true],
        ];
        Cache::forever(BasicDictionary::KEY, $dictionaries);
        $encounter = (string) Str::uuid();
        $this->fakeEncounters([$this->compositionEncounter($encounter, $employee->uuid)]);
        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter)->call('skipAuthMethod')
            ->assertSeeHtml('value="PREGNANCY"')->assertDontSeeHtml('value="SICKNESS"')->assertDontSeeHtml('value="UNKNOWN"')
            ->set('form.category', 'SICKNESS')->call('create')->assertHasErrors('form.category');
        Http::assertNotSent(fn($request) => $request->method() === 'POST');
    }

    public function test_submission_rechecks_the_selected_notification_method_and_requires_a_new_choice_if_removed(): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $encounter = (string) Str::uuid();
        $method = (string) Str::uuid();
        $this->fakeEHealth([
            ...$this->encounterRoutes([$this->compositionEncounter($encounter, $employee->uuid)]),
            "*/$person->uuid/authentication_methods*" => Http::sequence()
                ->push($this->eHealthBody([['id' => $method, 'type' => 'OTP']]))->push($this->eHealthBody([])),
            '*/composition' => Http::response(['id' => 'unexpected', 'status' => 'PENDING']),
        ]);
        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter)->call('selectAuthMethod', $method)->assertSet('isReadyToSave', true)
            ->call('create')->assertHasErrors('form.informWithUuid')->assertSet('form.informWithUuid', null)
            ->assertSet('isReadyToSave', false)->assertSet('compositionId', null);
        Http::assertNotSent(fn($request) => $request->method() === 'POST');
    }

    public function test_unknown_category_is_visible_without_becoming_a_supported_clinical_category(): void
    {
        ['person' => $person, 'employee' => $employee, 'legalEntity' => $legalEntity] = $this->compositionFixture();
        $composition = $this->storeDocument([
            'identifier' => ['value' => (string) Str::uuid()], 'status' => 'FINAL',
            'author' => ['value' => $employee->uuid], 'encounter' => ['value' => (string) Str::uuid()],
            'type' => ['coding' => [['code' => 'TEMP_DISABILITY']]],
            'category' => ['coding' => [['code' => 'RETIRED_CATEGORY']]],
        ], $person, (string) Str::uuid());

        $this->assertNull($composition->category);
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))->assertSeeText('RETIRED_CATEGORY');
        Livewire::test(CompositionView::class, compact('legalEntity', 'person', 'composition'))->assertSeeText('RETIRED_CATEGORY');
    }

    public function test_violation_labels_preserve_unknown_codes_and_mark_missing_values(): void
    {
        $this->assertSame('unknown_violation_code', CompositionTempDisabilityForm::violationLabel(null, 'unknown_violation_code'));
        $this->assertSame('-', CompositionTempDisabilityForm::violationLabel(null, null));
        $this->assertSame('-', CompositionTempDisabilityForm::violationLabel(null, ''));
    }

    public function test_only_finished_encounters_performed_by_the_user_are_offered(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee] = $this->compositionFixture();

        $mine = (string) Str::uuid();

        $this->fakeEncounters([
            $this->compositionEncounter($mine, $employee->uuid),
            $this->compositionEncounter((string) Str::uuid(), (string) Str::uuid()),
            $this->compositionEncounter((string) Str::uuid(), $employee->uuid, status: 'entered_in_error'),
        ]);

        $offered = Livewire::test(CompositionCreateTempDisability::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $this->compositionPreperson(),
        ])->instance()->availableEncounters();

        $this->assertCount(1, $offered);
        $this->assertSame($mine, $offered->first()['uuid']);
    }

    public function test_encounter_picker_orders_by_instant_and_displays_the_local_date(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee] = $this->compositionFixture();
        $earlier = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $later = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $earlier['inserted_at'] = $earlier['period']['start'] = '2026-08-02T00:01:00+03:00';
        $later['inserted_at'] = $later['period']['start'] = '2026-08-01T21:05:00Z';
        $this->fakeEncounters([$earlier, $later]);

        Livewire::test(CompositionCreateTempDisability::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $this->compositionPreperson(),
        ])->assertSeeInOrder([$later['id'], $earlier['id']])
            ->call('selectEncounter', $later['id'])
            ->assertSee('02.08.2026');
    }

    public function test_choosing_an_encounter_records_its_episode_and_advances(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee] = $this->compositionFixture();

        $encounterUuid = (string) Str::uuid();
        $episodeUuid = (string) Str::uuid();

        $this->fakeEncounters([
            $this->compositionEncounter($encounterUuid, $employee->uuid, $episodeUuid),
        ]);

        Livewire::test(CompositionCreateTempDisability::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $this->compositionPreperson(),
        ])
            ->call('selectEncounter', $encounterUuid)
            ->assertSet('form.encounterUuid', $encounterUuid)
            // The episode is what makes the conclusion readable back from eHealth.
            ->assertSet('selectedEncounter.episodeUuid', $episodeUuid)
            ->assertSet('hasAuthenticationChoice', false);
    }

    public function test_opening_with_an_encounter_query_skips_the_picker(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee] = $this->compositionFixture();

        $encounterUuid = (string) Str::uuid();
        $episodeUuid = (string) Str::uuid();

        $this->fakeEncounters([
            $this->compositionEncounter($encounterUuid, $employee->uuid, $episodeUuid),
        ]);

        Livewire::withQueryParams(['encounter' => $encounterUuid])
            ->test(CompositionCreateTempDisability::class, [
                'legalEntity' => $legalEntity,
                'preperson' => $this->compositionPreperson(),
            ])
            ->assertSet('encounter', $encounterUuid)
            ->assertSet('form.encounterUuid', $encounterUuid)
            ->assertSet('selectedEncounter.episodeUuid', $episodeUuid)
            ->assertSet('hasAuthenticationChoice', false);
    }

    public function test_selected_encounter_is_visible_without_reopening_the_picker_and_can_be_changed(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee] = $this->compositionFixture();
        $firstUuid = (string) Str::uuid();
        $secondUuid = (string) Str::uuid();
        $first = $this->compositionEncounter($firstUuid, $employee->uuid);
        $this->fakeEncounters([
            $first,
            $this->compositionEncounter($secondUuid, $employee->uuid),
        ]);

        Livewire::withQueryParams(['encounter' => $firstUuid])
            ->test(CompositionCreateTempDisability::class, [
                'legalEntity' => $legalEntity,
                'preperson' => $this->compositionPreperson(),
            ])
            ->assertSet('hasAuthenticationChoice', false)
            ->assertSet('showEncounterPicker', false)
            ->assertSet('selectedEncounter.period.start', $first['period']['start'])
            ->assertSet('selectedEncounter.class.code', 'AMB')
            ->assertSee(__('compositions.wizard.encounter_selected_hint'))
            ->assertSee(__('compositions.wizard.change_encounter'))
            ->assertSee($firstUuid)
            ->assertDontSee($secondUuid)
            ->set('showEncounterPicker', true)
            ->assertSee($secondUuid)
            ->call('selectEncounter', $secondUuid)
            ->assertSet('form.encounterUuid', $secondUuid)
            ->assertSet('showEncounterPicker', false)
            ->assertDontSee($firstUuid)
            ->assertDispatched('scroll-to-element', selector: '#composition-details')
            ->assertSeeHtmlInOrder([__('compositions.wizard.basic'), __('compositions.wizard.additional'), __('compositions.create_temp_disability.skip_auth_method')])
            ->call('skipAuthMethod')
            ->assertSet('hasAuthenticationChoice', true)
            ->assertDispatched('scroll-to-element', selector: '#composition-actions');
    }

    public function test_selecting_an_encounter_that_is_not_on_offer_is_refused(): void
    {
        ['legalEntity' => $legalEntity] = $this->compositionFixture();
        $this->fakeEncounters();

        Livewire::test(CompositionCreateTempDisability::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $this->compositionPreperson(),
        ])
            ->call('selectEncounter', (string) Str::uuid())
            ->assertSet('form.encounterUuid', '')
            ->assertSet('selectedEncounter', null);
    }

    public function test_the_patient_starts_as_their_own_incapacitated_person(): void
    {
        ['legalEntity' => $legalEntity] = $this->compositionFixture();
        $this->fakeEncounters();
        $preperson = $this->compositionPreperson();

        Livewire::test(CompositionCreateTempDisability::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $preperson,
        ])
            ->assertSet('form.subjectUuid', $preperson->uuid)
            ->assertSet('form.sectionFocusUuid', $preperson->uuid)
            ->assertSet('form.isUnidentified', true)
            ->assertSet('form.category', CompositionCategory::SICKNESS->value);
    }

    /**
     * TV 3.8.2.6 limits an unidentified patient to sickness and child care.
     */
    public function test_an_unidentified_patient_is_offered_only_the_permitted_categories(): void
    {
        ['legalEntity' => $legalEntity] = $this->compositionFixture();
        $this->fakeEncounters();

        $offered = array_keys(
            Livewire::test(CompositionCreateTempDisability::class, [
                'legalEntity' => $legalEntity,
                'preperson' => $this->compositionPreperson(),
            ])->instance()->form->categoryOptions(),
        );

        $this->assertSame([], array_diff($offered, ['SICKNESS', 'CHILD_CARE']));
        $this->assertNotContains(CompositionCategory::PREGNANCY->value, $offered);
    }

    // eHealth rejects an authentication method for an unidentified patient.
    public function test_skipping_authentication_for_an_unidentified_patient_uses_no_authentication_request(): void
    {
        ['legalEntity' => $legalEntity, 'employee' => $employee] = $this->compositionFixture();
        $uuid = (string) Str::uuid();
        $this->fakeEncounters([$this->compositionEncounter($uuid, $employee->uuid)]);
        Livewire::test(CompositionCreateTempDisability::class, [
            'legalEntity' => $legalEntity, 'preperson' => $this->compositionPreperson(),
        ])->call('selectEncounter', $uuid)->assertSet('authMethods', [])->call('skipAuthMethod')
            ->assertSet('form.informWithUuid', null)->assertSet('acknowledgedMissingAuthMethod', true)
            ->assertSet('isReadyToSave', false)
            ->call('acknowledgeUnidentifiedErln')->assertSet('isReadyToSave', true)
            ->assertSet('requiresUnidentifiedErlnWarning', false)
            ->set('form.category', 'CHILD_CARE')->set('form.category', 'SICKNESS')
            ->call('skipAuthMethod')->assertSet('requiresUnidentifiedErlnWarning', true)->assertSet('isReadyToSave', false);
        Http::assertNotSent(fn($request) => str_contains($request->url(), 'authentication_methods'));
    }
}
