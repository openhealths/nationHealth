<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Enums\Status;
use App\Livewire\Employee\EmployeeEdit;
use App\Livewire\Employee\Forms\EmployeeForm;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Relations\Party;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Concerns\FakesEmployeeDictionaries;
use Tests\TestCase;

/**
 * Position editor: documents are locked (TV 3.23.1.7.1 personal data is edited elsewhere), but an issuing
 * authority or issue date that is empty in the database can be completed (TV 3.23.1.2.3 makes both required).
 */
class EmployeeEditDocumentIssuanceTest extends TestCase
{
    use DatabaseTransactions;
    use FakesEmployeeDictionaries;

    private LegalEntity $legalEntity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEmployeeDictionaries();
        $type = LegalEntityType::firstOrCreate(['name' => 'OUTPATIENT']);
        $this->legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'is_active' => true, 'legal_entity_type_id' => $type->id,
        ]);
        $this->instance('legalEntity', $this->legalEntity);
        // The editor checks the personal data policy for the signed-in HR user.
        $this->actingAs(User::forceCreate(['email' => Str::uuid().'@example.test', 'password' => bcrypt('test')]));
    }

    public function test_empty_issuance_details_can_be_completed_and_stored_ones_stay(): void
    {
        $employee = $this->employee();
        $employee->party->documents()->create(['type' => 'PASSPORT', 'number' => 'АА000001']);
        $employee->party->documents()->create([
            'type' => 'NATIONAL_ID', 'number' => '123456789', 'issued_by' => '1234', 'issued_at' => '2018-03-01',
        ]);

        $documents = $this->submit($employee, [
            ['type' => 'PASSPORT', 'number' => 'АА000001', 'issuedBy' => 'Подільським РВ', 'issuedAt' => '01.02.2012'],
            ['type' => 'NATIONAL_ID', 'number' => '123456789', 'issuedBy' => 'ПІДМІНА', 'issuedAt' => '01.01.2020'],
        ]);

        $this->assertSame([
            ['type' => 'PASSPORT', 'number' => 'АА000001', 'issuedBy' => 'Подільським РВ', 'issuedAt' => '01.02.2012'],
            ['type' => 'NATIONAL_ID', 'number' => '123456789', 'issuedBy' => '1234', 'issuedAt' => '01.03.2018'],
        ], $documents);
    }

    public function test_document_type_number_and_list_come_from_the_database(): void
    {
        $employee = $this->employee();
        $employee->party->documents()->create(['type' => 'PASSPORT', 'number' => 'АА000001']);

        $documents = $this->submit($employee, [
            // A changed number does not match the stored document, so nothing from it is accepted.
            ['type' => 'PASSPORT', 'number' => 'ЗМІНЕНО', 'issuedBy' => 'МВС', 'issuedAt' => '01.02.2012'],
            ['type' => 'NATIONAL_ID', 'number' => '999999999', 'issuedBy' => 'Додано', 'issuedAt' => '01.01.2020'],
        ]);

        $this->assertSame([
            ['type' => 'PASSPORT', 'number' => 'АА000001', 'issuedBy' => '', 'issuedAt' => ''],
        ], $documents);
    }

    public function test_position_editor_locks_personal_data_but_allows_completing_issuance(): void
    {
        Gate::before(fn (): bool => true);
        $employee = $this->employee();
        $component = new EmployeeEdit();
        $component->form = new EmployeeForm($component, 'form');
        $component->mount($this->legalEntity, $employee);

        $this->assertTrue($component->isPersonalDataLocked);
        $this->assertTrue($component->onlyCompleteDocumentIssuance);
    }

    public function test_owner_documents_are_not_completed_from_employee_pages(): void
    {
        // The owner's personal data is edited only via the legal entity; other abilities stay allowed here.
        Gate::before(fn (User $user, string $ability): ?bool => $ability === 'updatePersonalData' ? null : true);
        $employee = $this->employee();
        $this->employee('OWNER', $employee->party);
        $employee->party->documents()->create(['type' => 'PASSPORT', 'number' => 'АА000001']);

        $component = new EmployeeEdit();
        $component->form = new EmployeeForm($component, 'form');
        $component->mount($this->legalEntity, $employee);

        $this->assertFalse($component->onlyCompleteDocumentIssuance);
        // The server keeps the stored values even if the browser still submits completed issuance details.
        $this->assertSame([
            ['type' => 'PASSPORT', 'number' => 'АА000001', 'issuedBy' => null, 'issuedAt' => null],
        ], $this->submit($employee, [
            ['type' => 'PASSPORT', 'number' => 'АА000001', 'issuedBy' => 'МВС', 'issuedAt' => '01.02.2012'],
        ]));
    }

    /**
     * @param  list<array<string, string>>  $submitted
     * @return list<array<string, string>>
     */
    private function submit(Employee $employee, array $submitted): array
    {
        $component = new EmployeeEdit();
        $component->form = new EmployeeForm($component, 'form');
        (new ReflectionProperty(EmployeeEdit::class, 'employee'))->setValue($component, $employee->fresh());
        $component->isPersonalDataLocked = true;
        $component->onlyCompleteDocumentIssuance = true;
        $component->form->employeeType = $employee->employeeType;
        $component->form->documents = $submitted;

        (new ReflectionMethod(EmployeeEdit::class, 'applyEmployeeTypeBusinessRules'))->invoke($component);

        return $component->form->documents;
    }

    private function employee(string $type = 'HR', ?Party $party = null): Employee
    {
        $party ??= Party::create([
            'uuid' => (string) Str::uuid(), 'first_name' => 'Тест', 'last_name' => 'Документ',
            'birth_date' => '1990-01-01', 'gender' => 'MALE', 'tax_id' => '1234567890', 'no_tax_id' => false,
        ]);

        return Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $this->legalEntity->id, 'party_id' => $party->id,
            'employee_type' => $type, 'position' => 'P8', 'status' => Status::APPROVED,
            'start_date' => '2024-01-01', 'is_active' => true,
        ]);
    }
}
