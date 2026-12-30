<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\Employee as EmployeeApi;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\Employee\Model as EmployeeData;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Enums\Status;
use App\Jobs\EmployeeSync;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Relations\Party;
use App\Repositories\Repository;
use App\Services\Employee\EmployeeRequestProcessor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Get Employees list / Get Employee details (general-mis 9.15) and their persistence.
 */
class EmployeeSyncContractTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Preserve explicit activity for approved positions when matching a request against the list.
     *
     * @return void
     */
    public function test_list_preserves_both_activity_values_for_approved_positions(): void
    {
        $rows = $this->validateList([
            $this->listItem(['is_active' => true, 'start_date' => '2023-12-30']),
            $this->listItem(['is_active' => false, 'start_date' => '2023-12-16']),
        ]);

        $this->assertSame([true, false], array_column($rows, 'is_active'));
        $this->assertSame(['2023-12-30', '2023-12-16'], array_column($rows, 'start_date'));
    }

    public function test_list_accepts_documented_timestamps_and_statuses_without_is_active(): void
    {
        $divisionUuid = (string) Str::uuid();
        $rows = $this->validateList([
            $this->listItem(['status' => 'ENTERED IN ERROR', 'end_date' => '2025-03-02T10:45:16.000Z', 'division' => ['id' => $divisionUuid]]),
        ]);

        $this->assertSame('ENTERED IN ERROR', $rows[0]['status']);
        $this->assertSame('2024-03-02', $rows[0]['start_date']);
        $this->assertSame('2025-03-02', $rows[0]['end_date']);
        $this->assertArrayNotHasKey('is_active', $rows[0]);
        $this->assertSame($divisionUuid, $rows[0]['division']['uuid']);
    }

    public function test_list_rejects_an_item_without_a_valid_identifier(): void
    {
        $this->expectException(ValidationException::class);

        $this->validateList([$this->listItem(['id' => 'not-a-uuid'])]);
    }

    public function test_details_accept_a_birth_timestamp_and_keep_expiry_dates(): void
    {
        $details = $this->validateDetails($this->detailsItem());

        $this->assertSame('1991-08-19T00:00:00.000Z', $details['party']['birth_date']);
        $this->assertSame('2030-01-01', $details['documents'][0]['expiration_date']);
        $this->assertSame('2027-02-28', $details['specialities'][0]['valid_to_date']);
        $this->assertTrue($details['employee']['is_active']);
    }

    public function test_absent_optional_sections_are_null_and_explicit_empty_ones_are_empty(): void
    {
        $item = $this->detailsItem();
        unset($item['party']['phones'], $item['party']['documents'], $item['party']['declaration_count'], $item['doctor']['qualifications']);
        $item['doctor']['science_degree'] = null;

        $details = $this->validateDetails($item);

        $this->assertNull($details['phones']);
        $this->assertNull($details['documents']);
        $this->assertNull($details['qualifications']);
        $this->assertSame([], $details['scienceDegree']);
    }

    public function test_explicit_empty_phone_and_document_lists_are_empty(): void
    {
        $item = $this->detailsItem();
        $item['party']['phones'] = [];
        $item['party']['documents'] = [];

        $details = $this->validateDetails($item);

        $this->assertSame([], $details['phones']);
        $this->assertSame([], $details['documents']);
    }

    public function test_details_reject_a_document_without_a_number(): void
    {
        $item = $this->detailsItem();
        unset($item['party']['documents'][0]['number']);

        $this->expectException(ValidationException::class);

        $this->validateDetails($item);
    }

    public function test_list_upsert_resolves_known_divisions_and_keeps_rows_with_different_optional_keys(): void
    {
        $legalEntity = $this->legalEntity();
        $division = $this->division($legalEntity);
        $known = $this->employee($legalEntity, ['division_id' => $division->id, 'division_uuid' => $division->uuid]);
        $newUuid = (string) Str::uuid();

        $rows = $this->validateList([
            $this->listItem(['id' => $known->uuid, 'status' => 'STOPPED', 'end_date' => '2025-01-31T00:00:00.000Z', 'division' => ['id' => (string) Str::uuid()]]),
            $this->listItem(['id' => $newUuid, 'division' => ['id' => $division->uuid]]),
        ]);

        Repository::employee()->upsertFromList($rows, $legalEntity);

        $known->refresh();
        $this->assertSame(Status::STOPPED, $known->status);
        $this->assertSame($division->id, $known->divisionId);
        $this->assertSame(JobStatus::PARTIAL->value, $known->getRawOriginal('sync_status'));

        $created = Employee::whereUuid($newUuid)->sole();
        $this->assertSame($division->id, $created->divisionId);
        $this->assertSame($legalEntity->id, $created->legalEntityId);
        $this->assertNull($created->endDate);
    }

    public function test_list_upsert_takes_the_division_from_division_id_without_a_nested_division(): void
    {
        $legalEntity = $this->legalEntity();
        $stale = $this->division($legalEntity);
        $current = $this->division($legalEntity);
        $known = $this->employee($legalEntity, ['division_id' => $stale->id, 'division_uuid' => $stale->uuid]);
        $newUuid = (string) Str::uuid();

        $rows = $this->validateList([
            $this->listItem(['id' => $known->uuid, 'division_id' => $current->uuid]),
            $this->listItem(['id' => $newUuid, 'division_id' => $current->uuid]),
        ]);

        Repository::employee()->upsertFromList($rows, $legalEntity);

        $this->assertSame($current->id, $known->refresh()->divisionId);
        $this->assertSame($current->uuid, $known->divisionUuid);
        $this->assertSame($current->id, Employee::whereUuid($newUuid)->sole()->divisionId);
    }

    public function test_details_apply_employment_and_keep_records_absent_from_the_response(): void
    {
        $legalEntity = $this->legalEntity();
        $employee = $this->employee($legalEntity, ['is_active' => false]);
        $this->assertFalse($employee->fresh()->isActive);
        $employee->party->documents()->create(['type' => 'PASSPORT', 'number' => 'АА000001', 'issued_by' => 'МВС', 'issued_at' => '2010-01-01']);
        $employee->party->phones()->create(['type' => 'MOBILE', 'number' => '+380500000001']);

        $item = $this->detailsItem([
            'id' => $employee->uuid, 'status' => 'DISMISSED', 'position' => 'P2',
            'end_date' => '2025-02-01T00:00:00.000Z',
        ]);
        $item['party']['id'] = $employee->party->uuid;
        unset($item['party']['phones'], $item['party']['documents']);
        $details = $this->validateDetails($item);

        Repository::employee()->updateEmployeeData($employee, objectMapper()->map($details['employee'], EmployeeData::class));
        Repository::employee()->updateDetails(
            $employee,
            $details['party'],
            $details['documents'],
            $details['phones'],
            $details['educations'],
            $details['specialities'],
            $details['qualifications'],
            $details['scienceDegree']
        );

        $employee->refresh();
        $this->assertSame(Status::DISMISSED, $employee->status);
        $this->assertTrue($employee->isActive);
        $this->assertSame('P2', $employee->position);
        $this->assertSame(['АА000001'], $employee->party->documents()->pluck('number')->all());
        $this->assertSame(['+380500000001'], $employee->party->phones()->pluck('number')->all());
        $this->assertSame(['THERAPIST'], $employee->specialities()->pluck('speciality')->all());
    }

    public function test_sync_job_stores_a_validated_list_page(): void
    {
        $legalEntity = $this->legalEntity();
        $division = $this->division($legalEntity);
        $uuid = (string) Str::uuid();
        $rows = $this->validateList([$this->listItem(['id' => $uuid, 'status' => 'ENTERED IN ERROR', 'division' => ['id' => $division->uuid]])]);

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('json')->andReturn([]);
        $response->shouldReceive('validate')->once()->andReturn($rows);
        $job = new EmployeeSync($legalEntity);
        (new ReflectionMethod($job, 'processResponse'))->invoke($job, $response);

        $employee = Employee::whereUuid($uuid)->sole();
        $this->assertSame(Status::ENTERED_IN_ERROR, $employee->status);
        $this->assertSame($division->id, $employee->divisionId);
        $this->assertSame($legalEntity->id, $employee->legalEntityId);
    }

    public function test_applied_request_keeps_the_revision_science_degree(): void
    {
        $legalEntity = $this->legalEntity();
        $employee = $this->employee($legalEntity);
        $employee->scienceDegree()->create($this->scienceDegree('OLD-DIPLOMA'));
        $request = $this->approvedRequest($employee, ['science_degree' => $this->scienceDegree('NEW-DIPLOMA')]);

        app(EmployeeRequestProcessor::class)->applyApprovedRequest($request, ['employee_id' => $employee->uuid, 'status' => 'APPROVED']);

        $this->assertSame('NEW-DIPLOMA', $employee->fresh()->scienceDegree?->diplomaNumber);
    }

    public function test_applied_request_without_a_science_degree_clears_it(): void
    {
        $legalEntity = $this->legalEntity();
        $employee = $this->employee($legalEntity);
        $employee->scienceDegree()->create($this->scienceDegree('OLD-DIPLOMA'));
        $request = $this->approvedRequest($employee, []);

        app(EmployeeRequestProcessor::class)->applyApprovedRequest($request, ['employee_id' => $employee->uuid, 'status' => 'APPROVED']);

        $this->assertNull($employee->fresh()->scienceDegree);
    }

    private function approvedRequest(Employee $employee, array $doctor): EmployeeRequest
    {
        $request = EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $employee->legalEntityId,
            'employee_id' => $employee->id, 'party_id' => $employee->partyId, 'status' => RequestStatus::NEW,
            'employee_type' => $employee->employeeType, 'position' => $employee->position, 'start_date' => '2017-03-02',
        ]);
        $request->revision()->create([
            'status' => RevisionStatus::PENDING,
            'data' => [
                'employee_uuid' => $employee->uuid,
                'party' => ['tax_id' => '3126509816', 'first_name' => 'Петро', 'last_name' => 'Іванов'],
                'employee_request_data' => ['employee_type' => $employee->employeeType, 'position' => $employee->position, 'start_date' => '2017-03-02'],
                'documents' => [['type' => 'PASSPORT', 'number' => 'АА000001']],
                'phones' => [['type' => 'MOBILE', 'number' => '+380500000001']],
                'doctor' => $doctor,
            ],
        ]);

        return $request->fresh(['revision']);
    }

    private function scienceDegree(string $diplomaNumber): array
    {
        return [
            'country' => 'UA', 'city' => 'Київ', 'degree' => 'PhD', 'institution_name' => 'Академія Богомольця',
            'diploma_number' => $diplomaNumber, 'speciality' => 'Терапія', 'issued_date' => '2015-06-01',
        ];
    }

    private function validateList(array $items): array
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('getData')->andReturn($items);

        return (new ReflectionMethod(EmployeeApi::class, 'validateMany'))->invoke(new EmployeeApi(), $response, true);
    }

    private function validateDetails(array $item): array
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('getData')->andReturn($item);
        $api = new EmployeeApi();
        $api->groupByEntities = true;

        return (new ReflectionMethod(EmployeeApi::class, 'validateDetails'))->invoke($api, $response);
    }

    private function listItem(array $overrides = []): array
    {
        return array_replace([
            'id' => (string) Str::uuid(), 'position' => 'P1', 'employee_type' => 'DOCTOR', 'status' => 'APPROVED',
            'minfin_validation_status' => 'VERIFICATION_NEEDED', 'start_date' => '2024-03-02T10:45:16.000Z',
            'party' => [
                'id' => (string) Str::uuid(), 'first_name' => 'Петро', 'last_name' => 'Іванов', 'tax_id' => '3126509816',
                'verification_status' => 'VERIFIED', 'minfin_validation_status' => 'VERIFICATION_NEEDED',
            ],
        ], $overrides);
    }

    private function detailsItem(array $overrides = []): array
    {
        return array_replace([
            'id' => (string) Str::uuid(), 'position' => 'P8', 'start_date' => '2017-03-02T10:45:16.000Z',
            'status' => 'APPROVED', 'minfin_validation_status' => 'VERIFICATION_NEEDED', 'is_active' => true,
            'employee_type' => 'DOCTOR', 'division' => ['id' => (string) Str::uuid()],
            'party' => [
                'id' => (string) Str::uuid(), 'first_name' => 'Петро', 'last_name' => 'Іванов',
                'birth_date' => '1991-08-19T00:00:00.000Z', 'gender' => 'MALE', 'no_tax_id' => false,
                'tax_id' => '3126509816', 'verification_status' => 'NOT_VERIFIED', 'declaration_count' => 0,
                'documents' => [[
                    'type' => 'NATIONAL_ID', 'number' => '123456789', 'issued_by' => '1234',
                    'issued_at' => '2017-02-28', 'expiration_date' => '2030-01-01',
                ]],
                'phones' => [['type' => 'MOBILE', 'number' => '+380503410870']],
            ],
            'doctor' => [
                'educations' => [[
                    'country' => 'UA', 'city' => 'Київ', 'institution_name' => 'Академія Богомольця',
                    'diploma_number' => 'DD123543', 'degree' => 'MASTER', 'speciality' => 'Педіатр',
                ]],
                'specialities' => [[
                    'speciality' => 'THERAPIST', 'speciality_officio' => true, 'level' => 'FIRST',
                    'qualification_type' => 'AWARDING', 'attestation_name' => 'Академія Богомольця',
                    'attestation_date' => '2017-02-28', 'valid_to_date' => '2027-02-28', 'certificate_number' => 'AB/21331',
                ]],
                'qualifications' => [],
            ],
        ], $overrides);
    }

    private function legalEntity(): LegalEntity
    {
        $type = LegalEntityType::firstOrCreate(['name' => 'PRIMARY_CARE']);

        return LegalEntity::create(['uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $type->id, 'is_active' => true]);
    }

    private function division(LegalEntity $legalEntity): Division
    {
        return Division::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'name' => 'Division',
            'type' => 'CLINIC', 'status' => 'ACTIVE', 'email' => 'division-'.Str::random(8).'@example.com',
        ]);
    }

    private function employee(LegalEntity $legalEntity, array $attributes = []): Employee
    {
        $party = Party::create([
            'uuid' => (string) Str::uuid(), 'first_name' => 'Петро', 'last_name' => 'Іванов',
            'birth_date' => '1991-08-19', 'gender' => 'MALE', 'tax_id' => '3126509816',
        ]);

        return Employee::create(array_replace([
            'uuid' => (string) Str::uuid(), 'employee_type' => 'DOCTOR', 'position' => 'P8',
            'start_date' => '2017-03-02', 'status' => Status::APPROVED->value, 'is_active' => true,
            'legal_entity_id' => $legalEntity->id, 'party_id' => $party->id,
        ], $attributes));
    }
}
