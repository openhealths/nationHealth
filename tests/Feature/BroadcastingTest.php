<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Classes\eHealth\Api\Contract as ContractApi;
use App\Classes\eHealth\Api\ContractRequest as ContractRequestApi;
use App\Classes\eHealth\Api\Patient\Episode as EpisodeApi;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Composition\CompositionAction;
use App\Enums\JobStatus;
use App\Enums\Preperson\Status as PrepersonStatus;
use App\Events\EHealthSubmissionUpdated;
use App\Events\EntitySyncFinished;
use App\Events\SyncBatchFinished;
use App\Jobs\CompleteSync;
use App\Jobs\ContractRequestSync;
use App\Jobs\ContractSync;
use App\Jobs\DeviceSync;
use App\Jobs\EpisodeFullSync;
use App\Jobs\ProcessEpisode;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\Components\SubmissionStatus;
use App\Livewire\Contract\ContractIndex;
use App\Livewire\ContractRequest\ContractRequestIndex;
use App\Livewire\Episode\EpisodeIndex;
use App\Livewire\NotificationsDropdown;
use App\Livewire\Person\Records\PatientCompositions;
use App\Livewire\Person\Records\PatientSummary;
use App\Models\EhealthLink;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\Person\Person;
use App\Models\User;
use App\Notifications\RemoteEHealthLinksNotification;
use App\Notifications\SyncNotification;
use App\Repositories\MedicalEvents\Repository;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use Dom\HTMLDocument;
use GuzzleHttp\Psr7\Response;
use Illuminate\Broadcasting\BroadcastController;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\ConfiguresBroadcasting;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\Feature\Composition\UsesCompositionDictionaries;
use Tests\TestCase;

class BroadcastingTest extends TestCase
{
    use CompositionTestFixtures;
    use ConfiguresBroadcasting;
    use DatabaseTransactions;
    use UsesCompositionDictionaries;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_channel_authorization_uses_the_signed_in_user_and_current_ehealth_organization(): void
    {
        $this->configureBroadcasting();
        $this->subscribe('App.Models.User.1')->assertUnauthorized();

        ['user' => $user, 'legalEntity' => $entity] = $this->compositionFixture(guard: 'ehealth');
        $this->subscribe('App.Models.User.' . $user->id)->assertOk()->assertJsonStructure(['auth']);
        $this->subscribe('App.Models.User.' . ($user->id + 1))->assertForbidden();
        $this->subscribe('sync.' . $entity->id)->assertOk()->assertJsonStructure(['auth']);

        $this->withSession(['ehealth_legal_entity_uuid' => 'another-organization']);
        $this->subscribe('sync.' . $entity->id)->assertForbidden();
    }

    public function test_dropdown_reads_the_notification_from_storage_without_broadcasting_its_contents(): void
    {
        Queue::fake();
        $this->configureBroadcasting();
        $user = User::factory()->create();
        $this->actingAs($user);
        $dropdown = Livewire::test(NotificationsDropdown::class)->assertSee(__('forms.empty'));

        $user->notify(new SyncNotification('employee', 'completed', 'Private sync result'));
        Queue::assertPushed(BroadcastEvent::class, function (BroadcastEvent $job) use ($user): bool {
            $event = $job->event;
            $this->assertInstanceOf(BroadcastNotificationCreated::class, $event);
            $this->assertSame('private-App.Models.User.' . $user->id, $event->broadcastOn()[0]->name);
            $this->assertSame(['id', 'type'], array_keys($event->broadcastWith()));

            return true;
        });

        $dropdown->call('refreshNotifications')->assertSee('Private sync result')->assertSet('totalUnreadCount', 1)
            ->call('markAllAsRead')->assertDontSee('Private sync result')->assertSet('totalUnreadCount', 0);
    }

    public function test_broadcasts_stay_off_the_request_even_when_the_default_queue_is_synchronous(): void
    {
        config(['queue.default' => 'sync']);
        $this->configureBroadcasting();
        $user = User::factory()->create();
        $queue = Queue::connection('database');
        $pending = $queue->size();

        $user->notify(new SyncNotification('division', 'completed'));
        SyncBatchFinished::dispatch(1, 'finished-batch');
        EntitySyncFinished::dispatch(1, 'employee_');
        EHealthSubmissionUpdated::dispatch($user->id, 42);

        $this->assertSame(1, $user->unreadNotifications()->count());
        $this->assertSame($pending + 4, $queue->size());
    }

    #[TestWith(['log', 'testing'])]
    #[TestWith(['null', 'testing'])]
    #[TestWith(['reverb', null])]
    public function test_notifications_work_without_a_configured_broadcaster(string $connection, ?string $secret): void
    {
        Queue::fake();
        $this->configureBroadcasting($connection, $secret);
        $this->assertNull(Route::getRoutes()->getByAction(BroadcastController::class . '@authenticate'));
        $user = User::factory()->create();
        $this->actingAs($user);
        $dropdown = Livewire::test(NotificationsDropdown::class)->assertSee(__('forms.empty'));

        $user->notify(new SyncNotification('division', 'completed', 'Stored locally'));

        Queue::assertNotPushed(BroadcastEvent::class);
        $dropdown->call('refreshNotifications')->assertSee('Stored locally')->assertSet('totalUnreadCount', 1)
            ->call('markAllAsRead')->assertSet('totalUnreadCount', 0);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_composition_updates_follow_committed_attempts_and_preserve_manual_refresh(bool $broadcasting): void
    {
        Queue::fake();
        if ($broadcasting) {
            $this->configureBroadcasting();
        }
        ['user' => $user, 'employee' => $employee, 'person' => $person, 'legalEntity' => $legalEntity] = $this->compositionFixture();
        $link = $this->pendingOperation(
            'pending-creation',
            CompositionAction::CREATE,
            $person,
            $employee->uuid,
            (string) Str::uuid(),
            (string) Str::uuid(),
            request: ['userId' => $user->id, 'legalEntityId' => $legalEntity->id],
        );
        $list = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->assertSeeHtml('wire:click="$refresh"')->assertDontSeeHtml('wire:poll');
        if ($broadcasting) {
            $list->assertSeeHtml('data-submission-ids="' . $link->id . '"')->assertSeeHtml("submissionUpdates($user->id, '\$refresh')");
        } else {
            $list->assertDontSeeHtml('data-submission-ids');
        }

        $repository = Repository::composition();
        DB::beginTransaction();
        $repository->failSubmission($link, ['Rolled back']);
        Queue::assertNotPushed(BroadcastEvent::class);
        DB::rollBack();
        $repository->suspendSubmission($link->refresh());
        $list->call('$refresh')->assertSee(__('compositions.errors.polling_suspended'));
        $this->assertTrue($repository->resumeSubmission($link));
        $repository->failSubmission($link, ['Private rejection']);
        $repository->failSubmission($link, ['Duplicate']);
        $list->call('$refresh')->assertSee(__('compositions.async.status.failed'))
            ->assertDontSee('Private rejection')->assertDontSeeHtml('data-submission-ids');

        Queue::assertPushedTimes(BroadcastEvent::class, $broadcasting ? 2 : 0);
        foreach (Queue::pushed(BroadcastEvent::class) as $job) {
            $this->assertInstanceOf(EHealthSubmissionUpdated::class, $job->event);
            $this->assertSame('private-App.Models.User.' . $user->id, $job->event->broadcastOn()->name);
            $this->assertSame(['submissionId' => $link->id], get_object_vars($job->event));
        }
        Http::assertNothingSent();
    }

    #[TestWith(['processed', 'submission-processed'])]
    #[TestWith(['failed', 'submission-rejected'])]
    public function test_remote_submission_updates_the_open_status_from_storage(string $status, string $event): void
    {
        Bus::fake();
        Queue::fake();
        Notification::fake();
        $this->configureBroadcasting();
        $this->withSession([config('ehealth.api.oauth.bearer_token') => 'submission-test-token']);
        ['user' => $user, 'legalEntity' => $entity, 'person' => $person] = $this->compositionFixture(['episode:read']);
        $episode = Episode::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $person->id,
            'status' => 'draft',
            'name' => 'Test episode',
            'managing_organization_id' => Identifier::create(['value' => $entity->uuid])->id,
        ]);
        $link = RemoteEHealthLinksProcessing::startSubmission($episode, ['status' => 'active']);
        RemoteEHealthLinksProcessing::track($link, ['links' => [['href' => '/api/jobs/episode-job']]]);
        Bus::assertBatched(fn($batch) => $batch->jobs->sole() instanceof ProcessEpisode);
        $list = Livewire::test(EpisodeIndex::class, ['legalEntity' => $entity, 'person' => $person])
            ->assertSeeHtml('data-submission-ids="' . $link->id . '"');
        $component = Livewire::test(SubmissionStatus::class, [
            'recordType' => Episode::class,
            'recordId' => $episode->id,
            'recordStatusLabel' => 'Draft',
        ])->assertSeeHtml('data-submission-ids="' . $link->id . '"')
            ->call('checkStatus')->assertNotDispatched($event);

        $stale = $link->fresh();
        $other = User::factory()->create();
        RemoteEHealthLinksProcessing::finishSubmission($link->fresh(), ['status' => $status], $other);
        RemoteEHealthLinksProcessing::finishSubmission($stale, ['status' => $status], $user);

        Notification::assertSentToTimes($user, RemoteEHealthLinksNotification::class, 1);
        Notification::assertNotSentTo($other, RemoteEHealthLinksNotification::class);
        Queue::assertPushedTimes(BroadcastEvent::class, 1);
        Queue::assertPushed(BroadcastEvent::class, static fn(BroadcastEvent $job) => $job->event instanceof EHealthSubmissionUpdated
            && $job->event->submissionId === $link->id && $job->event->broadcastOn()->name === 'private-App.Models.User.' . $user->id);
        $component->call('checkStatus')->assertDispatched($event)->assertDontSeeHtml('data-submission-ids')
            ->assertSet('statusLabel', JobStatus::from(strtoupper($status))->label())
            ->call('checkStatus')->assertNotDispatched($event);
        $list->call('$refresh')->assertDontSeeHtml('data-submission-ids');
        Http::assertNothingSent();
    }

    #[TestWith([true, 'checkStatus'])]
    #[TestWith([false, 'checkStatus'])]
    #[TestWith([true, 'openDetails'])]
    #[TestWith([false, 'openDetails'])]
    public function test_an_open_status_ignores_a_superseded_attempt_and_rechecks_access(bool $revokeAccess, string $action): void
    {
        $this->configureBroadcasting();
        ['user' => $user, 'legalEntity' => $entity, 'person' => $person] = $this->compositionFixture(['episode:read']);
        $episode = Episode::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $person->id,
            'status' => 'draft',
            'name' => 'Test episode',
            'managing_organization_id' => Identifier::create(['value' => $entity->uuid])->id,
        ]);
        $link = RemoteEHealthLinksProcessing::startSubmission($episode, ['status' => 'active']);
        $link->update(['href' => '/api/jobs/episode-job']);
        $component = Livewire::test(SubmissionStatus::class, [
            'recordType' => Episode::class,
            'recordId' => $episode->id,
            'recordStatusLabel' => 'Draft',
        ])->assertSeeHtml('data-submission-ids="' . $link->id . '"');

        $link->markAsFailed();
        if ($revokeAccess) {
            $user->revokePermissionTo('episode:read');
            $component->call($action)->assertNotFound();
        } else {
            RemoteEHealthLinksProcessing::startSubmission($episode, ['status' => 'active']);
            $component->call($action)->assertNotDispatched('submission-rejected')->assertSet('showDetails', false)
                ->assertSet('statusLabel', JobStatus::PENDING->label())->assertDontSeeHtml('data-submission-ids');
        }
        Http::assertNothingSent();
    }

    public function test_database_only_notifications_stay_local_when_broadcasting_is_enabled(): void
    {
        Queue::fake();
        $this->configureBroadcasting();
        $user = User::factory()->create();

        $user->notify(new RemoteEHealthLinksNotification('Submission result', 'success'));
        $user->notify(new SyncNotification('care_plan', 'completed'));
        $user->notify(new SyncNotification('approval', 'failed'));

        $this->assertSame(3, $user->unreadNotifications()->count());
        Queue::assertNotPushed(BroadcastEvent::class);
    }

    public function test_failed_standalone_poll_does_not_broadcast_an_organization_sync_failure(): void
    {
        Queue::fake();
        $this->configureBroadcasting();
        ['user' => $user, 'legalEntity' => $entity] = $this->compositionFixture();
        $worker = new RemoteEHealthLinksProcessing(new EhealthLink(), $entity, standalone: true);
        $worker->withFakeBatch(options: ['user' => $user]);

        $worker->failed(new RuntimeException('Polling stopped'));

        $this->assertSame('failed', $user->unreadNotifications()->sole()->data['action']);
        Queue::assertNotPushed(BroadcastEvent::class);
    }

    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    public function test_patient_registry_watches_its_own_batch_and_refreshes_without_another_import(bool $broadcasting, bool $failed): void
    {
        Queue::fake();
        Notification::fake();
        if ($broadcasting) {
            $this->configureBroadcasting();
        }
        ['person' => $person, 'legalEntity' => $entity] = $this->compositionFixture(['episode:read', 'patient_summary:read']);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'synthetic-token');
        $api = $this->mock(EpisodeApi::class);
        $api->shouldReceive('getBySearchParams')->once()->andReturn(new EHealthResponse(
            new Response(200, [], '{"data":[],"paging":{"page_number":1,"total_pages":2}}'),
            static fn(): array => [],
        ));

        $list = Livewire::test(EpisodeIndex::class, ['legalEntity' => $entity, 'person' => $person])->call('sync');
        $job = Queue::pushed(EpisodeFullSync::class)->sole();
        $batch = $job->batch();
        if ($broadcasting) {
            $list->assertSeeHtml('data-sync-batches="' . $batch->id . '"')->assertSeeHtml('wire:poll.30s="checkSyncStatus"');
        } else {
            $list->assertDontSeeHtml('wire:poll')->assertSeeHtml('wire:click="checkSyncStatus"');
        }
        $other = Bus::batch([new EpisodeFullSync($entity)])->name('retry_' . EpisodeFullSync::BATCH_NAME)
            ->withOption('legal_entity_id', $entity->id)->withOption('patient_uuid', (string) Str::uuid())->dispatch();
        $list->call('checkSyncStatus')->assertDontSeeHtml($other->id);

        $job->legalEntity = $entity->fresh();
        if ($failed) {
            $exception = new RuntimeException('Page failed');
            $this->recordFailedPage($job, $exception);
            Queue::assertNotPushed(BroadcastEvent::class);
            $job->failed($exception);
            app(DeferredCallbackCollection::class)->invoke();
        } else {
            $api->shouldReceive('withToken')->once()->andReturnSelf();
            $api->shouldReceive('getBySearchParams')->once()->with($person->uuid, \Mockery::subset(['page' => 2]))
                ->andReturn(new EHealthResponse(new Response(200, [], '{"data":[],"paging":{"page_number":2,"total_pages":2}}'), static fn(): array => []));
            $job->middleware();
            $job->handle();
            $batch->recordSuccessfulJob('page-2');
        }

        Queue::assertPushedTimes(BroadcastEvent::class, $broadcasting ? 1 : 0);
        if ($broadcasting) {
            $event = Queue::pushed(BroadcastEvent::class)->sole()->event;
            $this->assertSame(['batchId' => $batch->id], get_object_vars($event));
            $this->assertSame('private-sync.' . $entity->id, $event->broadcastOn()->name);
        }
        $list->call('checkSyncStatus')->assertDontSeeHtml('checkSyncStatus')
            ->assertSee(__($failed ? 'forms.sync_retry' : 'forms.synchronise_with_eHealth'));
        Http::assertNothingSent();
    }

    public function test_another_patient_completing_sync_does_not_discard_a_failed_page(): void
    {
        Queue::fake();
        ['person' => $person, 'legalEntity' => $entity, 'user' => $user] = $this->compositionFixture(['episode:read', 'patient_summary:read']);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'synthetic-token');
        $other = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
        $api = $this->mock(EpisodeApi::class);
        $api->shouldReceive('getBySearchParams')->once()->with($person->uuid, \Mockery::any())->andReturn($this->emptyPage(1, 2));
        $api->shouldReceive('getBySearchParams')->once()->with($other->uuid, \Mockery::any())->andReturn($this->emptyPage(1, 1));
        $list = Livewire::test(EpisodeIndex::class, ['legalEntity' => $entity, 'person' => $person])->call('sync');
        $job = Queue::pushed(EpisodeFullSync::class)->sole();
        $exception = new RuntimeException('Page failed');
        $this->recordFailedPage($job, $exception);
        $job->failed($exception);

        Livewire::test(EpisodeIndex::class, ['legalEntity' => $entity, 'person' => $other])
            ->assertDontSee(__('forms.sync_retry'))->call('sync');
        $this->assertSame('COMPLETED', $entity->fresh()->episode_sync_status);
        $list->call('checkSyncStatus')->assertSee(__('forms.sync_retry'))->call('sync');
        $this->assertNull(Bus::findBatch($job->batchId));
        Queue::assertPushedTimes(EpisodeFullSync::class, 2);
        $retry = Queue::pushed(EpisodeFullSync::class)->last();
        $api->shouldReceive('withToken')->once()->andReturnSelf();
        $api->shouldReceive('getBySearchParams')->once()->with($person->uuid, \Mockery::subset(['page' => 2]))
            ->andReturn($this->emptyPage(2, 2));
        $retry->middleware();
        $retry->handle();
        $retry->batch()->recordSuccessfulJob('resumed-page');
        $this->assertEqualsCanonicalizing(['started', 'failed', 'resumed', 'completed'], $user->notifications()->get()->pluck('data.action')->all());
        $list->call('checkSyncStatus')->assertDontSee(__('forms.sync_retry'));
    }

    public function test_patient_summary_follows_concurrent_sections_and_a_replacement_batch(): void
    {
        Cache::forever(BasicDictionary::KEY, [
            ...Cache::get(BasicDictionary::KEY),
            ['name' => 'eHealth/ICF/classifiers', 'values' => []],
        ]);
        Queue::fake();
        $this->configureBroadcasting();
        ['person' => $person, 'legalEntity' => $entity] = $this->compositionFixture(['episode:read', 'patient_summary:read']);
        $episodes = Bus::batch([new EpisodeFullSync($entity)])->name(EpisodeFullSync::BATCH_NAME . '_' . $person->uuid)
            ->withOption('legal_entity_id', $entity->id)->dispatch();
        $devices = Bus::batch([new DeviceSync($entity)])->name(DeviceSync::BATCH_NAME . '_' . $person->uuid)
            ->withOption('legal_entity_id', $entity->id)->dispatch();

        $summary = Livewire::test(PatientSummary::class, ['legalEntity' => $entity, 'person' => $person])
            ->assertSeeHtml('data-sync-batches="' . $episodes->id . ',' . $devices->id . '"');
        $episodes->cancel();
        $replacement = Bus::batch([new EpisodeFullSync($entity)])->name('retry_' . EpisodeFullSync::BATCH_NAME)
            ->withOption('legal_entity_id', $entity->id)->withOption('patient_uuid', $person->uuid)->dispatch();
        $devices->recordSuccessfulJob('last');
        $summary->call('checkSyncStatus')->assertSeeHtml('data-sync-batches="' . $replacement->id . '"');
        $replacement->recordSuccessfulJob('last');
        $summary->call('checkSyncStatus')->assertDontSeeHtml('checkSyncStatus')->assertSet('syncBatches', []);
        Http::assertNothingSent();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_sync_status_rechecks_patient_access_on_the_livewire_update_route(bool $isPreperson): void
    {
        ['legalEntity' => $legalEntity, 'person' => $person, 'user' => $user] = $this->compositionFixture(
            ['episode:read', 'patient_summary:read'],
            guard: 'ehealth',
        );
        $patient = $isPreperson ? $this->compositionPreperson() : $person;
        $route = $isPreperson ? 'prepersons.episodes' : 'persons.episodes';

        // Livewire::test() mounts without the patient route's authorization middleware.
        $html = $this->get(route($route, [$legalEntity, $patient]))->assertOk()->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $snapshot = $document->querySelector('[wire\\:name="episode.episode-index"]')->getAttribute('wire:snapshot');
        $check = fn() => $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => [],
                'calls' => [['method' => 'checkSyncStatus', 'params' => [], 'path' => '']],
            ]],
        ], ['X-Livewire' => 'true']);
        $check()->assertOk();
        Livewire::flushState();

        if ($isPreperson) {
            $patient->update(['status' => PrepersonStatus::DRAFT]);
        } else {
            $user->revokePermissionTo('patient_summary:read');
        }

        $check()->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_background_refresh_leaves_an_open_remote_search_intact(): void
    {
        Queue::fake();
        ['person' => $person, 'legalEntity' => $entity] = $this->compositionFixture(['episode:read', 'patient_summary:read']);
        $batch = Bus::batch([new EpisodeFullSync($entity)])->name(EpisodeFullSync::BATCH_NAME . '_' . $person->uuid)
            ->withOption('legal_entity_id', $entity->id)->dispatch();
        $this->mock(EpisodeApi::class)->shouldReceive('getBySearchParams')->once()->andReturn(new EHealthResponse(
            new Response(200, [], '{"data":[],"paging":{"page_number":1,"total_pages":1,"total_entries":0}}'),
            static fn(): array => [],
        ));
        $list = Livewire::test(EpisodeIndex::class, ['legalEntity' => $entity, 'person' => $person])
            ->call('search')->assertSeeHtml('remoteSyncButton')->assertDontSeeHtml('wire:poll')->assertSeeHtml('wire:click="checkSyncStatus"');
        $batch->recordSuccessfulJob('page-2');
        $list->call('checkSyncStatus')->assertSet('isEHealthSearch', true)
            ->assertDispatched('sync-button-updated', disabled: false, retry: false, batchIds: []);
    }

    public function test_contract_sync_releases_the_contract_list_after_the_last_contract_page(): void
    {
        Queue::fake();
        Notification::fake();
        $this->configureBroadcasting();
        ['legalEntity' => $entity] = $this->compositionFixture(['contract:read']);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'synthetic-token');
        $api = $this->mock(ContractApi::class);
        $api->shouldReceive('withToken')->once()->andReturnSelf();
        $query = ['contractor_legal_entity_id' => $entity->uuid];
        $api->shouldReceive('getMany')->once()->with($query)->andReturn($this->emptyPage(1, 2));
        $api->shouldReceive('getMany')->once()->with($query + ['page' => 2])->andReturn($this->emptyPage(2, 2));

        $page = Livewire::test(ContractIndex::class)->call('sync')->assertSeeHtml('data-sync-entities="contract_"');
        $job = Queue::pushed(ContractSync::class)->sole();
        $job->middleware();
        $job->handle();
        $page->call('checkSyncStatus')->assertDontSeeHtml('checkSyncStatus');
        $this->assertFalse($page->instance()->isSync());
        Queue::assertPushedTimes(ContractRequestSync::class, 1);
        Queue::assertPushed(BroadcastEvent::class, fn($job) => $job->event->entity === 'contract_');
    }

    public function test_contract_request_types_share_one_finalizer_even_when_the_first_type_has_three_pages(): void
    {
        Queue::fake();
        Notification::fake();
        ['legalEntity' => $entity] = $this->compositionFixture(['contract_request:read']);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'synthetic-token');
        $api = $this->mock(ContractRequestApi::class);
        $api->shouldReceive('withToken')->andReturnSelf();
        $query = ['contractor_legal_entity_id' => $entity->uuid];
        $api->shouldReceive('getMany')->once()->with('capitation', $query)->andReturn($this->emptyPage(1, 3));
        $api->shouldReceive('getMany')->once()->with('reimbursement', $query)->andReturn($this->emptyPage(1, 2));
        $api->shouldReceive('getMany')->once()->with('CAPITATION', $query + ['page' => 2])->andReturn($this->emptyPage(2, 3));
        $api->shouldReceive('getMany')->once()->with('CAPITATION', $query + ['page' => 3])->andReturn($this->emptyPage(3, 3));
        $api->shouldReceive('getMany')->once()->with('REIMBURSEMENT', $query + ['page' => 2])->andReturn($this->emptyPage(2, 2));

        $page = Livewire::test(ContractRequestIndex::class)->call('sync');
        foreach ([1, 2, 3] as $count) {
            Queue::assertPushedTimes(ContractRequestSync::class, $count);
            $job = Queue::pushed(ContractRequestSync::class)->last();
            $job->middleware();
            $job->handle();
            $page->call('checkSyncStatus')->assertDontSeeHtml('wire:poll')->assertSeeHtml('wire:click="checkSyncStatus"');
            $this->assertTrue($page->instance()->isSync());
        }
        $final = Queue::pushed(CompleteSync::class)->sole();
        $final->middleware();
        $final->handle();
        $page->call('checkSyncStatus')->assertDontSeeHtml('checkSyncStatus');
        $this->assertFalse($page->instance()->isSync());
    }

    private function recordFailedPage(EpisodeFullSync $job, RuntimeException $exception): void
    {
        $uuid = (string) Str::uuid();
        $job->batch()->recordFailedJob($uuid, $exception);
        DB::table('failed_jobs')->insert([
            'uuid' => $uuid,
            'connection' => 'database',
            'queue' => 'sync',
            'payload' => json_encode(['data' => ['command' => serialize($job)]], JSON_THROW_ON_ERROR),
            'exception' => $exception->getMessage(),
        ]);
    }

    private function emptyPage(int $number, int $total): EHealthResponse
    {
        $data = ['data' => [], 'paging' => ['page_number' => $number, 'total_pages' => $total, 'total_entries' => 0]];

        return new EHealthResponse(new Response(200, [], json_encode($data)), static fn(): array => []);
    }

    private function subscribe(string $channel): TestResponse
    {
        return $this->postJson('/broadcasting/auth', [
            'channel_name' => 'private-' . $channel,
            'socket_id' => '123.456',
        ]);
    }
}
