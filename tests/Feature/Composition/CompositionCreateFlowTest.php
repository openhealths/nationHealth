<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Contracts\SignatureProvider;
use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionJobStatus;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Livewire\Composition\CompositionCreateTempDisability;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Relations\Speciality;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class CompositionCreateFlowTest extends TestCase
{
    use CompositionTestFixtures;
    use RefreshCompositionDatabase;

    private string $authorUuid;

    private string $subjectUuid;

    private array $encounter;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_creation_posts_an_unsigned_composition_and_starts_the_job(): void
    {
        $component = $this->readyToSubmit();

        $this->fakeCreation();

        $this->followCompositionRedirect($component->call('create'))
            ->assertSet('asyncJobId', 'job-1')
            ->assertSet('asyncJobStatus', CompositionJobStatus::PENDING->value)
            ->assertSet('showSignatureModal', false)
            ->assertDontSeeHtml('wire:click="create"')->assertSeeHtml('wire:click="checkStatus"')->assertDontSeeHtml('wire:poll');

        Http::assertSent(static function ($request): bool {
            if (!str_ends_with($request->url(), '/composition')) {
                return false;
            }

            $body = $request->data();

            return data_get($body, 'type.coding.0.code') === 'TEMP_DISABILITY'
                && !array_key_exists('data', $body);
        });
    }

    /**
     * TV 3.8.2.6 — the category list is filtered in the UI, but the action is a public
     * endpoint and has to refuse the excluded categories itself.
     */
    public function test_an_unidentified_patient_cannot_be_issued_a_forbidden_category(): void
    {
        $this->fakeSignatureService();

        $component = $this->readyToSubmit();

        $component->set('form.category', CompositionCategory::PREGNANCY->value)
            ->call('create')
            ->assertHasErrors('form.category')
            ->assertNoRedirect();
    }

    /**
     * TV 3.8.2.6.1 — the no-ERLN warning has to be acknowledged, not merely displayed.
     */
    public function test_the_unidentified_erln_warning_must_be_acknowledged_before_submitting(): void
    {
        $this->fakeSignatureService();

        $component = $this->readyToSubmit(acknowledgeErln: false);

        $component->call('create')
            ->assertHasErrors('form.acknowledgedUnidentifiedErln')
            ->assertNoRedirect()
            ->assertSet('asyncJobId', null);

        $this->fakeCreation();

        $this->followCompositionRedirect($component->call('acknowledgeUnidentifiedErln')->call('create')->assertHasNoErrors())
            ->assertSet('asyncJobId', 'job-1')
            ->assertDontSeeHtml('wire:click="save"')->assertSet('asyncJobStatus', 'PENDING');
    }

    /**
     * TV 3.8.1.4.4 / 3.8.2.4.4 — an authentication method must come from the list eHealth
     * returned for this person, otherwise any UUID would end up in INFORM_WITH.
     */
    public function test_an_authentication_method_outside_the_offered_list_is_refused(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();

        $encounterUuid = (string) Str::uuid();
        $offeredUuid = (string) Str::uuid();
        $encounter = $this->compositionEncounter($encounterUuid, $employee->uuid);

        $this->fakeEHealth([
            '*authentication_methods*' => Http::response(
                $this->eHealthBody([
                    ['id' => $offeredUuid, 'type' => 'OTP', 'phone_number' => '+380931111111'],
                    ['id' => (string) Str::uuid(), 'type' => 'OFFLINE', 'alias' => 'Other method'],
                    ['id' => (string) Str::uuid(), 'type' => 'THIRD_PERSON', 'value' => (string) Str::uuid(),
                        'confidant_person' => ['phones' => ['number' => '+380672222222']]],
                ]),
                200,
            ),
            ...$this->encounterRoutes([$encounter]),
        ]);

        $component = Livewire::test(CompositionCreateTempDisability::class, [
            'legalEntity' => $legalEntity,
            'person' => $person,
        ])
            ->call('selectEncounter', $encounterUuid)
            ->assertSet('authMethods.2.phone_number', '+38067*****22')->assertDontSee('+380672222222');

        $component->call('selectAuthMethod', (string) Str::uuid())
            ->assertHasErrors('form.informWithUuid')
            ->assertSet('form.informWithUuid', null)
            ->assertSet('isReadyToSave', false);

        $component->call('selectAuthMethod', $offeredUuid)
            ->assertSet('form.informWithUuid', $offeredUuid)
            ->assertSet('isReadyToSave', true)
            ->assertSee(__('compositions.create_temp_disability.auth_method_sms_timing'));

        $this->fakeEHealth($this->encounterRoutes([$encounter]) + [
            '*authentication_methods*' => Http::response($this->eHealthBody([
                ['id' => $offeredUuid, 'type' => 'OTP', 'phone_number' => '+380931111111'],
            ])),
            '*/composition' => Http::response(['id' => 'otp-job', 'status' => 'PENDING']),
        ]);
        $component->call('create')->assertHasNoErrors();
        Livewire::withQueryParams(['job' => 'otp-job'])->test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->assertSee('+38093*****11')->assertDontSee('+380931111111')->assertDontSee('Other method')
            ->assertDontSeeHtml('wire:click="skipAuthMethod"');
        $this->assertCount(1, Http::recorded(fn($request) => $request->method() === 'POST'));
    }

    public function test_submission_checks_the_encounter_period_and_preperson_restrictions_before_creating_a_job(): void
    {
        $component = $this->readyToSubmit();
        $component->set('form.isForeignTreatment', true)->call('create')->assertHasErrors('form.isForeignTreatment')
            ->set('form.isForeignTreatment', false)->set('form.eventPeriodStart', '28.08.2026')->call('create')
            ->assertHasErrors('form.guard')->assertSee(__('compositions.errors.period_restricted', ['delay' => 7, 'limit' => 30]))
            ->set('form.eventPeriodStart', '01.09.2026')->set('form.eventPeriodEnd', '01.10.2026')->call('create')
            ->assertHasErrors('form.guard')->assertSee(__('compositions.errors.period_restricted', ['delay' => 7, 'limit' => 30]));
        $this->travel(8)->days();
        $component->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.encounter_restricted', ['days' => 7]));
        Http::assertNotSent(fn($request) => $request->method() === 'POST');
    }

    public function test_encounter_cutoff_uses_the_kyiv_day_for_offset_free_utc_values(): void
    {
        $component = $this->readyToSubmit();
        // The earliest eligible local day is August 29, seven days before September 5.
        $this->encounter['period']['start'] = '2026-08-28 20:59:59';
        $this->fakeCreation();
        $component->call('create')->assertHasErrors('form.guard');
        Http::assertNotSent(fn($request) => $request->method() === 'POST');

        $this->encounter['period']['start'] = '2026-08-28 21:00:00';
        $this->fakeCreation();
        $component->call('create')->assertHasNoErrors()->assertRedirect();
    }

    public function test_a_changed_encounter_or_episode_blocks_submission_before_reserving_a_job(): void
    {
        $component = $this->readyToSubmit();
        $encounter = $this->encounter;
        $otherPerformer = $otherEpisode = $encounter;
        $otherPerformer['performer']['identifier']['value'] = (string) Str::uuid();
        $otherEpisode['episode']['identifier']['value'] = (string) Str::uuid();
        foreach ([$otherPerformer, $otherEpisode, array_replace($encounter, ['status' => 'entered-in-error'])] as $changed) {
            $this->fakeEncounters([$changed]);
            $component->call('create')->assertHasErrors('form.guard')->assertNoRedirect();
            Http::assertNotSent(fn($request) => $request->method() === 'POST');
        }

        $outside = $this->episodeForEncounter($encounter, (string) Str::uuid());
        $this->fakeEHealth([
            '*/encounters/*' => Http::response($this->eHealthBody($encounter)),
            '*/episodes/*' => Http::response($this->eHealthBody($outside)),
        ]);
        $component->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.encounter_not_selectable'));
        Http::assertNotSent(fn($request) => $request->method() === 'POST');
        Bus::assertNothingBatched();
    }

    public function test_unknown_age_blocks_a_restricted_category_but_allows_a_local_draft(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $person->update(['birth_date' => null]);
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter['id'])->call('skipAuthMethod')
            ->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.ineligible_subject'))
            ->call('save')->assertHasNoErrors()->assertRedirect();
        Http::assertNotSent(fn($request) => $request->method() === 'POST');
        Bus::assertNothingBatched();
    }

    public function test_pregnancy_checks_the_position_official_speciality_and_patient_before_submission(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $encounter = $this->compositionEncounter((string) Str::uuid(), $employee->uuid);
        $this->fakeEncounters([$encounter]);
        $component = Livewire::test(CompositionCreateTempDisability::class, compact('legalEntity', 'person'))
            ->call('selectEncounter', $encounter['id'])->call('skipAuthMethod')->set('form.category', 'PREGNANCY')
            ->set('form.eventPeriodEnd', today()->addDays(55)->format(config('app.date_format')))
            ->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.author_position'));
        $employee->update(['position' => 'P34']);
        $speciality = Speciality::factory()->for($employee, 'specialityable')->create(['speciality' => 'NEONATOLOGY']);
        $component->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.author_speciality'));
        $speciality->update(['speciality_officio' => false]);
        $person->update(['gender' => 'MALE']);
        $component->call('create')->assertHasErrors('form.guard')->assertSee(__('compositions.errors.ineligible_subject'));
        Http::assertNotSent(fn($request) => $request->method() === 'POST');
    }

    public function test_a_pregnancy_period_outside_the_configuration_is_refused(): void
    {
        $this->travelTo('2026-09-05 12:00:00');
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $employee->update(['position' => 'P34']);

        $encounterUuid = (string) Str::uuid();

        $this->encounter = $this->compositionEncounter($encounterUuid, $employee->uuid);
        $this->fakeEncounters([$this->encounter]);

        $component = Livewire::test(CompositionCreateTempDisability::class, [
            'legalEntity' => $legalEntity,
            'person' => $person,
        ])
            ->call('selectEncounter', $encounterUuid)
            ->call('skipAuthMethod')
            ->set('form.category', CompositionCategory::PREGNANCY->value)
            ->set('form.eventPeriodStart', '01.09.2026')
            ->assertSet('pregnancyPeriodOptions.126', '04.01.2027')
            ->set('form.eventPeriodEnd', '04.01.2027')
            ->set('form.eventPeriodStart', '02.09.2026')
            ->assertSet('form.eventPeriodEnd', '')
            ->assertSet('pregnancyPeriodOptions.126', '05.01.2027')
            ->set('form.eventPeriodStart', '01.09.2026')
            ->set('form.eventPeriodEnd', '10.09.2026');

        $component->call('create')
            ->assertHasErrors('form.guard')
            ->assertNoRedirect()
            ->assertSet('asyncJobId', null);

        // 126 days counted from 01.09.2026 inclusive ends on 04.01.2027.
        $this->fakeCreation();

        $this->followCompositionRedirect($component->set('form.eventPeriodEnd', '04.01.2027')->call('create')->assertHasNoErrors())
            ->assertSet('asyncJobId', 'job-1')
            ->assertDontSeeHtml('wire:click="save"')->assertSet('asyncJobStatus', 'PENDING');
    }

    /**
     * TV 3.8.2.5.4 — an unreachable configuration must block the conclusion, not fall
     * back to a free date the doctor believes MIS approved.
     */
    public function test_a_pregnancy_conclusion_is_blocked_when_the_configuration_cannot_be_read(): void
    {
        config(['composition.pregnancy.new' => []]);
        $this->travelTo('2026-09-05 12:00:00');
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();
        $employee->update(['position' => 'P34']);

        $encounterUuid = (string) Str::uuid();

        $this->fakeEncounters([$this->compositionEncounter($encounterUuid, $employee->uuid)]);

        Livewire::test(CompositionCreateTempDisability::class, [
            'legalEntity' => $legalEntity,
            'person' => $person,
        ])
            ->call('selectEncounter', $encounterUuid)
            ->call('skipAuthMethod')
            ->set('form.category', CompositionCategory::PREGNANCY->value)
            ->set('form.eventPeriodStart', '01.09.2026')
            ->assertSee(__('compositions.errors.pregnancy_periods_unavailable'))
            ->assertSet('pregnancyPeriodOptions', [])
            ->set('form.eventPeriodEnd', '04.01.2027')
            ->call('create')
            ->assertHasErrors('form.guard')
            ->assertNoRedirect();
    }

    // TV 3.8.2.5–3.8.2.9: the draft must be read back from eHealth before it can be signed.
    public function test_create_poll_read_sign_and_poll_again_ends_in_a_signed_conclusion(): void
    {
        $this->fakeSignatureService('signed-composition');

        $compositionUuid = (string) Str::uuid();
        $component = $this->readyToSubmit(scopes: [
            'composition:create',
            'composition:read',
            'composition:search',
            'composition:sign',
        ]);
        $encounterUuid = $component->get('form.encounterUuid');
        $episodeUuid = $component->get('selectedEncounter.episodeUuid');

        $this->fakeCreation([
            '*/composition/job/*' => Http::response([
                'data' => [
                    'status' => 'DONE',
                    'links' => [['href' => "/composition/$compositionUuid"]],
                ],
            ], 200),
            '*/sign' => Http::response(
                ['data' => ['id' => 'job-2', 'status' => 'PENDING']],
                200,
            ),
            '*integrationData*' => Http::response($this->eHealthBody([]), 200),
            '*' => Http::response([
                'data' => $this->compositionPayload($compositionUuid, $encounterUuid, CompositionStatus::PRELIMINARY),
            ], 200),
        ]);

        $component = $this->followCompositionRedirect($component->call('create'));
        $this->compositionJob('job-1')->handle();
        $component->dispatch('composition-submission-updated')
            ->assertSet('compositionUuid', $compositionUuid)
            ->assertSeeHtml('wire:click="openSigningModal"')
            ->assertSee(__('compositions.create_temp_disability.created'))
            ->assertSeeHtml('href="' . route('prepersons.compositions.temp-disability.create', [legalEntity(), $component->get('prepersonId')]) . '"')
            ->assertSee('alert-message fixed top-6 right-2', false)
            ->assertDontSee('status-alert-green', false)
            ->assertNotDispatched('flashMessage');

        Http::assertSent(static function ($request): bool {
            if (!str_ends_with($request->url(), '/composition') || str_contains($request->url(), '/job/')) {
                return false;
            }

            return data_get($request->data(), 'type.coding.0.code') === 'TEMP_DISABILITY'
                && !array_key_exists('data', $request->data());
        });

        $stored = Composition::whereUuid($compositionUuid)->first();
        $this->assertNotNull($stored, 'The conclusion is mirrored locally once eHealth returns it.');
        $this->assertSame(CompositionStatus::PRELIMINARY, $stored->status);
        $this->assertSame($episodeUuid, $stored->episodeOfCareUuid);
        $this->assertSame('job-1', $stored->latestSubmission->remoteJobId);
        $this->assertSame('DONE', $stored->latestSubmission->resultStatus);

        $this->assertSame($this->authorUuid, $stored->authorUuid);
        $this->assertTrue($stored->isSignable);

        $component->call('openSigningModal')
            ->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('key-container'), 'secret')
            ->assertHasNoErrors()
            ->assertSet('showSignatureModal', false);
        $component = $this->followCompositionRedirect($component);

        Http::assertSent(static fn($request): bool => str_contains($request->url(), '/sign')
            && $request->data() === ['data' => 'signed-composition']);

        app(SignatureProvider::class)->shouldHaveReceived('signData')
            ->withArgs(fn(array $payload): bool => $payload === $this->compositionPayload(
                $compositionUuid,
                $encounterUuid,
                CompositionStatus::PRELIMINARY,
            ))->once();

        $component
            ->assertSet('asyncJobId', 'job-2')
            ->assertDontSeeHtml('wire:click="openSigningModal"')->assertDontSeeHtml('wire:click="loadPrintForm"');
        $this->assertFalse($stored->isReviewable);
        $this->assertFalse($stored->isSignable);

        $this->fakeEHealth([
            '*/composition/job/*' => Http::response([
                'data' => ['status' => 'DONE', 'links' => [['href' => "/composition/$compositionUuid"]]],
            ], 200),
            '*integrationData*' => Http::response($this->eHealthBody([]), 200),
            '*' => Http::response([
                'data' => $this->compositionPayload($compositionUuid, $encounterUuid, CompositionStatus::FINAL),
            ], 200),
        ]);

        $this->compositionJob('job-2')->handle();
        $component->dispatch('composition-submission-updated')
            ->assertSee(__('compositions.create_temp_disability.signed', ['number' => 'ТН-0001']))
            ->assertDontSee('wire:click="openSigningModal"', false)
            ->assertSee('wire:click="loadPrintForm"', false)
            ->assertSee('alert-message fixed top-6 right-2', false)
            ->assertDontSee('status-alert-green', false)
            ->assertNotDispatched('flashMessage');

        $component->dispatch('composition-submission-updated')
            ->assertDontSee(__('compositions.create_temp_disability.signed', ['number' => 'ТН-0001']));

        $this->assertSame(
            CompositionStatus::FINAL,
            Composition::whereUuid($compositionUuid)->first()->status,
        );
        $stored->refresh();
        $this->assertSame(2, $stored->ehealthLinks()->count());
        $this->assertSame('job-2', $stored->latestSubmission->remoteJobId);
        $this->assertSame('DONE', $stored->latestSubmission->resultStatus);
    }

    public function test_repeated_submission_does_not_create_a_second_conclusion(): void
    {
        $component = $this->readyToSubmit();
        $this->fakeCreation();

        $view = $this->followCompositionRedirect($component->call('create'));
        $view->assertDontSeeHtml('wire:click="create"');
        $component->call('create')->assertNotFound();

        $this->assertCount(1, Http::recorded(
            static fn($request): bool
            => $request->method() === 'POST' && str_ends_with($request->url(), '/composition'),
        ));
    }

    public function test_done_job_can_resolve_the_conclusion_on_a_later_poll(): void
    {
        $component = $this->readyToSubmit();
        $this->fakeCreation([
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE']]),
            '*searchComposition*' => Http::response(['data' => []]),
        ]);
        $component = $this->followCompositionRedirect($component->call('create'));
        $job = $this->compositionJob('job-1');
        $job->handle();
        $job->assertReleased(5);
        $this->assertSame('DONE', $job->operation->fresh()->job->response_data['status']);

        $component->dispatch('composition-submission-updated')
            ->assertSet('compositionUuid', null)
            ->assertSet('asyncJobStatus', 'PENDING');

        $uuid = (string) Str::uuid();
        $payload = $this->compositionPayload($uuid, $component->get('form.encounterUuid'), CompositionStatus::PRELIMINARY);
        $payload['date'] = now()->addMinute()->toIso8601String();
        $this->fakeEHealth([
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE']]),
            '*searchComposition*' => Http::response(['data' => [$payload]]),
            "*/composition/$uuid/episode/*" => Http::sequence()
                ->push(array_replace($payload, ['date' => now()->subWeek()->toIso8601String()]))
                ->push(array_replace($payload, ['category' => ['coding' => [['code' => 'PREGNANCY']]]]))
                ->push($payload),
        ]);

        foreach (['old document', 'different category'] as $reason) {
            $job = $this->compositionJob('job-1');
            $job->handle();
            $job->assertReleased(5);
            $this->assertNull($job->operation->fresh()->composition->uuid, $reason);
        }
        $this->compositionJob('job-1')->handle();
        $component->dispatch('composition-submission-updated')
            ->assertSet('compositionUuid', $uuid)
            ->assertSeeHtml('wire:click="loadPrintForm"')
            ->assertSet('asyncJobErrors', []);
    }

    public function test_a_done_job_does_not_select_the_latest_of_multiple_search_matches(): void
    {
        $component = $this->readyToSubmit();
        $encounterUuid = $component->get('form.encounterUuid');
        $first = $this->compositionPayload((string) Str::uuid(), $encounterUuid, CompositionStatus::PRELIMINARY);
        $latest = $this->compositionPayload((string) Str::uuid(), $encounterUuid, CompositionStatus::PRELIMINARY);
        $latest['date'] = '2026-09-01T11:00:00Z';
        $this->fakeCreation([
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE']]),
            '*searchComposition*' => Http::response(['data' => [$first, $latest]]),
            '*integrationData*' => Http::response(['data' => []]),
            '*' => Http::response(['data' => $latest]),
        ]);

        $component = $this->followCompositionRedirect($component->call('create'));
        $job = $this->compositionJob('job-1');
        $job->handle();
        $job->assertReleased();
        $this->assertSame('DONE', $job->operation->fresh()->job->response_data['status']);

        $component->dispatch('composition-submission-updated')
            ->assertSet('compositionUuid', null)
            ->assertDontSeeHtml('wire:click="save"')
            ->assertSet('asyncJobStatus', 'PENDING')
            ->assertDontSeeHtml('wire:poll')
            ->assertDontSeeHtml('wire:click="openSigningModal"');
        $this->assertSame(CompositionStatus::DRAFT, Composition::sole()->status);
        Http::assertNotSent(static fn($request): bool => str_contains($request->url(), '/episode/'));
    }

    public function test_pending_creation_shows_its_status_and_ignores_unavailable_review_actions(): void
    {
        $component = $this->readyToSubmit();
        $this->fakeCreation();

        $this->followCompositionRedirect($component->call('create'))
            ->assertSee('Очікує обробки')
            ->assertDontSee('Статус: PENDING')
            ->call('loadPrintForm')->assertOk()->assertSet('showPrintModal', false)
            ->call('openSigningModal')->assertOk()->assertSet('showSignatureModal', false)
            ->call('sign')->assertOk()->assertSet('asyncJobStatus', 'PENDING');
        Http::assertSentCount(3);
    }

    public function test_done_job_with_unreadable_details_can_retry_without_creating_another_conclusion(): void
    {
        $component = $this->readyToSubmit();
        $uuid = (string) Str::uuid();
        $this->fakeCreation([
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE', 'links' => [['href' => "/composition/$uuid"]]]]),
            '*' => Http::response(['status' => 'PRELIMINARY']),
        ]);

        $component = $this->followCompositionRedirect($component->call('create'));
        $job = $this->compositionJob('job-1');
        try {
            $job->handle();
            $this->fail('Incomplete composition details must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
        $this->assertSame('DONE', $job->operation->fresh()->job->response_data['status']);
        $this->assertSame(CompositionStatus::DRAFT, Composition::sole()->status);
        $component->dispatch('composition-submission-updated')
            ->assertSet('asyncJobStatus', 'PENDING')
            ->assertDontSeeHtml('wire:click="save"')
            ->assertDontSee(__('compositions.create_temp_disability.job_failed'))
            ->assertDontSeeHtml('wire:poll');

        $this->assertCount(1, Http::recorded(static fn($request): bool => $request->method() === 'POST'));
        $payload = $this->compositionPayload($uuid, $component->get('form.encounterUuid'), CompositionStatus::PRELIMINARY);
        $this->fakeEHealth([
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE']]),
            '*integrationData*' => Http::response(['data' => []]),
            '*searchComposition*' => Http::response(['data' => [$payload]]),
            '*' => Http::response(['data' => $payload]),
        ]);

        $this->compositionJob('job-1')->handle();
        $component->dispatch('composition-submission-updated')
            ->assertSet('compositionUuid', $uuid)
            ->assertSeeHtml('wire:click="loadPrintForm"')
            ->assertSet('asyncJobErrors', []);
        Http::assertNotSent(static fn($request): bool => $request->method() === 'POST');
    }

    public function test_exhausted_polling_stops_the_spinner_and_preserves_the_pending_submission(): void
    {
        $component = $this->readyToSubmit();
        $this->fakeCreation([
            '*/composition/job/*' => Http::response([], 503),
        ]);

        Notification::fake();
        $component = $this->followCompositionRedirect($component->call('create'));
        $job = $this->compositionJob('job-1');
        try {
            $job->handle();
            $this->fail('An unavailable job status must trigger a queue retry.');
        } catch (EHealthResponseException $exception) {
            $this->assertSame(503, $exception->getCode());
            $this->assertSame('PENDING', $job->operation->fresh()->resultStatus);
            // Simulate the worker exhausting its retries.
            $job->failed($exception);
        }

        $component->dispatch('composition-submission-updated')
            ->assertSet('asyncJobStatus', 'PENDING')
            ->assertSet('asyncJobErrors', [__('compositions.errors.polling_suspended')])
            ->assertDontSee(__('compositions.create_temp_disability.restart'))
            ->assertDontSeeHtml('wire:poll');

        Bus::fake();
        $user = auth()->user();
        $user->revokePermissionTo('composition:search');
        $this->actingAs($user->fresh());
        $component->call('recoverSubmission')->assertOk()->assertSet('canRecover', false)
            ->assertSee(__('compositions.errors.recovery_not_allowed'));
        Bus::assertNothingBatched();
        $this->assertTrue($job->operation->fresh()->isSuspended);
    }

    private function compositionPayload(
        string $uuid,
        string $encounterUuid,
        CompositionStatus $status,
    ): array {
        return [
            'identifier' => ['value' => $uuid], 'subject' => ['value' => $this->subjectUuid],
            'section' => ['focus' => ['value' => $this->subjectUuid]],
            'author' => ['value' => $this->authorUuid],
            'status' => $status->value,
            'title' => 'ТН-0001',
            'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => CompositionType::TEMP_DISABILITY->value]]],
            'category' => ['coding' => [['system' => 'COMPOSITION_CATEGORIES', 'code' => CompositionCategory::SICKNESS->value]]],
            'encounter' => ['value' => $encounterUuid],
            'event' => [['period' => ['start' => '2026-09-01T00:00:01Z', 'end' => '2026-09-05T20:59:59Z']]],
            'date' => '2026-09-01T10:00:00Z',
        ];
    }

    private function fakeCreation(array $routes = []): void
    {
        $this->fakeEHealth($this->encounterRoutes([$this->encounter]) + [
            '*/composition' => Http::response(['data' => ['id' => 'job-1', 'status' => 'PENDING']]),
        ] + $routes);
    }

    private function readyToSubmit(
        bool $acknowledgeErln = true,
        array $scopes = ['composition:create', 'composition:read', 'composition:search'],
    ): \Livewire\Features\SupportTesting\Testable {
        $this->travelTo('2026-09-05 12:00:00');
        ['employee' => $employee, 'legalEntity' => $legalEntity] = $this->compositionFixture(scopes: $scopes);

        $this->authorUuid = $employee->uuid;
        $preperson = $this->compositionPreperson();
        $this->subjectUuid = $preperson->uuid;

        $encounterUuid = (string) Str::uuid();
        $episodeUuid = (string) Str::uuid();

        $this->encounter = $this->compositionEncounter($encounterUuid, $employee->uuid, $episodeUuid);
        $this->fakeEncounters([$this->encounter]);

        $component = Livewire::test(CompositionCreateTempDisability::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $preperson,
        ])
            ->call('selectEncounter', $encounterUuid)
            ->call('skipAuthMethod')
            ->set('form.category', CompositionCategory::SICKNESS->value)
            ->set('form.eventPeriodStart', '01.09.2026')
            ->set('form.eventPeriodEnd', '05.09.2026');

        if ($acknowledgeErln) {
            $component->call('acknowledgeUnidentifiedErln');
        }

        return $component;
    }
}
