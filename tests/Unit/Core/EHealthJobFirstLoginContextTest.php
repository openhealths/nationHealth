<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Classes\eHealth\EHealthResponse;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Jobs\CompleteSync;
use App\Jobs\DivisionSync;
use App\Jobs\EmployeeDetailsUpsert;
use App\Jobs\EmployeeRequestDetailsUpsert;
use App\Jobs\EmployeeRoleSync;
use App\Livewire\Employee\EmployeeIndex;
use App\Livewire\EmployeeRole\EmployeeRoleIndex;
use App\Livewire\LegalEntity\LegalEntityDetails;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\User;
use App\Notifications\SyncNotification;
use Closure;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Bus\BatchRepository;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

class EHealthJobFirstLoginContextTest extends TestCase
{
    private LegalEntity $legalEntity;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Notification::fake();

        $this->legalEntity = Mockery::mock(LegalEntity::class)->makePartial();
        $this->legalEntity->forceFill([
            'id' => 2,
            'sync_status' => JobStatus::PROCESSING->value,
            'division_sync_status' => JobStatus::COMPLETED->value,
            'employee_sync_status' => JobStatus::PROCESSING->value,
        ]);
        // Keep model status checks real; replace only schema access and persistence.
        $this->legalEntity->shouldReceive('setEntityStatus')->andReturnUsing(
            fn (JobStatus $status, string $entityType = '') => $this->legalEntity->setAttribute(
                $entityType . 'sync_status',
                $status->value
            )
        );
        $this->app->instance('legalEntity', $this->legalEntity);
        $this->user = new User();
        $this->user->id = 1;
    }

    /**
     * Forward each pending employee once across employee and request details jobs.
     *
     * @param  array<int, int>  $firstIds
     * @param  array<int, int>  $secondIds
     * @param  array<int, int>  $requestIds
     * @param  list<int>  $expected
     * @return void
     * @throws \ReflectionException
     */
    #[TestWith([[12], [34], [], [12, 34]], 'overlapping list offsets')]
    #[TestWith([[12 => 12, 34 => 34], [34 => 34], [56 => 56], [12, 34, 56]], 'legacy IDs and duplicates')]
    #[TestWith([[1 => 1], [12, 34], [56, 78], [1, 12, 34, 56, 78]], 'employee ID matches a list offset')]
    #[TestWith([[], [], [], []], 'no queued IDs')]
    public function test_chained_details_forward_all_pending_employee_ids(
        array $firstIds,
        array $secondIds,
        array $requestIds,
        array $expected
    ): void {
        $request = new EmployeeRequestDetailsUpsert(new EmployeeRequest(), $this->legalEntity, pendingEmployeeIds: $requestIds);
        $second = new EmployeeDetailsUpsert(new Employee(), $this->legalEntity, $request, pendingEmployeeIds: $secondIds);
        $first = new EmployeeDetailsUpsert(new Employee(), $this->legalEntity, $second, pendingEmployeeIds: $firstIds);
        $options = ['sync_entity' => LegalEntity::ENTITY_EMPLOYEE_REQUEST];
        $first->withFakeBatch(options: $options);
        $second->withFakeBatch(options: $options);

        $next = new ReflectionMethod(EmployeeDetailsUpsert::class, 'getNextEntityJob');
        $this->assertSame($second, $next->invoke($first));
        $this->assertSame($request, $next->invoke($second));
        $ids = new ReflectionProperty($request, 'pendingEmployeeIds')->getValue($request);
        $this->assertEqualsCanonicalizing($expected, array_values($ids));
    }

    public function test_exhausted_detail_job_can_be_resumed_from_employees_without_relogin(): void
    {
        $job = new EmployeeDetailsUpsert(new Employee(), $this->legalEntity);
        $job->withFakeBatch(options: ['user' => $this->user, 'sync_entity' => '']);

        // The worker can call failed() before middleware() or handle() on the last attempt.
        $job->failed(new MaxAttemptsExceededException('Attempted too many times'));

        $this->assertSame(JobStatus::FAILED->value, $this->legalEntity->getEntityStatus());
        $this->assertSame(JobStatus::FAILED->value, $this->legalEntity->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE));
        $this->assertFalse((new EmployeeIndex())->isSync());
        $this->assertFalse((new LegalEntityDetails())->isSync());
        $this->assertTrue((new EmployeeRoleIndex())->isSync());

        $this->actingAs($this->user);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'fresh-token');
        $failedBatch = (object)['id' => 'failed-batch', 'name' => EmployeeDetailsUpsert::BATCH_NAME];
        $component = Mockery::mock(EmployeeIndex::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $component->shouldReceive('findFailedBatchesByLegalEntity')->once()->with(2, 'ASC')
            ->andReturn(collect([$failedBatch]));
        $component->shouldReceive('restartBatch')->once()->with(
            $failedBatch,
            $this->user,
            Mockery::on(fn (string $token): bool => Crypt::decryptString($token) === 'fresh-token'),
            $this->legalEntity,
            Mockery::type(Closure::class)
        )->andReturnTrue();

        $component->sync();

        $this->assertNull(session('error'));
    }

    /**
     * Only a Cloudflare block should pause immediately without looking for another user.
     *
     * @return void
     */
    public function test_cloudflare_block_pauses_first_login_without_changing_users(): void
    {
        $job = Mockery::mock(EmployeeDetailsUpsert::class . '[getUserWithActiveSession]', [new Employee(), $this->legalEntity])
            ->shouldAllowMockingProtectedMethods();
        $job->shouldNotReceive('getUserWithActiveSession');
        $job->withFakeBatch(options: ['user' => $this->user, 'sync_entity' => '']);
        $job->withFakeQueueInteractions();
        $middleware = collect($job->middleware())->whereInstanceOf(FailOnException::class)->sole();

        foreach (['{"error":{"message":"Access denied"}}', '<html id="cf-error-details">Blocked</html>'] as $body) {
            $exception = new EHealthResponseException(new Response(new PsrResponse(403, ['CF-Ray' => 'abc123'], $body)));
            try {
                $middleware->handle($job, static fn () => throw $exception);
                $this->fail('Expected the worker to receive the exception.');
            } catch (EHealthResponseException $caught) {
                $this->assertSame($exception, $caught);
            }

            if (str_starts_with($body, '{')) {
                $job->assertNotFailed();
                continue;
            }

            $job->assertFailedWith($exception);
            $job->failed($exception);
        }

        $this->assertSame(JobStatus::PAUSED->value, $this->legalEntity->getEntityStatus());
        $this->assertSame(JobStatus::PAUSED->value, $this->legalEntity->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE));
        Bus::assertNothingBatched();
        Notification::assertSentTo($this->user, SyncNotification::class, function (SyncNotification $notification): bool {
            $data = $notification->toArray($this->user);

            return $data['action'] === 'paused' && str_contains($data['message'], __('errors.ehealth.messages.temporarily_unavailable'));
        });
    }

    public function test_rate_limited_detail_job_pauses_the_overall_first_login_sync(): void
    {
        $job = Mockery::mock(EmployeeDetailsUpsert::class . '[getUserWithActiveSession]', [new Employee(), $this->legalEntity])
            ->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('getUserWithActiveSession')->once()->andReturnNull();
        $job->withFakeBatch(options: ['user' => $this->user, 'sync_entity' => '']);

        $job->failed(new RuntimeException('Too many requests', 429));

        $this->assertSame(JobStatus::PAUSED->value, $this->legalEntity->getEntityStatus());
        $this->assertSame(JobStatus::PAUSED->value, $this->legalEntity->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE));
        $this->assertFalse((new EmployeeIndex())->isSync());
        Bus::assertNothingBatched();
    }

    #[DataProvider('manualBatchOptions')]
    public function test_manual_detail_sync_failure_keeps_overall_sync_completed(array $options): void
    {
        $this->legalEntity->setAttribute('sync_status', JobStatus::COMPLETED->value);
        $job = new EmployeeDetailsUpsert(new Employee(), $this->legalEntity);
        $job->withFakeBatch(options: ['user' => $this->user, ...$options]);

        $job->failed(new MaxAttemptsExceededException('Attempted too many times'));

        $this->assertSame(JobStatus::COMPLETED->value, $this->legalEntity->getEntityStatus());
        $this->assertSame(JobStatus::FAILED->value, $this->legalEntity->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE));
    }

    public static function manualBatchOptions(): array
    {
        return [
            'explicit entity' => [['sync_entity' => LegalEntity::ENTITY_EMPLOYEE]],
            'no sync entity' => [[]],
        ];
    }

    public function test_first_login_flag_still_applies_without_batch_sync_entity(): void
    {
        $job = new DivisionSync($this->legalEntity, isFirstLogin: true);
        $job->withFakeBatch(options: ['user' => $this->user]);

        $job->failed(new MaxAttemptsExceededException('Attempted too many times'));

        $this->assertSame(JobStatus::FAILED->value, $this->legalEntity->getEntityStatus());
    }

    public function test_detail_job_restores_first_login_context_before_handling(): void
    {
        $nextJob = new EmployeeRoleSync($this->legalEntity, isFirstLogin: true);
        $job = Mockery::mock(EmployeeDetailsUpsert::class . '[sendRequest,processResponse]', [new Employee(), $this->legalEntity, $nextJob])
            ->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('sendRequest')->once()->with('token')->andReturnNull();
        $job->shouldReceive('processResponse')->once()->with(null);
        $job->withFakeBatch(options: [
            'user' => $this->user,
            'token' => Crypt::encryptString('token'),
            'sync_entity' => '',
        ]);
        $job->middleware();
        $this->expectOutputString('');

        $job->handle();

        $this->assertTrue((new \ReflectionProperty($job, 'isFirstLogin'))->getValue($job));
        Bus::assertBatched(fn ($batch): bool => $batch->jobs[0] === $nextJob && $batch->options['sync_entity'] === '');
        $this->assertSame(JobStatus::PROCESSING->value, $this->legalEntity->getEntityStatus());
    }

    public function test_worker_reports_sync_steps_without_identifiers_or_tokens(): void
    {
        $final = new CompleteSync($this->legalEntity);
        $job = Mockery::mock(EmployeeDetailsUpsert::class . '[sendRequest,processResponse]', [new Employee(), $this->legalEntity, $final])
            ->shouldAllowMockingProtectedMethods();
        $response = new EHealthResponse(new PsrResponse(200, [], '{"paging":{"page_number":1,"total_pages":1}}'));
        $job->shouldReceive('sendRequest')->once()->andReturn($response);
        $job->shouldReceive('processResponse')->once()->with($response);
        $options = ['user' => $this->user, 'token' => Crypt::encryptString('private-token'), 'sync_entity' => ''];
        $job->withFakeBatch(options: $options);
        $final->withFakeBatch(options: $options);
        $this->expectOutputString(implode(PHP_EOL, [
            '[sync] EmployeeDetailsSync: Processing page 1',
            '[sync] EmployeeDetailsSync: Response page: 1 of 1',
            '[sync] EmployeeDetailsSync: Scheduling next job: CompleteSync',
            '[sync] EmployeeDetailsSync: Completed',
            '[sync] CompleteSync: Finalizing synchronization',
            '[sync] CompleteSync: Completed',
        ]) . PHP_EOL);

        $argv = $_SERVER['argv'];
        try {
            $_SERVER['argv'] = ['artisan', 'queue:work', '--queue=sync'];
            $job->middleware();
            $job->handle();
            $final->middleware();
            $final->handle();
        } finally {
            $_SERVER['argv'] = $argv;
        }
    }

    public function test_automatic_retry_preserves_first_login_context_and_remaining_chain(): void
    {
        $nextJob = new EmployeeRoleSync($this->legalEntity, isFirstLogin: true);
        $job = Mockery::mock(EmployeeDetailsUpsert::class . '[getUserWithActiveSession,getToken]', [new Employee(), $this->legalEntity, $nextJob])
            ->shouldAllowMockingProtectedMethods();
        $job->shouldReceive('getUserWithActiveSession')->once()->andReturn($this->user);
        $job->shouldReceive('getToken')->once()->andReturn('fresh-token');
        [, $oldBatch] = $job->withFakeBatch(options: ['user' => $this->user, 'sync_entity' => '']);
        $this->mock(BatchRepository::class)->shouldReceive('delete')->once()->with($oldBatch->id);

        $job->failed(new RuntimeException('Too many requests', 429));

        Bus::assertBatched(function ($batch) use ($nextJob): bool {
            $remainingChain = (function () {
                return $this->nextEntity;
            })->call($batch->jobs[0]);

            return $batch->name === 'FirstLoginSync_retry_EmployeeDetailsSync'
                && $batch->options['sync_entity'] === ''
                && Crypt::decryptString($batch->options['token']) === 'fresh-token'
                && $remainingChain === $nextJob;
        });
    }
}
