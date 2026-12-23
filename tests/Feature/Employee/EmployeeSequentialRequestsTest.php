<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\EmployeeRequest as EmployeeRequestApi;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\Status;
use App\Livewire\Employee\EmployeeEdit;
use App\Livewire\Employee\EmployeeShow;
use App\Livewire\EmployeeRequest\EmployeeRequestIndex;
use App\Livewire\Party\PartyEdit;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Relations\Party;
use App\Models\User;
use App\Services\Employee\EmployeeRequestProcessor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use Tests\Concerns\FakesEmployeeDictionaries;
use Tests\TestCase;

/**
 * Several update requests of one position sent before the earlier ones are synchronized (TV 3.23.1.7).
 */
class EmployeeSequentialRequestsTest extends TestCase
{
    use DatabaseTransactions;
    use FakesEmployeeDictionaries;

    protected LegalEntity $legalEntity;
    protected Party $party;
    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->fakeEmployeeDictionaries();
        Cache::put('knedp_certificate_authority', [], 60);
        $this->legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'is_active' => true, 'status' => 'ACTIVE',
            'legal_entity_type_id' => LegalEntityType::firstOrCreate(['name' => 'OUTPATIENT'])->id,
        ]);
        $this->instance('legalEntity', $this->legalEntity);
        $this->party = Party::create([
            'uuid' => (string) Str::uuid(), 'first_name' => 'Олена', 'last_name' => 'Коваль',
            'birth_date' => '1990-01-01', 'gender' => 'MALE', 'tax_id' => '1234567890', 'no_tax_id' => false,
        ]);
        $this->employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $this->legalEntity->id,
            'legal_entity_uuid' => $this->legalEntity->uuid, 'party_id' => $this->party->id,
            'employee_type' => 'SPECIALIST', 'position' => 'P8', 'status' => Status::APPROVED,
            'start_date' => '2024-01-01', 'is_active' => true,
        ]);
        $this->employee->specialities()->create($this->speciality('THERAPIST', true));
        $this->actingAs(User::create(['email' => Str::uuid() . '@example.test', 'password' => bcrypt('test')]));
        Gate::before(fn(): bool => true);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');
    }

    #[Test]
    public function the_next_request_keeps_the_speciality_of_the_sent_one(): void
    {
        $sent = $this->sentRequest(['THERAPIST', 'SURGERY'], '2026-12-20 10:00:00');

        $component = Livewire::test(
            EmployeeEdit::class,
            ['legalEntity' => $this->legalEntity, 'employee' => $this->employee],
        )->assertSet('employeeRequestId', null);
        $this->assertSame(__('employees.sent_request_loaded'), session('info'));

        $component->set('form.doctor.specialities.2', [
            'speciality' => 'NEUROLOGY', 'specialityOfficio' => false, 'attestationName' => 'Комісія',
            'attestationDate' => '01.01.2020', 'certificateNumber' => 'N-1', 'level' => 'FIRST',
            'qualificationType' => 'AWARDING', 'validToDate' => null,
        ]);
        $next = new ReflectionMethod(EmployeeEdit::class, 'saveDraft')->invoke($component->instance());

        $this->assertNotSame($sent->id, $next->id);
        $this->assertEqualsCanonicalizing(
            ['THERAPIST', 'SURGERY', 'NEUROLOGY'],
            array_column($next->revision->data['doctor']['specialities'], 'speciality'),
        );
        $this->assertSame(RequestStatus::NEW, $sent->fresh()->status);
    }

    #[Test]
    public function personal_data_also_starts_from_the_sent_request(): void
    {
        $this->sentRequest(['THERAPIST', 'SURGERY'], '2026-12-20 10:00:00');

        Livewire::test(PartyEdit::class, ['legalEntity' => $this->legalEntity, 'party' => $this->party])
            ->assertSet('employeeRequestId', null)
            ->assertSet('form.doctor.specialities', $this->hasSpecialities(['THERAPIST', 'SURGERY']));

        $this->assertSame(__('employees.sent_request_loaded'), session('info'));
    }

    #[Test]
    #[TestWith([RequestStatus::REJECTED, RevisionStatus::OUTDATED])]
    #[TestWith([RequestStatus::APPROVED, RevisionStatus::APPLIED])]
    #[TestWith([RequestStatus::NEW, RevisionStatus::OUTDATED])]
    public function a_decided_or_superseded_request_does_not_replace_the_position(
        RequestStatus $status,
        RevisionStatus $revisionStatus,
    ): void {
        $request = $this->sentRequest(['THERAPIST', 'SURGERY'], '2026-12-20 10:00:00');
        $request->update(['status' => $status]);
        $request->revision->update(['status' => $revisionStatus]);

        foreach ([EmployeeEdit::class, EmployeeShow::class] as $component) {
            Livewire::test($component, ['legalEntity' => $this->legalEntity, 'employee' => $this->employee->fresh()])
                ->assertSet('form.doctor.specialities', $this->hasSpecialities(['THERAPIST']));
        }

        $this->assertNull(session('info'));
    }

    #[Test]
    public function the_position_page_tells_about_the_unsynchronized_request(): void
    {
        $this->sentRequest(['THERAPIST', 'SURGERY'], '2026-12-20 10:00:00');

        Livewire::test(EmployeeShow::class, ['legalEntity' => $this->legalEntity, 'employee' => $this->employee])
            ->assertSet('form.doctor.specialities', $this->hasSpecialities(['THERAPIST']))
            ->assertSee(__('employees.sent_request_not_synced'));
    }

    #[Test]
    public function an_accepted_earlier_request_is_approved_and_does_not_replace_the_newer_content(): void
    {
        $earlier = $this->sentRequest(['THERAPIST', 'SURGERY'], '2026-12-20 10:00:00');
        $later = $this->sentRequest(['THERAPIST', 'SURGERY', 'NEUROLOGY'], '2026-12-21 10:00:00');
        $processor = app(EmployeeRequestProcessor::class);
        $this->fakeApprovedDetails();

        $processor->syncSinglePendingRequest($later->fresh(), $this->legalEntity);
        $this->assertSame(RequestStatus::APPROVED, $later->fresh()->status);
        $this->assertSame(RequestStatus::NEW, $earlier->fresh()->status);

        $result = $processor->syncSinglePendingRequest($earlier->fresh(), $this->legalEntity);

        $this->assertSame(EmployeeRequestProcessor::OUTCOME_APPROVED, $result['outcome']);
        $this->assertSame(RequestStatus::APPROVED, $earlier->fresh()->status);
        $this->assertSame(RevisionStatus::OUTDATED, $earlier->fresh()->revision->status);
        $this->assertEqualsCanonicalizing(
            ['THERAPIST', 'SURGERY', 'NEUROLOGY'],
            $this->employee->specialities()->pluck('speciality')->all(),
        );
    }

    #[Test]
    public function a_request_loaded_before_the_newer_one_was_applied_does_not_replace_its_content(): void
    {
        $earlier = $this->sentRequest(['THERAPIST', 'SURGERY'], '2026-12-20 10:00:00');
        $later = $this->sentRequest(['THERAPIST', 'SURGERY', 'NEUROLOGY'], '2026-12-21 10:00:00');
        $processor = app(EmployeeRequestProcessor::class);
        $this->fakeApprovedDetails();

        $processor->syncSinglePendingRequest($later, $this->legalEntity);
        $this->assertSame(RevisionStatus::SENT, $earlier->revision->status);
        $processor->syncSinglePendingRequest($earlier, $this->legalEntity);

        $this->assertSame(RequestStatus::APPROVED, $earlier->fresh()->status);
        $this->assertSame(RevisionStatus::OUTDATED, $earlier->fresh()->revision->status);
        $this->assertEqualsCanonicalizing(
            ['THERAPIST', 'SURGERY', 'NEUROLOGY'],
            $this->employee->specialities()->pluck('speciality')->all(),
        );
    }

    #[Test]
    public function synchronizing_the_later_request_approves_both_accepted_requests(): void
    {
        $earlier = $this->sentRequest(['THERAPIST', 'SURGERY'], '2026-12-20 10:00:00');
        $later = $this->sentRequest(['THERAPIST', 'SURGERY', 'NEUROLOGY'], '2026-12-21 10:00:00');
        $details = Mockery::mock(EHealthResponse::class);
        $details->shouldReceive('validate')->andReturn(['status' => 'APPROVED', 'updated_at' => '2026-12-22T10:00:00Z']);
        $list = Mockery::mock(EHealthResponse::class);
        $list->shouldReceive('validate')->andReturn([['uuid' => $earlier->uuid, 'status' => 'APPROVED']]);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getDetails')->once()->with($later->uuid)->andReturn($details);
        $api->shouldReceive('getMany')->once()->with(['id' => $earlier->uuid])->andReturn($list);
        $this->instance(EmployeeRequestApi::class, $api);

        Livewire::test(EmployeeRequestIndex::class, ['legalEntity' => $this->legalEntity])->call('syncOne', $later->id);

        $this->assertSame(RequestStatus::APPROVED, $later->fresh()->status);
        $this->assertSame(RequestStatus::APPROVED, $earlier->fresh()->status);
        $this->assertSame(RevisionStatus::OUTDATED, $earlier->fresh()->revision->status);
    }

    #[Test]
    #[TestWith([RevisionStatus::SENT, RevisionStatus::APPLIED])]
    #[TestWith([RevisionStatus::OUTDATED, RevisionStatus::OUTDATED])]
    public function the_position_synchronization_keeps_an_outdated_revision(
        RevisionStatus $before,
        RevisionStatus $after,
    ): void {
        $request = $this->sentRequest(['THERAPIST', 'SURGERY'], '2026-12-20 10:00:00');
        $request->revision->update(['status' => $before]);
        $list = Mockery::mock(EHealthResponse::class);
        $list->shouldReceive('validate')->andReturn([['uuid' => $request->uuid, 'status' => 'APPROVED']]);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('withToken')->andReturnSelf();
        $api->shouldReceive('getMany')->once()->with(['id' => $request->uuid])->andReturn($list);
        $this->instance(EmployeeRequestApi::class, $api);

        new ReflectionMethod(EmployeeShow::class, 'syncPendingRequests')
            ->invoke(new EmployeeShow(), $this->employee, 'test-token');

        $this->assertSame(RequestStatus::APPROVED, $request->fresh()->status);
        $this->assertSame($after, $request->fresh()->revision->status);
    }

    /**
     * @param  list<string>  $codes
     */
    protected function hasSpecialities(array $codes): callable
    {
        return fn(array $rows): bool => array_column($rows, 'speciality') === $codes;
    }

    protected function fakeApprovedDetails(): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->andReturn([
            'status' => 'APPROVED', 'updated_at' => '2026-12-22T10:00:00Z',
        ]);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $api->shouldReceive('getDetails')->twice()->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);
    }

    /**
     * @param  list<string>  $codes
     */
    protected function sentRequest(array $codes, string $createdAt): EmployeeRequest
    {
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $this->legalEntity->id,
            'party_id' => $this->party->id, 'employee_id' => $this->employee->id, 'employee_type' => 'SPECIALIST',
            'position' => 'P8', 'status' => RequestStatus::NEW, 'start_date' => '2024-01-01',
        ]);
        EmployeeRequest::whereKey($request->id)->update(['created_at' => $createdAt]);
        $request->revision()->create([
            'status' => RevisionStatus::SENT,
            'data' => [
                'employee_uuid' => $this->employee->uuid,
                'employee_request_data' => [
                    'employee_type' => 'SPECIALIST', 'position' => 'P8', 'start_date' => '2024-01-01',
                ],
                'party' => [
                    'uuid' => $this->party->uuid, 'first_name' => 'Олена', 'last_name' => 'Коваль',
                    'birth_date' => '1990-01-01', 'gender' => 'MALE', 'tax_id' => '1234567890', 'no_tax_id' => false,
                ],
                'documents' => [],
                'phones' => [],
                'doctor' => ['specialities' => array_map(
                    fn(string $code): array => $this->speciality($code, $code === 'THERAPIST'),
                    $codes,
                )],
            ],
        ]);

        return $request->fresh(['revision']);
    }

    /**
     * @return array<string, mixed>
     */
    protected function speciality(string $code, bool $primary): array
    {
        return [
            'speciality' => $code, 'speciality_officio' => $primary, 'level' => 'FIRST',
            'qualification_type' => 'AWARDING', 'attestation_name' => 'Комісія', 'attestation_date' => '2020-01-01',
            'certificate_number' => 'C-' . $code,
        ];
    }
}
