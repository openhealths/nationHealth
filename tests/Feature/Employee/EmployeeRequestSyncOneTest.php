<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\EmployeeRequest as EmployeeRequestApi;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\Revision;
use App\Services\Employee\EmployeeRequestMatcher;
use App\Services\Employee\EmployeeRequestProcessor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class EmployeeRequestSyncOneTest extends TestCase
{
    use DatabaseTransactions;

    protected function migrateDatabases(): void
    {
        $this->artisan('migrate:fresh', [
            '--path' => [
                database_path('migrations'),
                database_path('migrations/install'),
                database_path('migrations/update/0_1'),
            ],
            '--realpath' => true,
        ]);
    }

    private function makeLegalEntity(): LegalEntity
    {
        $typeId = \Illuminate\Support\Facades\DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? \Illuminate\Support\Facades\DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        return LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
    }

    private function makePendingRequest(LegalEntity $legalEntity, array $overrides = []): EmployeeRequest
    {
        $request = EmployeeRequest::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'legal_entity_id' => $legalEntity->id,
            'status' => RequestStatus::NEW,
            'position' => 'P1',
            'employee_type' => 'DOCTOR',
            'start_date' => '2024-01-10',
            'email' => 'doc@example.com',
        ], $overrides));

        $revision = new Revision([
            'status' => RevisionStatus::PENDING,
            'data' => [
                'party' => [
                    'tax_id' => '1234567890',
                    'first_name' => 'Test',
                    'last_name' => 'Doctor',
                    'second_name' => null,
                ],
                'employee' => [
                    'position' => 'P1',
                    'employee_type' => 'DOCTOR',
                    'start_date' => '2024-01-10',
                ],
            ],
        ]);
        $request->revision()->save($revision);
        $request->load('revision');

        return $request;
    }

    #[Test]
    public function sync_fails_when_request_is_not_pending(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity, [
            'status' => RequestStatus::APPROVED,
        ]);

        $result = app(EmployeeRequestProcessor::class)->syncSinglePendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequestProcessor::OUTCOME_FAILED, $result['outcome']);
    }

    #[Test]
    public function sync_fails_without_session_token(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->forget(config('ehealth.api.oauth.bearer_token'));

        $result = app(EmployeeRequestProcessor::class)->syncSinglePendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequestProcessor::OUTCOME_FAILED, $result['outcome']);
    }

    /**
     * A decision without a date needs a details sync even for a previously completed request.
     * A dated decision completes a previously partial request.
     *
     * @param  RequestStatus  $status
     * @param  string  $outcome
     * @param  string|null  $updatedAt
     * @param  JobStatus  $initialSyncStatus
     * @return void
     */
    #[Test]
    #[TestWith([RequestStatus::REJECTED, EmployeeRequestProcessor::OUTCOME_REJECTED, null])]
    #[TestWith([RequestStatus::EXPIRED, EmployeeRequestProcessor::OUTCOME_EXPIRED, null])]
    #[TestWith([RequestStatus::REJECTED, EmployeeRequestProcessor::OUTCOME_REJECTED, '2024-06-15T12:00:00Z'])]
    #[TestWith([RequestStatus::EXPIRED, EmployeeRequestProcessor::OUTCOME_EXPIRED, '2024-06-15T12:00:00Z'])]
    #[TestWith([RequestStatus::REJECTED, EmployeeRequestProcessor::OUTCOME_REJECTED, '2024-06-15T12:00:00Z', JobStatus::PARTIAL])]
    #[TestWith([RequestStatus::EXPIRED, EmployeeRequestProcessor::OUTCOME_EXPIRED, '2024-06-15T12:00:00Z', JobStatus::PARTIAL])]
    public function sync_saves_rejected_or_expired_decision(
        RequestStatus $status,
        string $outcome,
        ?string $updatedAt,
        JobStatus $initialSyncStatus = JobStatus::COMPLETED,
    ): void {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity, ['sync_status' => $initialSyncStatus->value]);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $remoteData = [
            'uuid' => $request->uuid,
            'status' => $status->value,
            'inserted_at' => '2024-01-10T10:00:00Z',
        ];
        if ($updatedAt !== null) {
            $remoteData['updated_at'] = $updatedAt;
        }

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn($remoteData);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $result = app(EmployeeRequestProcessor::class)->syncSinglePendingRequest($request, $legalEntity);

        $request->refresh();
        $this->assertSame($outcome, $result['outcome']);
        $this->assertSame($status, $request->status);
        $this->assertSame(RevisionStatus::OUTDATED, $request->revision->status);
        $this->assertSame(
            $updatedAt === null ? JobStatus::PARTIAL->value : JobStatus::COMPLETED->value,
            $request->syncStatus,
        );
        $this->assertSame($updatedAt === null ? null : strtotime($updatedAt), $request->appliedAt?->getTimestamp());
        $this->assertSame(strtotime($remoteData['inserted_at']), $request->insertedAt?->getTimestamp());
    }

    /**
     * Roll back the request decision when updating its revision fails.
     *
     * @param  string  $remoteStatus
     * @return void
     */
    #[Test]
    #[TestWith(['REJECTED'])]
    #[TestWith(['EXPIRED'])]
    public function sync_rolls_back_decision_when_revision_update_fails(string $remoteStatus): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => $remoteStatus,
            'updated_at' => '2024-06-15T12:00:00Z',
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $dispatcher = Revision::getEventDispatcher();
        Revision::setEventDispatcher(clone $dispatcher);

        try {
            Revision::updating(function (Revision $revision) use ($request): void {
                if ($revision->is($request->revision)) {
                    throw new RuntimeException('Simulated revision write failure.');
                }
            });

            $this->assertThrows(
                fn() => app(EmployeeRequestProcessor::class)->syncSinglePendingRequest($request, $legalEntity),
                RuntimeException::class,
                'Simulated revision write failure.',
            );
        } finally {
            Revision::setEventDispatcher($dispatcher);
        }

        $request->refresh();
        $this->assertSame(RequestStatus::NEW, $request->status);
        $this->assertNull($request->appliedAt);
        $this->assertSame(RevisionStatus::PENDING, $request->revision->status);
    }

    #[Test]
    public function sync_returns_pending_when_remote_still_new_without_employee(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'NEW',
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $matcher = Mockery::mock(EmployeeRequestMatcher::class);
        $matcher->shouldNotReceive('findApprovedForRequest');
        $this->instance(EmployeeRequestMatcher::class, $matcher);

        $result = app(EmployeeRequestProcessor::class)->syncSinglePendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequestProcessor::OUTCOME_PENDING, $result['outcome']);
        $this->assertSame(RequestStatus::NEW, $request->fresh()->status);
    }

    #[Test]
    public function sync_returns_pending_when_remote_still_new_even_if_approved_employee_exists(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'NEW',
            // Edit flow: employee already exists, but request is not email-confirmed yet.
            'employee_id' => (string) Str::uuid(),
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $matcher = Mockery::mock(EmployeeRequestMatcher::class);
        $matcher->shouldNotReceive('findApprovedForRequest');
        $this->instance(EmployeeRequestMatcher::class, $matcher);

        $processor = Mockery::mock(EmployeeRequestProcessor::class, [$matcher])->makePartial();
        $processor->shouldAllowMockingProtectedMethods();
        $processor->shouldNotReceive('applyApprovedRequest');

        $result = $processor->syncSinglePendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequestProcessor::OUTCOME_PENDING, $result['outcome']);
        $this->assertSame(RequestStatus::NEW, $request->fresh()->status);
    }

    #[Test]
    public function sync_returns_pending_when_remote_still_signed(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'SIGNED',
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $matcher = Mockery::mock(EmployeeRequestMatcher::class);
        $matcher->shouldNotReceive('findApprovedForRequest');
        $this->instance(EmployeeRequestMatcher::class, $matcher);

        $result = app(EmployeeRequestProcessor::class)->syncSinglePendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequestProcessor::OUTCOME_PENDING, $result['outcome']);
        $this->assertSame(RequestStatus::NEW, $request->fresh()->status);
    }

    #[Test]
    public function sync_applies_when_employee_list_search_resolves_uuid(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $employeeUuid = (string) Str::uuid();
        $updatedAt = '2024-06-15T12:00:00Z';

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'APPROVED',
            'legal_entity_id' => $legalEntity->uuid,
            'position' => 'P1',
            'employee_type' => 'DOCTOR',
            'start_date' => '2024-01-10',
            'updated_at' => $updatedAt,
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $matcher = Mockery::mock(EmployeeRequestMatcher::class);
        $matcher->shouldReceive('findApprovedForRequest')->once()->andReturn([
            'uuid' => $employeeUuid,
            'status' => 'APPROVED',
        ]);
        $this->instance(EmployeeRequestMatcher::class, $matcher);

        $processor = Mockery::mock(EmployeeRequestProcessor::class, [$matcher])->makePartial();
        $processor->shouldAllowMockingProtectedMethods();
        $processor->shouldReceive('applyApprovedRequest')->once()->withArgs(
            function (EmployeeRequest $req, array $payload) use ($request, $employeeUuid, $updatedAt): bool {
                return $req->is($request)
                    && ($payload['employee_id'] ?? null) === $employeeUuid
                    && ($payload['status'] ?? null) === 'APPROVED'
                    && ($payload['updated_at'] ?? null) === $updatedAt;
            }
        );

        $result = $processor->syncSinglePendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequestProcessor::OUTCOME_APPROVED, $result['outcome']);
    }

    #[Test]
    public function sync_fails_when_create_cannot_resolve_employee_without_list_match(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'APPROVED',
            'updated_at' => '2024-06-15T12:00:00Z',
            // getDetails must not be treated as a source of employee_id
            'employee_id' => (string) Str::uuid(),
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $matcher = Mockery::mock(EmployeeRequestMatcher::class);
        $matcher->shouldReceive('findApprovedForRequest')->once()->andReturn(null);
        $this->instance(EmployeeRequestMatcher::class, $matcher);

        $processor = Mockery::mock(EmployeeRequestProcessor::class, [$matcher])->makePartial();
        $processor->shouldAllowMockingProtectedMethods();
        $processor->shouldNotReceive('applyApprovedRequest');

        $result = $processor->syncSinglePendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequestProcessor::OUTCOME_FAILED, $result['outcome']);
    }
}
