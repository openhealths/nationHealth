<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Dto\Composition\Model as CompositionData;
use App\Dto\Composition\Newborn\Ehealth as NewbornData;
use App\Dto\Composition\Newborn\Form as FormData;
use App\Livewire\Composition\Forms\CompositionNewbornForm;
use App\Models\Preperson;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Livewire\Component;
use Tests\TestCase;

/**
 * Covers birth-conclusion (МВН) form rules — especially the app date format the UI mask uses.
 */
class CompositionFormTest extends TestCase
{
    use UsesCompositionDictionaries;

    public function test_newborn_birth_date_must_match_app_date_format(): void
    {
        $this->assertTrue(
            $this->validate(['newbornBirthDate' => '2026-08-13'])->fails(),
            'Native HTML date (Y-m-d) must not pass UI validation.',
        );

        $this->assertFalse(
            $this->validate(['newbornBirthDate' => '13.08.2026'])->fails(),
            'Masked dd.mm.yyyy input must be accepted.',
        );
    }

    public function test_a_future_newborn_birth_date_is_rejected(): void
    {
        $validator = $this->validate([
            'newbornBirthDate' => now()->addDay()->format(config('app.date_format')),
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('newbornBirthDate', $validator->errors()->toArray());
    }

    public function test_newborn_sex_rejects_codes_outside_the_gender_dictionary(): void
    {
        $this->assertTrue($this->validate(['newbornSex' => 'UNKNOWN'])->errors()->has('newbornSex'));
    }

    public function test_an_inactive_gender_dictionary_does_not_restore_fallback_choices(): void
    {
        $dictionaries = Cache::get(BasicDictionary::KEY);
        $key = array_search('GENDER', array_column($dictionaries, 'name'), true);
        $dictionaries[$key]['is_active'] = false;
        Cache::forever(BasicDictionary::KEY, $dictionaries);

        $this->assertSame([], $this->makeForm()->genderOptions());
        $this->assertTrue($this->validate(['newbornSex' => 'FEMALE'])->errors()->has('newbornSex'));
    }

    public function test_missing_newborn_details_clear_old_values_without_changing_the_mother(): void
    {
        $form = $this->makeForm();
        $form->sectionFocusUuid = '43cc2161-1c2b-481b-a618-77e35817f850';
        $form->newbornBirthDate = '13.08.2026';
        $form->newbornSex = 'FEMALE';
        $newborn = new Preperson(['uuid' => '52b504c7-0177-4078-834b-52d89154081c', 'birth_date' => null, 'gender' => null]);

        $form->fill(objectMapper()->map($newborn, FormData::class));

        $this->assertSame($newborn->uuid, $form->subjectUuid);
        $this->assertSame('', $form->newbornBirthDate);
        $this->assertSame('', $form->newbornSex);
        $this->assertSame('43cc2161-1c2b-481b-a618-77e35817f850', $form->sectionFocusUuid);
    }

    public function test_newborn_birth_date_round_trips_through_the_form_to_the_payload(): void
    {
        $newborn = new Preperson([
            'uuid' => '52b504c7-0177-4078-834b-52d89154081c', 'birth_date' => '2026-08-13', 'gender' => 'FEMALE',
        ]);
        $form = $this->makeForm();
        $form->fill(objectMapper()->map($newborn, FormData::class));
        $form->encounterUuid = 'e39ee5ae-2644-4f04-8e64-bb359866e907';
        $form->sectionFocusUuid = '43cc2161-1c2b-481b-a618-77e35817f850';
        $this->assertSame('13.08.2026', $form->newbornBirthDate);
        $this->assertSame('FEMALE', $form->newbornSex);

        $payload = objectMapper()->map($form, NewbornData::class)->toArray();

        $extension = collect($payload['extension'])->firstWhere('valueCode', 'NEWBORN_BIRTH_DATE');
        $this->assertSame('2026-08-13', $extension['valueDate']);
        $draft = objectMapper()->map($form, CompositionData::class);
        $this->assertSame('preperson', $draft->subject->type->coding[0]->code);
        $this->assertSame('person', $draft->sectionFocus->type->coding[0]->code);
        $this->assertSame($form->sectionFocusUuid, $draft->sectionFocus->value);
        $this->assertCount(1, $draft->event);
        $this->assertSame($payload['event'][0]['code']['coding'], $draft->event[0]->code->toArray()['coding']);
        $this->assertSame($payload['event'][0]['period'], $draft->event[0]->period);
        $this->assertNull($draft->event[0]->period['end']);
        $this->assertSame($extension['valueDate'], $draft->newbornBirthDate);
        $this->assertSame('FEMALE', $draft->newbornSex);
    }

    private function makeForm(): CompositionNewbornForm
    {
        return new CompositionNewbornForm(new class extends Component
        {
            public function render()
            {
                return '';
            }
        }, 'form');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function validate(array $overrides = []): ValidatorContract
    {
        $form = $this->makeForm();

        $data = array_merge([
            'type' => 'NEWBORN',
            'category' => 'LIVE_BIRTH',
            'subjectUuid' => '52b504c7-0177-4078-834b-52d89154081c',
            'encounterUuid' => 'e39ee5ae-2644-4f04-8e64-bb359866e907',
            'sectionFocusUuid' => '43cc2161-1c2b-481b-a618-77e35817f850',
            'newbornBirthDate' => '13.08.2026',
            'newbornSex' => 'FEMALE',
        ], $overrides);

        $form->fill($data);

        return Validator::make($form->all(), $form->rules());
    }
}
