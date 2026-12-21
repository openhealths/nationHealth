<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Dto\Composition\Model as CompositionData;
use App\Dto\Composition\TempDisability\Ehealth as TempDisabilityData;
use App\Dto\Composition\TempDisability\Form as FormData;
use App\Exceptions\MedicalEvents\CompositionGuardException;
use App\Livewire\Composition\Forms\CompositionTempDisabilityForm;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Facades\Validator;
use Livewire\Component;
use Tests\TestCase;

/**
 * Covers the input rules for a temporary disability conclusion and the hand-off to the
 * mapper.
 */
class CompositionTempDisabilityFormTest extends TestCase
{
    use UsesCompositionDictionaries;

    public function test_a_category_outside_the_disability_set_is_rejected(): void
    {
        $this->assertTrue($this->validate(['category' => 'LIVE_BIRTH'])->fails());
        $this->assertFalse($this->validate(['category' => 'SICKNESS'])->fails());
        $this->assertFalse($this->validate(['category' => 'PREGNANCY'])->fails());
    }

    public function test_a_period_that_ends_before_it_starts_is_rejected(): void
    {
        $validator = $this->validate([
            'eventPeriodStart' => '10.08.2026',
            'eventPeriodEnd' => '01.08.2026',
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('eventPeriodEnd', $validator->errors()->toArray());
    }

    public function test_dates_must_be_plain_calendar_dates(): void
    {
        $this->assertTrue($this->validate(['eventPeriodStart' => '2026-08-10T00:00:01Z'])->fails());
    }

    /**
     * TV 3.8.2.5.3 ties the violation date to the incapacity period, so recording a
     * violation without dating it leaves the conclusion unverifiable.
     */
    public function test_a_recorded_violation_requires_its_date(): void
    {
        $validator = $this->validate(['treatmentViolation' => 'reject_recommendation']);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('treatmentViolationDate', $validator->errors()->toArray());
    }

    public function test_a_violation_date_before_the_incapacity_started_is_rejected(): void
    {
        $validator = $this->validate([
            'eventPeriodStart' => '05.08.2026',
            'eventPeriodEnd' => '20.08.2026',
            'treatmentViolation' => 'reject_recommendation',
            'treatmentViolationDate' => '01.08.2026',
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('treatmentViolationDate', $validator->errors()->toArray());
    }

    public function test_a_violation_inside_the_period_is_accepted(): void
    {
        $validator = $this->validate([
            'eventPeriodStart' => '05.08.2026',
            'eventPeriodEnd' => '20.08.2026',
            'treatmentViolation' => 'reject_recommendation',
            'treatmentViolationDate' => '07.08.2026',
        ]);

        $this->assertFalse($validator->fails(), $validator->errors()->toJson());
    }

    public function test_a_violation_date_in_the_future_is_rejected(): void
    {
        $validator = $this->validate([
            'eventPeriodStart' => now()->format(config('app.date_format')),
            'eventPeriodEnd' => now()->addDays(7)->format(config('app.date_format')),
            'treatmentViolation' => 'reject_recommendation',
            'treatmentViolationDate' => now()->addDay()->format(config('app.date_format')),
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('treatmentViolationDate', $validator->errors()->toArray());
    }

    public function test_family_care_limit_counts_the_first_day_across_months_unless_a_new_case_starts(): void
    {
        $form = $this->makeForm();
        $form->category = 'FAMILY_CARE';
        $form->eventPeriodStart = '03.09.2026';
        $form->eventPeriodEnd = '05.09.2026';
        $form->assertContinuationAllowed('30.08.2026', '02.09.2026');

        $form->eventPeriodEnd = '06.09.2026';
        $form->assertContinuationAllowed('30.08.2026', '01.09.2026');
        $form->isForceRenew = true;
        $form->assertContinuationAllowed('30.08.2026', '02.09.2026');

        $form->isForceRenew = false;
        $this->expectException(CompositionGuardException::class);
        $this->expectExceptionMessage(__('compositions.errors.case_limit', ['limit' => 7]));
        $form->assertContinuationAllowed('30.08.2026', '02.09.2026');
    }

    public function test_a_gap_prevents_reusing_a_violation_from_the_previous_case(): void
    {
        $form = $this->makeForm();
        $form->prefill($this->previous(), true);
        $form->eventPeriodEnd = '17.07.2026';
        $form->treatmentViolation = 'hospital_leave';
        $form->treatmentViolationDate = '01.07.2026';
        $form->assertContinuationAllowed('01.07.2026', '14.07.2026');

        $form->eventPeriodStart = '16.07.2026';
        $this->expectException(CompositionGuardException::class);
        $this->expectExceptionMessage(__('compositions.errors.violation_before_case'));
        $form->assertContinuationAllowed('01.07.2026', '14.07.2026');
    }

    private function previous(string $category = 'SICKNESS'): FormData
    {
        $data = new FormData();
        $data->category = $category;
        $data->relatesToTargetUuid = '5f21c9a6-0000-4000-8000-000000000001';
        $data->sectionFocusUuid = 'bbbbbbbb-0000-4000-8000-000000000002';
        $data->eventPeriodStart = '01.07.2026';
        $data->eventPeriodEnd = '14.07.2026';
        $data->isAccident = true;
        $data->isIntoxicated = $data->isForeignTreatment = $data->isForceRenew = false;
        $data->treatmentViolation = 'hospital_leave';
        $data->treatmentViolationDate = '05.07.2026';

        return $data;
    }

    public function test_prefill_reads_the_period_and_flags_of_the_previous_conclusion(): void
    {
        $form = $this->makeForm();

        $form->prefill($this->previous(), false);

        $this->assertSame('01.07.2026', $form->eventPeriodStart);
        $this->assertSame('14.07.2026', $form->eventPeriodEnd);
        $this->assertTrue($form->isAccident);
        $this->assertFalse($form->isIntoxicated);
        $this->assertSame('hospital_leave', $form->treatmentViolation);
        $this->assertSame('05.07.2026', $form->treatmentViolationDate);
        $this->assertNull($form->informWithUuid);
        $this->assertSame(
            '5f21c9a6-0000-4000-8000-000000000001',
            $form->relatesToTargetUuid,
            'The refining conclusion must point back at the one it replaces.',
        );
    }

    public function test_continuation_does_not_inherit_a_violation_from_the_previous_period(): void
    {
        $form = $this->makeForm();
        $form->prefill($this->previous(), true);

        $this->assertSame('15.07.2026', $form->eventPeriodStart);
        $this->assertSame('', $form->eventPeriodEnd);
        $this->assertSame('appends', $form->relatesToCode);
        $this->assertTrue($form->isAccident);
        $this->assertNull($form->treatmentViolation);
        $this->assertNull($form->treatmentViolationDate);
    }

    public function test_related_conclusions_preserve_the_care_recipient(): void
    {
        foreach ([false,true] as $continue) {
            $form = $this->makeForm();
            $form->subjectUuid = 'aaaaaaaa-0000-4000-8000-000000000001';
            $form->sectionFocusUuid = $form->subjectUuid;
            $form->prefill($this->previous('CHILD_CARE'), $continue);

            $this->assertSame('bbbbbbbb-0000-4000-8000-000000000002', $form->sectionFocusUuid);
        }
    }

    public function test_clarification_after_identification_keeps_the_current_patient_as_focus(): void
    {
        $form = $this->makeForm();
        $form->subjectUuid = 'aaaaaaaa-0000-4000-8000-000000000001';
        $form->sectionFocusUuid = $form->subjectUuid;
        $form->prefill($this->previous(), false);

        $this->assertSame($form->subjectUuid, $form->sectionFocusUuid);
    }

    public function test_payload_carries_every_field_the_payload_needs(): void
    {
        $form = $this->makeForm();
        $form->category = 'SICKNESS';
        $form->subjectUuid = '52b504c7-0177-4078-834b-52d89154081c';
        $form->encounterUuid = 'e39ee5ae-2644-4f04-8e64-bb359866e907';
        $form->sectionFocusUuid = '52b504c7-0177-4078-834b-52d89154081c';
        $form->eventPeriodStart = '01.08.2026';
        $form->eventPeriodEnd = '10.08.2026';
        $form->isAccident = true;
        $form->relatesToTargetUuid = '7cc4498e-ff06-4415-a1d6-d762d3d15e1f';
        $form->relatesToCode = 'replaces';
        $form->treatmentViolation = 'hospital_leave';
        $form->treatmentViolationDate = '04.08.2026';

        $payload = objectMapper()->map($form, TempDisabilityData::class)->toArray();

        $this->assertSame('SICKNESS', $payload['category']['coding'][0]['code']);
        $this->assertSame('2026-08-01T00:00:01Z', $payload['event'][0]['period']['start']);
        $this->assertTrue(collect($payload['extension'])->firstWhere('valueCode', 'IS_ACCIDENT')['valueBoolean']);
        $draft = objectMapper()->map($form, CompositionData::class);
        $this->assertCount(1, $draft->event);
        $this->assertSame($payload['event'][0]['code']['coding'], $draft->event[0]->code->toArray()['coding']);
        $this->assertSame($payload['event'][0]['period'], $draft->event[0]->period);
        $this->assertCount(1, $draft->relatesTo);
        $this->assertSame($payload['relatesTo']['targetIdentifier']['value'], $draft->relatesTo[0]->targetIdentifier->value);
        $this->assertNull($draft->relatesTo[0]->targetIdentifier->type->text);
        $this->assertSame($payload['relatesTo']['code'], $draft->relatesTo[0]->code);
        $this->assertSame('2026-08-04', $draft->treatmentViolationDate);
        $this->assertTrue($draft->isAccident);
        $this->assertFalse($draft->isIntoxicated);
        $this->assertNotContains('IS_INTOXICATED', array_column($payload['extension'], 'valueCode'));

        $form->treatmentViolation = null;
        $corrected = objectMapper()->map($form, CompositionData::class);
        $this->assertNull($corrected->treatmentViolationDate, 'A date excluded by validation must not survive a cleared violation.');
    }

    private function makeForm(): CompositionTempDisabilityForm
    {
        return new CompositionTempDisabilityForm(new class extends Component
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
            'type' => 'TEMP_DISABILITY',
            'category' => 'SICKNESS',
            'subjectUuid' => '52b504c7-0177-4078-834b-52d89154081c',
            'encounterUuid' => 'e39ee5ae-2644-4f04-8e64-bb359866e907',
            'sectionFocusUuid' => '52b504c7-0177-4078-834b-52d89154081c',
            'eventPeriodStart' => '01.08.2026',
            'eventPeriodEnd' => '10.08.2026',
            'isAccident' => false,
            'isIntoxicated' => false,
            'isForeignTreatment' => false,
            'isForceRenew' => false,
        ], $overrides);

        $form->fill($data);

        return Validator::make($form->all(), $form->rules());
    }
}
