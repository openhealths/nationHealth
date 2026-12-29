<?php

declare(strict_types=1);

namespace Tests\Feature\MedicalEvents;

use App\Classes\eHealth\Api\Job;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Episode\Status;
use App\Enums\JobStatus;
use App\Enums\Person\EncounterStatus;
use App\Events\EHealthSubmissionUpdated;
use App\Jobs\ProcessEpisode;
use App\Jobs\ProcessSignedRecord;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\Components\SubmissionStatus;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\Person\Person;
use App\Models\User;
use App\Notifications\RemoteEHealthLinksNotification;
use App\Repositories\MedicalEvents\Repository;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\TestCase;

class SignedRecordSubmissionTest extends TestCase
{
    use CompositionTestFixtures;
    use DatabaseTransactions;

    private User $user;
    private Person $person;

    protected function setUp(): void
    {
        parent::setUp();
        ['user' => $this->user, 'person' => $this->person] = $this->compositionFixture(['episode:read']);
        Notification::fake();
    }

    public function test_closing_and_cancelling_apply_their_own_saved_requests(): void
    {
        $episode = $this->activeEpisode();
        $closing = RemoteEHealthLinksProcessing::startSubmission($episode, $this->closingRequest());
        RemoteEHealthLinksProcessing::finishSubmission($closing, ['status' => 'processed'], $this->user);

        $episode->refresh();
        $this->assertSame(Status::CLOSED, $episode->status);
        $this->assertSame('Recovered', $episode->closingSummary);
        $this->assertSame('resolved', $episode->statusReason->coding->sole()->code);
        $end = CarbonImmutable::parse($episode->period->getRawOriginal('end'), 'UTC');
        $this->assertSame('2026-09-02T10:15:00Z', $end->toIso8601ZuluString());

        $cancellation = RemoteEHealthLinksProcessing::startSubmission($episode, [
            'status' => 'entered_in_error',
            'status_reason' => ['coding' => [['system' => 'eHealth/cancellation_reasons', 'code' => 'duplicate']]],
            'explanatory_letter' => 'Duplicate record',
        ]);
        RemoteEHealthLinksProcessing::finishSubmission($cancellation, ['status' => 'processed'], $this->user);

        $episode->refresh();
        $this->assertSame(Status::ENTERED_IN_ERROR, $episode->status);
        $this->assertSame('Duplicate record', $episode->explanatoryLetter);
        $this->assertSame('duplicate', $episode->statusReason->coding->sole()->code);
        $this->assertSame('Recovered', $episode->closingSummary);
        Notification::assertSentToTimes($this->user, RemoteEHealthLinksNotification::class, 2);
    }

    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    public function test_a_queued_closing_and_manual_check_notify_once(bool $legacy, bool $manualFirst): void
    {
        $episode = $this->activeEpisode();
        $link = RemoteEHealthLinksProcessing::startSubmission($episode, $this->closingRequest());
        $link->update(['href' => '/api/jobs/closing']);
        $worker = $legacy
            ? new RemoteEHealthLinksProcessing($link, null, standalone: true)
            : RemoteEHealthLinksProcessing::forLink($link, null, standalone: true);
        if (!$legacy) {
            $this->assertInstanceOf(ProcessEpisode::class, $worker);
        }
        $worker = unserialize(serialize($worker));
        $worker->user = $this->user;
        $worker->withFakeBatch(options: ['token' => Crypt::encryptString('testing')]);
        $worker->withFakeQueueInteractions();
        $api = $this->mock(Job::class);
        $api->shouldReceive('withToken')->once()->andReturnSelf();
        $api->shouldReceive('getDetails')->with('closing')->twice()
            ->andReturn(new EHealthResponse(new Response(), static fn(): array => ['status' => 'processed']));

        $component = Livewire::test(SubmissionStatus::class, [
            'recordType' => Episode::class,
            'recordId' => $episode->id,
            'recordStatusLabel' => Status::ACTIVE->label(),
        ]);
        if ($manualFirst) {
            $component->call('openDetails')->assertDispatched('submission-processed');
            $this->assertSame('Recovered', $episode->fresh()->closingSummary);
        }
        $worker->handle();
        $worker->assertNotReleased();
        $this->assertSame(Status::CLOSED, $episode->fresh()->status);
        if (!$manualFirst) {
            $component->call('openDetails');
        }
        Notification::assertSentToTimes($this->user, RemoteEHealthLinksNotification::class, 1);
        Notification::assertSentTo(
            $this->user,
            RemoteEHealthLinksNotification::class,
            fn($notification) => $notification->message === __('episodes.messages.close_processed'),
        );
    }

    public function test_a_late_closing_cannot_overwrite_a_cancellation(): void
    {
        $episode = $this->activeEpisode();
        $closing = RemoteEHealthLinksProcessing::startSubmission($episode, $this->closingRequest());
        $closing->load('linkable');
        $episode->update(['status' => Status::ENTERED_IN_ERROR, 'explanatory_letter' => 'Cancelled']);

        RemoteEHealthLinksProcessing::finishSubmission($closing, ['status' => 'processed'], $this->user);

        $episode->refresh();
        $this->assertSame(Status::ENTERED_IN_ERROR, $episode->status);
        $this->assertSame('Cancelled', $episode->explanatoryLetter);
        $this->assertNull($episode->closingSummary);
        $this->assertNull($episode->period->end);
        $this->assertSame(JobStatus::PROCESSED->value, $closing->fresh()->status);
    }

    public function test_sync_can_finish_a_closing_before_the_worker_reports_a_conflicting_result(): void
    {
        $episode = $this->activeEpisode();
        $closing = RemoteEHealthLinksProcessing::startSubmission($episode, $this->closingRequest());
        $closing->update(['href' => '/api/jobs/closing']);
        $component = Livewire::test(SubmissionStatus::class, [
            'recordType' => Episode::class,
            'recordId' => $episode->id,
            'recordStatusLabel' => Status::ACTIVE->label(),
        ]);
        Event::fake([EHealthSubmissionUpdated::class]);

        Repository::episode()->sync($this->person, [[
            'uuid' => $episode->uuid,
            'status' => 'active',
            'period' => ['start' => '2026-09-01T08:00:00Z'],
        ]]);
        $this->assertSame(JobStatus::PENDING->value, $closing->fresh()->status);
        Event::assertNotDispatched(EHealthSubmissionUpdated::class);

        Repository::episode()->sync($this->person, [[
            'uuid' => $episode->uuid,
            'status' => 'closed',
            'period' => ['end' => '2026-09-02T10:15:00Z'],
        ]]);
        RemoteEHealthLinksProcessing::finishSubmission($closing, ['status' => 'failed'], $this->user);

        $this->mock(Job::class)->shouldReceive('getDetails')->with('closing')->once()
            ->andReturn(new EHealthResponse(new Response(), static fn(): array => ['status' => 'failed', 'error' => 'Stale rejection']));
        $component->call('openDetails')->assertDispatched('submission-processed')->assertNotDispatched('submission-rejected')
            ->assertSet('statusLabel', JobStatus::PROCESSED->label())->assertSet('job.status', JobStatus::PROCESSED->label())
            ->assertSet('job.error', null)->assertSet('awaitingResult', false);

        $this->assertSame(Status::CLOSED, $episode->fresh()->status);
        $this->assertSame(JobStatus::PROCESSED->value, $closing->fresh()->status);
        $this->assertSame(JobStatus::PROCESSED->value, $closing->fresh()->job->status);
        Event::assertDispatchedTimes(EHealthSubmissionUpdated::class, 1);
        Notification::assertNothingSent();
    }

    public function test_a_manual_check_keeps_the_workers_rejection_and_hides_conflicting_created_records(): void
    {
        $episode = $this->activeEpisode();
        $link = RemoteEHealthLinksProcessing::startSubmission($episode, $this->closingRequest());
        $link->update(['href' => '/api/jobs/closing']);
        $component = Livewire::test(SubmissionStatus::class, [
            'recordType' => Episode::class,
            'recordId' => $episode->id,
            'recordStatusLabel' => Status::ACTIVE->label(),
        ]);
        $this->partialMock(Job::class)->shouldReceive('getDetails')->once()->with('closing')
            ->andReturnUsing(function () use ($link): EHealthResponse {
                RemoteEHealthLinksProcessing::finishSubmission($link, [
                    'status' => 'failed',
                    'error' => 'Episode is not active',
                ], $this->user);

                return new EHealthResponse(new Response(), static fn(): array => [
                    'status' => 'processed',
                    'links' => [['entity' => 'episode', 'href' => '/episodes/stale']],
                ]);
            });

        $component->call('openDetails')->assertDispatched('submission-rejected')->assertNotDispatched('submission-processed')
            ->assertSet('job.status', JobStatus::FAILED->label())->assertSet('job.created', [])
            ->assertSee(__('medical-events.api_errors.episode_not_active'));
        Notification::assertSentToTimes($this->user, RemoteEHealthLinksNotification::class, 1);
    }

    public function test_an_unconfirmed_result_keeps_the_episode_pending_during_polling_and_manual_checks(): void
    {
        $episode = $this->activeEpisode();
        $link = RemoteEHealthLinksProcessing::startSubmission($episode, $this->closingRequest());
        $link->update(['href' => '/api/jobs/closing']);
        $api = $this->mock(Job::class);
        $api->shouldReceive('withToken')->once()->andReturnSelf();
        $api->shouldReceive('getDetails')->with('closing')->twice()
            ->andReturn(new EHealthResponse(new Response(), static fn(): array => ['status' => 'unknown']));

        $worker = new RemoteEHealthLinksProcessing($link, null, standalone: true);
        $worker->withFakeBatch(options: ['token' => Crypt::encryptString('testing')]);
        $worker->withFakeQueueInteractions();
        $worker->handle();
        $worker->assertReleased();

        Livewire::test(SubmissionStatus::class, [
            'recordType' => Episode::class,
            'recordId' => $episode->id,
            'recordStatusLabel' => Status::ACTIVE->label(),
        ])->call('openDetails')->assertSet('awaitingResult', true)
            ->assertSet('statusLabel', JobStatus::PENDING->label())
            ->assertNotDispatched('submission-rejected');

        $this->assertFalse(Repository::episode()->finishSubmission($link, ['status' => 'unknown']));
        $this->assertSame(JobStatus::PENDING->value, $link->fresh()->status);
        $this->assertSame(JobStatus::PENDING->value, $link->fresh()->job->status);
        Notification::assertNothingSent();
    }

    public function test_invalid_episode_transition_rolls_back_the_job_and_link(): void
    {
        $episode = $this->activeEpisode();
        $link = RemoteEHealthLinksProcessing::startSubmission($episode, ['status' => 'draft']);
        try {
            Repository::episode()->finishSubmission($link, ['status' => 'processed']);
            $this->fail('A local draft cannot be a signed episode result.');
        } catch (InvalidArgumentException) {
            $this->assertSame(JobStatus::PENDING->value, $link->fresh()->status);
            $this->assertSame(JobStatus::PENDING->value, $link->fresh()->job->status);
            $this->assertSame(Status::ACTIVE, $episode->fresh()->status);
            Notification::assertNothingSent();
        }
    }

    #[TestWith(['processed', EncounterStatus::DRAFT, EncounterStatus::FINISHED])]
    #[TestWith(['processed', EncounterStatus::ENTERED_IN_ERROR, EncounterStatus::ENTERED_IN_ERROR])]
    #[TestWith(['failed', EncounterStatus::DRAFT, EncounterStatus::DRAFT])]
    public function test_encounter_completion_only_advances_accepted_drafts(string $result, EncounterStatus $current, EncounterStatus $expected): void
    {
        $encounter = Encounter::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'status' => EncounterStatus::DRAFT,
            'episode_id' => Identifier::create(['value' => (string) Str::uuid()])->id,
            'class_id' => Coding::create(['code' => 'AMB', 'system' => 'eHealth/encounter_classes'])->id,
            'type_id' => CodeableConcept::create()->id,
        ]);
        $link = RemoteEHealthLinksProcessing::startSubmission($encounter, ['encounter' => ['status' => 'finished']]);
        $encounter->update(['status' => $current]);
        $data = ['status' => $result];
        if ($result === 'failed') {
            $data += ['error' => 'Rejected package', 'status_code' => 422];
        }

        $worker = RemoteEHealthLinksProcessing::forLink($link, null, standalone: true);
        $this->assertInstanceOf(ProcessSignedRecord::class, $worker);
        $worker->user = $this->user;
        $worker->withFakeBatch(options: ['token' => Crypt::encryptString('testing')]);
        $link->update(['href' => '/api/jobs/encounter']);
        $api = $this->mock(Job::class);
        $api->shouldReceive('withToken')->once()->andReturnSelf();
        $api->shouldReceive('getDetails')->once()->with('encounter')
            ->andReturn(new EHealthResponse(new Response(), static fn(): array => $data));
        $worker->handle();
        $this->assertSame($expected, $encounter->fresh()->status);
        RemoteEHealthLinksProcessing::finishSubmission($link, $data, $this->user);

        $this->assertSame($expected, $encounter->fresh()->status);
        $link->refresh();
        $this->assertSame(strtoupper($result), $link->status);
        $this->assertSame($link->status, $link->job->status);
        if ($result === 'failed') {
            $this->assertSame(['message' => 'Rejected package'], $link->error);
            $this->assertSame('422', $link->errorCode);
        }
        Notification::assertSentToTimes($this->user, RemoteEHealthLinksNotification::class, 1);
    }

    private function activeEpisode(): Episode
    {
        $episode = Episode::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'status' => Status::ACTIVE,
            'name' => 'Test episode',
        ]);
        $episode->period()->create(['start' => '2026-09-01T08:00:00Z']);

        return $episode;
    }

    private function closingRequest(): array
    {
        return [
            'status' => 'closed',
            'period' => ['end' => '2026-09-02T10:15:00Z'],
            'status_reason' => ['coding' => [['system' => 'eHealth/episode_closing_reasons', 'code' => 'resolved']]],
            'closing_summary' => 'Recovered',
        ];
    }
}
