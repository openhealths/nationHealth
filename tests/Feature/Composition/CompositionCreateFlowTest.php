<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Contracts\SignatureProvider;
use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionJobStatus;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Livewire\Composition\CompositionTempDisabilityCreate;
use App\Models\MedicalEvents\Sql\Composition;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The create half of a disability conclusion (TV 3.8.2.5 – 3.8.2.9).
 *
 * These cover what the audit of PR #645 found broken or merely suggested by the UI: the
 * conclusion has to be KEP-signed before it is sent at all, and the rules the form
 * expresses have to survive a direct call to the Livewire action.
 */
class CompositionCreateFlowTest extends TestCase
{
    use CompositionTestFixtures;
    use RefreshCompositionDatabase;

    /** eHealth UUID of the employee the wizard authors as. */
    private string $authorUuid = '';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    /**
     * createComposition takes the unsigned compositionRequest; KEP is only for sign/cancel.
     */
    public function test_reviewing_the_details_posts_the_composition_request_and_starts_the_job(): void
    {
        $component = $this->readyToSubmit();

        $this->fakeEHealth([
            '*/composition' => Http::response(['data' => ['id' => 'job-1', 'status' => 'PENDING']], 200),
            '*' => Http::response($this->eHealthBody([]), 200),
        ]);

        $component->call('reviewDetails')
            ->assertSet('asyncJobId', 'job-1')
            ->assertSet('asyncJobStatus', CompositionJobStatus::PENDING->value)
            ->assertSet('showSignatureModal', false)
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_AWAITING_JOB);

        Http::assertSent(static function ($request): bool {
            if (!str_ends_with($request->url(), '/composition')) {
                return false;
            }

            $body = $request->data();

            return data_get($body, 'type.coding.0.code') === 'TEMP_DISABILITY'
                && !array_key_exists('data', $body);
        });
    }

    public function test_missing_fhir_storage_blocks_submission_before_esoz_request(): void
    {
        $component = $this->readyToSubmit();
        $this->assertSame('testing', \Illuminate\Support\Facades\DB::connection()->getDatabaseName());
        \Illuminate\Support\Facades\Schema::table('compositions', static function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->dropColumn('date');
        });
        Http::fake();

        $component->call('submitComposition')
            ->assertHasErrors('form.guard')
            ->assertSet('asyncJobId', null)
            ->assertSee(__('compositions.errors.storage_update_required'));

        Http::assertNothingSent();
    }

    public function test_the_wizard_exposes_submit_composition(): void
    {
        $this->assertTrue(
            method_exists(CompositionTempDisabilityCreate::class, 'submitComposition'),
            'The details step submits via submitComposition without a KEP dialog.'
        );
    }

    public function test_submitting_sends_the_unsigned_payload_and_starts_polling_the_job(): void
    {
        $component = $this->readyToSubmit();

        $this->fakeEHealth([
            '*/composition' => Http::response(['data' => ['id' => 'job-1', 'status' => 'PENDING']], 200),
            '*' => Http::response($this->eHealthBody([]), 200),
        ]);

        $component->call('submitComposition')
            ->assertSet('asyncJobId', 'job-1')
            ->assertSet('asyncJobStatus', CompositionJobStatus::PENDING->value)
            ->assertSet('showSignatureModal', false)
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_AWAITING_JOB);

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
            ->call('reviewDetails')
            ->assertHasErrors('form.category')
            ->assertSet('showSignatureModal', false);

        // The same rule holds when the action is invoked directly rather than through
        // the details step, which is what makes it a guard rather than a UI affordance.
        $component->call('submitComposition')
            ->assertHasErrors('form.category')
            ->assertSet('asyncJobId', null);
    }

    /**
     * TV 3.8.2.6.1 — the no-ERLN warning has to be acknowledged, not merely displayed.
     */
    public function test_the_unidentified_erln_warning_must_be_acknowledged_before_submitting(): void
    {
        $this->fakeSignatureService();

        $component = $this->readyToSubmit(acknowledgeErln: false);

        $component->call('reviewDetails')
            ->assertHasErrors('form.guard')
            ->assertSet('showSignatureModal', false)
            ->assertSet('asyncJobId', null);

        $this->fakeEHealth([
            '*/composition' => Http::response(['data' => ['id' => 'job-1', 'status' => 'PENDING']], 200),
            '*' => Http::response($this->eHealthBody([]), 200),
        ]);

        $component->call('acknowledgeUnidentifiedErln')
            ->call('reviewDetails')
            ->assertHasNoErrors()
            ->assertSet('asyncJobId', 'job-1')
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_AWAITING_JOB);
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

        $this->fakeEHealth([
            '*authentication_methods*' => Http::response(
                $this->eHealthBody([['id' => $offeredUuid, 'type' => 'OTP', 'phone_number' => '+380931111111']]),
                200
            ),
            '*' => Http::response(
                $this->eHealthBody([$this->compositionEncounter($encounterUuid, $employee->uuid)]),
                200
            ),
        ]);

        // Livewire's test helper does not route-model-bind a Person mount parameter, so
        // the component is mounted on a preperson and then pointed at the identified
        // person, which is all the authentication step reads.
        $component = Livewire::test(CompositionTempDisabilityCreate::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $this->compositionPreperson(),
        ])
            ->set('form.isUnidentified', false)
            ->set('form.sectionFocusUuid', $person->uuid)
            ->call('selectEncounter', $encounterUuid);

        $component->call('selectAuthMethod', (string) Str::uuid())
            ->assertHasErrors('form.informWithUuid')
            ->assertSet('form.informWithUuid', null)
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_AUTH_METHOD);

        $component->call('selectAuthMethod', $offeredUuid)
            ->assertSet('form.informWithUuid', $offeredUuid)
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_DETAILS);
    }

    /**
     * TV 3.8.2.5.4 — a pregnancy period has to be one eHealth publishes, and an
     * unreachable configuration blocks the conclusion rather than letting any date pass.
     */
    public function test_a_pregnancy_period_outside_the_configuration_is_refused(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();

        $encounterUuid = (string) Str::uuid();

        $this->fakeEHealth([
            '*composition_configurations*' => Http::response($this->eHealthBody([
                [
                    'name' => 'EMAL_VALIDATION_PREGNANCY_NEW_COMPOSITION_ALLOWED_PERIODS',
                    'value' => [126, 140],
                ],
            ]), 200),
            '*authentication_methods*' => Http::response($this->eHealthBody([]), 200),
            '*' => Http::response(
                $this->eHealthBody([$this->compositionEncounter($encounterUuid, $employee->uuid)]),
                200
            ),
        ]);

        $component = Livewire::test(CompositionTempDisabilityCreate::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $this->compositionPreperson(),
        ])
            ->set('form.isUnidentified', false)
            ->set('form.sectionFocusUuid', $person->uuid)
            ->call('selectEncounter', $encounterUuid)
            ->call('skipAuthMethod')
            ->set('form.category', CompositionCategory::PREGNANCY->value)
            ->set('form.eventPeriodStart', '01.09.2026')
            ->set('form.eventPeriodEnd', '10.09.2026');

        $component->call('reviewDetails')
            ->assertHasErrors('form.guard')
            ->assertSet('showSignatureModal', false)
            ->assertSet('asyncJobId', null);

        // 126 days counted from 01.09.2026 inclusive ends on 04.01.2027.
        $this->fakeEHealth([
            '*composition_configurations*' => Http::response($this->eHealthBody([
                [
                    'name' => 'EMAL_VALIDATION_PREGNANCY_NEW_COMPOSITION_ALLOWED_PERIODS',
                    'value' => [126, 140],
                ],
            ]), 200),
            '*/composition' => Http::response(['data' => ['id' => 'job-1', 'status' => 'PENDING']], 200),
            '*' => Http::response($this->eHealthBody([]), 200),
        ]);

        $component->set('form.eventPeriodEnd', '04.01.2027')
            ->call('reviewDetails')
            ->assertHasNoErrors()
            ->assertSet('asyncJobId', 'job-1')
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_AWAITING_JOB);
    }

    /**
     * TV 3.8.2.5.4 — an unreachable configuration must block the conclusion, not fall
     * back to a free date the doctor believes MIS approved.
     */
    public function test_a_pregnancy_conclusion_is_blocked_when_the_configuration_cannot_be_read(): void
    {
        ['employee' => $employee, 'legalEntity' => $legalEntity, 'person' => $person] = $this->compositionFixture();

        $encounterUuid = (string) Str::uuid();

        $this->fakeEHealth([
            '*composition_configurations*' => Http::response(['error' => 'unavailable'], 500),
            '*authentication_methods*' => Http::response($this->eHealthBody([]), 200),
            '*' => Http::response(
                $this->eHealthBody([$this->compositionEncounter($encounterUuid, $employee->uuid)]),
                200
            ),
        ]);

        Livewire::test(CompositionTempDisabilityCreate::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $this->compositionPreperson(),
        ])
            ->set('form.isUnidentified', false)
            ->set('form.sectionFocusUuid', $person->uuid)
            ->call('selectEncounter', $encounterUuid)
            ->call('skipAuthMethod')
            ->set('form.category', CompositionCategory::PREGNANCY->value)
            ->set('form.eventPeriodStart', '01.09.2026')
            ->set('form.eventPeriodEnd', '04.01.2027')
            ->call('reviewDetails')
            ->assertHasErrors('form.guard')
            ->assertSet('showSignatureModal', false);
    }

    /**
     * The end-to-end lifecycle: unsigned create, job polling, read-back, KEP sign, and the
     * refreshed FINAL copy (TV 3.8.2.5 → 3.8.2.9).
     *
     * @return void
     */
    public function test_create_poll_read_sign_and_poll_again_ends_in_a_signed_conclusion(): void
    {
        $this->fakeSignatureService('signed-composition');

        $compositionUuid = (string) Str::uuid();
        // Signing the draft is part of this flow, so the author needs the sign scope too.
        $component = $this->readyToSubmit(scopes: [
            'composition:create',
            'composition:read',
            'composition:search',
            'composition:sign',
        ]);
        $encounterUuid = $component->get('form.encounterUuid');
        $episodeUuid = $component->get('episodeUuid');

        $this->fakeEHealth([
            '*/composition' => Http::response(['data' => ['id' => 'job-1', 'status' => 'PENDING']], 200),
            '*/composition/job/*' => Http::response([
                'data' => [
                    'status' => 'DONE',
                    'links' => [['href' => "/composition/$compositionUuid"]],
                ],
            ], 200),
            '*/sign' => Http::response(
                ['data' => ['id' => 'job-2', 'status' => 'PENDING']],
                200
            ),
            '*integrationData*' => Http::response($this->eHealthBody([]), 200),
            '*' => Http::response([
                'data' => $this->compositionPayload($compositionUuid, $encounterUuid, CompositionStatus::PRELIMINARY),
            ], 200),
        ]);

        $component->call('submitComposition');
        $this->compositionJob('job-1')->handle();
        $component->call('pollAsyncJob')
            ->assertSet('compositionUuid', $compositionUuid)
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_REVIEW)
            ->assertSee(__('compositions.create_temp_disability.created'))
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
        $this->assertSame('job-1', $stored->latestOperation->remoteJobId);
        $this->assertSame('DONE', $stored->latestOperation->status);

        // Signing is only offered to the author, so the local row must carry them.
        $author = \App\Models\MedicalEvents\Sql\Identifier::create(['value' => $this->authorUuid]);
        $stored->update(['author_id' => $author->id]);

        $component->set('compositionDetail.title', 'Forged client data');

        $component->call('openSigningModal')
            ->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('key-container'), 'secret')
            ->assertHasNoErrors()
            ->assertSet('showSignatureModal', false);

        Http::assertSent(static fn ($request): bool => str_contains($request->url(), '/sign'));
        Http::assertSent(static fn ($request): bool => str_contains($request->url(), '/sign')
            && $request->data() === ['data' => 'signed-composition']);

        app(SignatureProvider::class)->shouldHaveReceived('signData')
            ->withArgs(fn (array $payload): bool => $payload === $this->compositionPayload(
                $compositionUuid,
                $encounterUuid,
                CompositionStatus::PRELIMINARY
            ))->once();

        $component
            ->assertSet('asyncJobId', 'job-2')
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_AWAITING_JOB);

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
        $component->call('pollAsyncJob')
            ->assertSee(__('compositions.create_temp_disability.signed', ['number' => 'ТН-0001']))
            ->assertSee('alert-message fixed top-6 right-2', false)
            ->assertDontSee('status-alert-green', false)
            ->assertNotDispatched('flashMessage');

        $component->call('pollAsyncJob')
            ->assertDontSee(__('compositions.create_temp_disability.signed', ['number' => 'ТН-0001']));

        $this->assertSame(
            CompositionStatus::FINAL,
            Composition::whereUuid($compositionUuid)->first()->status
        );
        $stored->refresh();
        $this->assertSame(2, $stored->operations()->count());
        $this->assertSame('job-2', $stored->latestOperation->remoteJobId);
        $this->assertSame('DONE', $stored->latestOperation->status);
    }

    /**
     * A disability conclusion as getComposition returns it.
     *
     * @return array<string, mixed>
     */
    public function test_repeated_submission_does_not_create_a_second_conclusion(): void
    {
        $component = $this->readyToSubmit();
        $this->fakeEHealth([
            '*/composition' => Http::response(['data' => ['id' => 'job-1', 'status' => 'PENDING']]),
        ]);

        $component->call('submitComposition')->call('submitComposition');

        $this->assertCount(1, Http::recorded(
            static fn ($request): bool =>
            $request->method() === 'POST' && str_ends_with($request->url(), '/composition')
        ));
    }

    /**
     * @return void
     */
    public function test_done_job_can_resolve_the_conclusion_on_a_later_poll(): void
    {
        $component = $this->readyToSubmit();
        $this->fakeEHealth([
            '*/composition' => Http::response(['data' => ['id' => 'job-1', 'status' => 'PENDING']]),
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE']]),
            '*searchComposition*' => Http::response(['data' => []]),
        ]);
        $component->call('submitComposition');
        $job = $this->compositionJob('job-1');
        $job->handle();
        $job->assertReleased();
        $this->assertSame('DONE', $job->operation->job->response_data['status']);

        $component->call('pollAsyncJob')
            ->assertSet('compositionUuid', null)
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_AWAITING_JOB);

        $uuid = (string) Str::uuid();
        $payload = $this->compositionPayload($uuid, $component->get('form.encounterUuid'), CompositionStatus::PRELIMINARY);
        $this->fakeEHealth([
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE']]),
            '*searchComposition*' => Http::response(['data' => [$payload]]),
            '*integrationData*' => Http::response(['data' => []]),
            '*' => Http::response(['data' => $payload]),
        ]);

        $this->compositionJob('job-1')->handle();
        $component->call('pollAsyncJob')
            ->assertSet('compositionUuid', $uuid)
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_REVIEW)
            ->assertSet('asyncJobErrors', []);
    }

    /**
     * @return void
     */
    public function test_a_done_job_does_not_select_the_latest_of_multiple_search_matches(): void
    {
        $component = $this->readyToSubmit();
        $encounterUuid = $component->get('form.encounterUuid');
        $first = $this->compositionPayload((string) Str::uuid(), $encounterUuid, CompositionStatus::PRELIMINARY);
        $latest = $this->compositionPayload((string) Str::uuid(), $encounterUuid, CompositionStatus::PRELIMINARY);
        $latest['date'] = '2026-09-01T11:00:00Z';
        $this->fakeEHealth([
            '*/composition' => Http::response(['data' => ['id' => 'job-1', 'status' => 'PENDING']]),
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE']]),
            '*searchComposition*' => Http::response(['data' => [$first, $latest]]),
            '*integrationData*' => Http::response(['data' => []]),
            '*' => Http::response(['data' => $latest]),
        ]);

        $component->call('submitComposition');
        $job = $this->compositionJob('job-1');
        $job->handle();
        $job->assertReleased();
        $this->assertSame('DONE', $job->operation->job->response_data['status']);

        $component->call('pollAsyncJob')
            ->assertSet('compositionUuid', null)
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_AWAITING_JOB)
            ->assertSet('asyncJobStatus', 'PENDING')
            ->assertSeeHtml('wire:poll.3s="pollAsyncJob"')
            ->assertDontSeeHtml('wire:click="openSigningModal"');
        $this->assertSame(0, Composition::count());
        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/episode/'));
    }

    public function test_pending_status_is_translated(): void
    {
        $component = $this->readyToSubmit();
        $this->fakeEHealth([
            '*/composition' => Http::response(['data' => ['id' => 'job-1', 'status' => 'PENDING']]),
        ]);

        $component->call('submitComposition')
            ->assertSee('Очікує обробки')
            ->assertDontSee('Статус: PENDING');
    }

    /**
     * @return void
     */
    public function test_done_job_with_unreadable_details_can_retry_without_creating_another_conclusion(): void
    {
        $component = $this->readyToSubmit();
        $uuid = (string) Str::uuid();
        $this->fakeEHealth([
            '*/composition' => Http::response(['data' => ['id' => 'job-1', 'status' => 'PENDING']]),
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE', 'links' => [['href' => "/composition/$uuid"]]]]),
            '*' => Http::response(['status' => 'PRELIMINARY']),
        ]);

        $component->call('submitComposition');
        $job = $this->compositionJob('job-1');
        try {
            $job->handle();
            $this->fail('Incomplete composition details must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
        $this->assertSame('DONE', $job->operation->job->response_data['status']);
        $this->assertSame(0, Composition::count());
        $component->call('pollAsyncJob')
            ->assertSet('asyncJobStatus', 'PENDING')
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_AWAITING_JOB)
            ->assertDontSee(__('compositions.create_temp_disability.job_failed'))
            ->assertSeeHtml('wire:poll.3s="pollAsyncJob"');

        $this->assertCount(1, Http::recorded(static fn ($request): bool => $request->method() === 'POST'));
        $payload = $this->compositionPayload($uuid, $component->get('form.encounterUuid'), CompositionStatus::PRELIMINARY);
        $this->fakeEHealth([
            '*/composition/job/*' => Http::response(['data' => ['status' => 'DONE']]),
            '*integrationData*' => Http::response(['data' => []]),
            '*searchComposition*' => Http::response(['data' => [$payload]]),
            '*' => Http::response(['data' => $payload]),
        ]);

        $this->compositionJob('job-1')->handle();
        $component->call('pollAsyncJob')
            ->assertSet('compositionUuid', $uuid)
            ->assertSet('step', CompositionTempDisabilityCreate::STEP_REVIEW)
            ->assertSet('asyncJobErrors', []);
        Http::assertNotSent(static fn ($request): bool => $request->method() === 'POST');
    }

    /**
     * @return void
     */
    public function test_an_unavailable_job_status_shows_a_retry_instead_of_an_endless_spinner(): void
    {
        $component = $this->readyToSubmit();
        $this->fakeEHealth([
            '*/composition' => Http::response(['data' => ['id' => 'job-1', 'status' => 'PENDING']]),
            '*/composition/job/*' => Http::response([], 503),
        ]);

        Notification::fake();
        $component->call('submitComposition');
        $job = $this->compositionJob('job-1');
        try {
            $job->handle();
            $this->fail('An unavailable job status must trigger a queue retry.');
        } catch (EHealthResponseException $exception) {
            $this->assertSame(503, $exception->getCode());
            $this->assertSame('PENDING', $job->operation->fresh()->status);
            // Simulate the worker exhausting its retries.
            $job->failed($exception);
        }

        $component->call('pollAsyncJob')
            ->assertSet('asyncJobStatus', 'FAILED')
            ->assertSet('asyncJobErrors', [__('compositions.errors.async_processing_failed')])
            ->assertSeeHtml('wire:click="restart"')
            ->assertDontSee('wire:poll.3s', false);
    }

    private function compositionPayload(
        string $uuid,
        string $encounterUuid,
        CompositionStatus $status
    ): array {
        return [
            'identifier' => ['value' => $uuid],
            'status' => $status->value,
            'title' => 'ТН-0001',
            'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => CompositionType::TEMP_DISABILITY->value]]],
            'category' => ['coding' => [['system' => 'COMPOSITION_CATEGORIES', 'code' => CompositionCategory::SICKNESS->value]]],
            'encounter' => ['value' => $encounterUuid],
            'event' => [['period' => ['start' => '2026-09-01T00:00:01Z', 'end' => '2026-09-05T20:59:59Z']]],
            'date' => '2026-09-01T10:00:00Z',
        ];
    }

    /**
     * A wizard sitting on the details step with a valid, submittable form.
     */
    private function readyToSubmit(
        bool $acknowledgeErln = true,
        array $scopes = ['composition:create', 'composition:read', 'composition:search']
    ): \Livewire\Features\SupportTesting\Testable {
        ['employee' => $employee, 'legalEntity' => $legalEntity] = $this->compositionFixture(scopes: $scopes);

        $this->authorUuid = $employee->uuid;

        $encounterUuid = (string) Str::uuid();
        $episodeUuid = (string) Str::uuid();

        $this->fakeEHealth([
            '*' => Http::response(
                $this->eHealthBody([
                    $this->compositionEncounter($encounterUuid, $employee->uuid, $episodeUuid),
                ]),
                200
            ),
        ]);

        $component = Livewire::test(CompositionTempDisabilityCreate::class, [
            'legalEntity' => $legalEntity,
            'preperson' => $this->compositionPreperson(),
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
