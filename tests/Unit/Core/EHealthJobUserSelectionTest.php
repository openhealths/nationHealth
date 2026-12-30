<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Enums\Status;
use App\Enums\JobStatus;
use App\Enums\User\Role;
use App\Jobs\DivisionSync;
use App\Jobs\EpisodeFullSync;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Models\EhealthLink;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\User;
use Illuminate\Bus\BatchRepository;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * When a job fails with 401/403/429 it has to continue under a user whose session may serve it.
 */
class EHealthJobUserSelectionTest extends TestCase
{
    use DatabaseTransactions;

    private const string SCOPE = DivisionSync::SCOPE_REQUIRED;

    private LegalEntity $legalEntity;

    private LegalEntity $otherLegalEntity;

    private User $initiator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->legalEntity = $this->createLegalEntity();
        $this->otherLegalEntity = $this->createLegalEntity();

        // Permissions are limited to those that the type of the legal entity allows
        Permission::findOrCreate(self::SCOPE, 'web')
            ->legalEntityTypes()
            ->syncWithoutDetaching([$this->legalEntity->legal_entity_type_id]);

        $this->initiator = $this->createUser($this->legalEntity);
    }

    public function test_another_user_of_the_same_legal_entity_continues_the_sync(): void
    {
        $colleague = $this->createUser($this->legalEntity);
        $this->openSession($colleague, $this->legalEntity->uuid, 'colleague-token');

        $this->assertTrue($colleague->is($this->job()->pick($this->initiator)));
        $this->assertSame('colleague-token', $this->job()->tokenOf($colleague));
    }

    public function test_user_without_the_required_scope_in_the_session_is_skipped(): void
    {
        $colleague = $this->createUser($this->legalEntity);
        $this->openSession($colleague, $this->legalEntity->uuid, 'colleague-token', ['employee:read']);

        $this->assertNull($this->job()->pick($this->initiator));
    }

    public function test_user_without_the_required_permission_is_skipped(): void
    {
        $colleague = $this->createUser($this->legalEntity, false);
        $this->openSession($colleague, $this->legalEntity->uuid, 'colleague-token');

        $this->assertNull($this->job()->pick($this->initiator));
    }

    public function test_session_issued_for_another_legal_entity_is_skipped(): void
    {
        $colleague = $this->createUser($this->legalEntity);
        $this->openSession($colleague, $this->otherLegalEntity->uuid, 'other-entity-token');

        $this->assertNull($this->job()->pick($this->initiator));
        $this->assertNull($this->job()->pick($this->initiator, 'revoked-token'));
    }

    public function test_expired_session_is_skipped(): void
    {
        $colleague = $this->createUser($this->legalEntity);
        $this->openSession($colleague, $this->legalEntity->uuid, 'expired-token', null, now()->subMinute()->timestamp);

        $this->assertNull($this->job()->pick($this->initiator));
    }

    public function test_session_that_is_not_bound_to_the_user_is_skipped(): void
    {
        $colleague = $this->createUser($this->legalEntity);
        $this->openSession($colleague, $this->legalEntity->uuid, 'stale-token', null, null, false);

        $this->assertNull($this->job()->pick($this->initiator));
    }

    public function test_same_user_is_not_reused_unless_the_token_was_revoked(): void
    {
        $this->openSession($this->initiator, $this->legalEntity->uuid, 'new-token');

        $this->assertNull($this->job()->pick($this->initiator));
        $this->assertTrue($this->initiator->is($this->job()->pick($this->initiator, 'old-token')));
    }

    public function test_same_user_with_the_revoked_token_is_not_reused(): void
    {
        $this->openSession($this->initiator, $this->legalEntity->uuid, 'old-token');

        $this->assertNull($this->job()->pick($this->initiator, 'old-token'));
    }

    public function test_the_bound_session_of_the_same_user_wins_over_a_stale_one(): void
    {
        $this->openSession($this->initiator, $this->legalEntity->uuid, 'old-token', null, null, false);
        $this->openSession($this->initiator, $this->legalEntity->uuid, 'new-token');

        $this->assertTrue($this->initiator->is($this->job()->pick($this->initiator, 'old-token')));
        $this->assertSame('new-token', $this->job()->tokenOf($this->initiator->refresh()));
    }

    public function test_colleague_is_chosen_when_the_initiator_session_is_not_usable(): void
    {
        $this->openSession($this->initiator, $this->legalEntity->uuid, 'old-token');
        $colleague = $this->createUser($this->legalEntity);
        $this->openSession($colleague, $this->legalEntity->uuid, 'colleague-token');

        $this->assertTrue($colleague->is($this->job()->pick($this->initiator, 'old-token')));
    }

    public function test_token_rejected_earlier_in_the_chain_is_not_taken_again(): void
    {
        $this->openSession($this->initiator, $this->legalEntity->uuid, 'token-a');
        $colleague = $this->createUser($this->legalEntity);
        $this->openSession($colleague, $this->legalEntity->uuid, 'token-b');

        // The chain A -> B -> A: B has just been rejected and A was rejected before
        $this->assertNull($this->job()->pick($colleague, 'token-b', [hash('sha256', 'token-a')]));
        $this->assertTrue($this->initiator->is($this->job()->pick($colleague, 'token-b')));
    }

    #[TestWith([403])]
    #[TestWith([429])]
    public function test_replacements_cannot_cycle_back_to_a_denied_party(int $code): void
    {
        Bus::fake();
        Notification::fake();
        $colleague = $this->createUser($this->legalEntity);
        $this->openSession($this->initiator, $this->legalEntity->uuid, 'token-a');
        $this->openSession($colleague, $this->legalEntity->uuid, 'token-b');
        $job = new DivisionSync($this->legalEntity);
        $deadline = now()->addMinutes(4)->timestamp;
        $queueJob = $this->mock(Job::class);
        $queueJob->shouldReceive('attempts')->andReturn(3);
        $queueJob->shouldReceive('retryUntil')->andReturn($deadline);
        $job->setJob($queueJob);
        [, $batch] = $job->withFakeBatch(options: ['user' => $this->initiator, 'token' => Crypt::encryptString('token-a')]);
        $this->mock(BatchRepository::class)->shouldReceive('delete')->once()->with($batch->id);
        $job->failed(new RuntimeException('Unavailable', $code));
        $replacement = Bus::batched(static fn ($batch) => true)->sole();
        $this->assertTrue($replacement->options['user']->is($colleague));
        $this->assertSame([hash('sha256', 'token-a')], $replacement->options['rejected_tokens']);
        $retry = $replacement->jobs->sole();
        $this->assertSame($deadline, $retry->retryUntil);

        $this->openSession($this->initiator, $this->legalEntity->uuid, 'different-token');
        $retry->withFakeBatch(options: $replacement->options);
        $retry->failed(new RuntimeException('Unavailable', $code));
        Bus::assertBatchCount(1);
        $this->assertSame(JobStatus::PAUSED->value, $this->legalEntity->getEntityStatus(DivisionSync::ENTITY));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_diagnostic_report_polling_accepts_a_job_reader_without_approval_permissions(bool $legacy): void
    {
        Bus::fake();
        Notification::fake();
        $colleague = $this->colleagueWithScope('job:read');
        $link = new EhealthLink(['linkable_type' => DiagnosticReport::class]);
        $job = $legacy
            ? new RemoteEHealthLinksProcessing($link, $this->legalEntity, standalone: true)
            : RemoteEHealthLinksProcessing::forLink($link, $this->legalEntity, standalone: true);
        [, $batch] = $job->withFakeBatch(options: ['user' => $this->initiator, 'token' => Crypt::encryptString('token-a')]);
        $this->mock(BatchRepository::class)->shouldReceive('delete')->once()->with($batch->id);

        $job->failed(new RuntimeException('Unavailable', 401));

        Bus::assertBatched(static fn($batch) => $batch->options['user']->is($colleague));
        Notification::assertNothingSent();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_patient_sync_replacement_only_notifies_the_initiator_of_the_final_outcome(bool $success): void
    {
        Queue::fake();
        $colleague = $this->colleagueWithScope('episode:read');
        $job = new EpisodeFullSync($this->legalEntity, page: 2);
        $batch = Bus::batch([$job])->name(EpisodeFullSync::BATCH_NAME)
            ->withOption('legal_entity_id', $this->legalEntity->id)
            ->withOption('user', $this->initiator)
            ->withOption('token', Crypt::encryptString('token-a'))
            ->withOption('patient_notification', ['user_id' => $this->initiator->id, 'type' => 'episode'])
            ->dispatch();
        $exception = new RuntimeException('Unavailable', 401);
        $batch->recordFailedJob('page-2', $exception);
        $job->failed($exception);
        Queue::assertPushedTimes(EpisodeFullSync::class, 2);
        $retry = Queue::pushed(EpisodeFullSync::class)->last();
        $this->assertTrue($retry->batch()->options['user']->is($colleague));
        $this->assertNull(Bus::findBatch($batch->id));
        $this->assertFalse($this->initiator->notifications()->exists());

        if ($success) {
            $retry->batch()->recordSuccessfulJob('retry-page-2');
        } else {
            $retry->batch()->recordFailedJob('retry-page-2', $exception);
            $retry->failed($exception);
        }

        $data = $this->initiator->notifications()->sole()->data;
        $this->assertSame('episode', $data['type']);
        $this->assertSame($success ? 'completed' : 'paused', $data['action']);
        $this->assertFalse($colleague->notifications()->exists());
    }

    public function test_failed_replacement_dispatch_pauses_the_original_sync(): void
    {
        Notification::fake();
        Exceptions::fake();
        $colleague = $this->createUser($this->legalEntity);
        $this->openSession($colleague, $this->legalEntity->uuid, 'token-b');
        $job = new DivisionSync($this->legalEntity);
        $job->withFakeBatch(options: ['user' => $this->initiator, 'token' => Crypt::encryptString('token-a')]);
        $failure = new RuntimeException('Queue unavailable');
        Bus::shouldReceive('batch')->once()->andThrow($failure);
        $this->mock(BatchRepository::class)->shouldNotReceive('delete');

        $job->failed(new RuntimeException('Unavailable', 403));

        Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception === $failure);
        $this->assertSame(JobStatus::PAUSED->value, $this->legalEntity->getEntityStatus(DivisionSync::ENTITY));
        Notification::assertNothingSentTo($colleague);
    }

    private function colleagueWithScope(string $scope): User
    {
        $colleague = $this->createUser($this->legalEntity, false);
        $permission = Permission::findOrCreate($scope, 'web');
        $permission->legalEntityTypes()->syncWithoutDetaching([$this->legalEntity->legal_entity_type_id]);
        $colleague->givePermissionToParent($permission, Permission::findOrCreate($scope, 'ehealth'));
        $this->openSession($colleague, $this->legalEntity->uuid, 'token-b', [$scope]);

        return $colleague;
    }

    private function job(): DivisionSync
    {
        return new class($this->legalEntity) extends DivisionSync {
            public function pick(User $user, ?string $revokedToken = null, array $rejectedTokenHashes = []): ?User
            {
                return $this->getUserWithActiveSession($user, $revokedToken, $rejectedTokenHashes);
            }

            public function tokenOf(User $user): string
            {
                return $this->getSessionToken($user);
            }
        };
    }

    private function createLegalEntity(): LegalEntity
    {
        $typeId = DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        return LegalEntity::create([
            'uuid' => (string)Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
    }

    private function createUser(LegalEntity $legalEntity, bool $withPermission = true): User
    {
        $party = Party::create([
            'uuid' => (string)Str::uuid(),
            'first_name' => 'Sync',
            'last_name' => 'Tester',
            'tax_id' => (string)random_int(1000000000, 9999999999),
            'birth_date' => '1980-01-01',
            'gender' => 'MALE',
        ]);

        $user = User::create([
            'uuid' => (string)Str::uuid(),
            'email' => 'sync-' . Str::random(8) . '@example.com',
            'password' => Hash::make('password'),
            'party_id' => $party->id,
        ]);

        $employee = Employee::create([
            'uuid' => (string)Str::uuid(),
            'full_name' => 'Sync Tester',
            'employee_type' => Role::OWNER->value,
            'status' => Status::APPROVED->value,
            'legal_entity_id' => $legalEntity->id,
            'is_active' => true,
            'position' => 'Owner',
            'start_date' => now()->format('Y-m-d'),
            'user_id' => $user->id,
            'party_id' => $party->id,
        ]);

        $user->employees()->attach($employee->id);

        if ($withPermission) {
            setPermissionsTeamId($legalEntity->id);
            $user->givePermissionToParent(
                Permission::findOrCreate(self::SCOPE, 'web'),
                Permission::findOrCreate(self::SCOPE, 'ehealth')
            );
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        return $user;
    }

    /**
     * @param  list<string>|null  $scopes
     */
    private function openSession(
        User $user,
        string $legalEntityUuid,
        string $token,
        ?array $scopes = null,
        ?int $expiresAt = null,
        bool $bind = true
    ): void {
        $sessionId = Str::random(40);

        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => base64_encode(serialize([
                config('ehealth.api.oauth.bearer_token') => $token,
                config('ehealth.api.oauth.token_scopes') => $scopes ?? [self::SCOPE],
                'auth_token_expires_at' => $expiresAt ?? now()->addHour()->timestamp,
                'ehealth_legal_entity_uuid' => $legalEntityUuid,
            ])),
            'last_activity' => time(),
        ]);

        if ($bind) {
            $user->forceFill(['session_id' => $sessionId])->save();
        }
    }
}
