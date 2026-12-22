<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Enums\Status;
use App\Livewire\Employee\EmployeeEdit;
use App\Livewire\Employee\EmployeePositionAdd;
use App\Livewire\Party\PartyEdit;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Relations\Party;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FakesEmployeeDictionaries;
use Tests\TestCase;

/**
 * Hint about a document without an issuer in the forms where documents are locked.
 */
class EmployeeDocumentIssuerHintTest extends TestCase
{
    use DatabaseTransactions;
    use FakesEmployeeDictionaries;

    protected LegalEntity $legalEntity;
    protected Party $party;
    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeEmployeeDictionaries();
        Cache::put('knedp_certificate_authority', [], 60);
        $this->legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'is_active' => true, 'status' => 'ACTIVE',
            'legal_entity_type_id' => LegalEntityType::firstOrCreate(['name' => 'OUTPATIENT'])->id,
        ]);
        $this->instance('legalEntity', $this->legalEntity);
        $this->party = Party::create([
            'uuid' => (string) Str::uuid(), 'first_name' => 'Олена', 'last_name' => 'Коваль',
            'birth_date' => '1990-01-01', 'gender' => 'MALE', 'tax_id' => '2659719350', 'no_tax_id' => false,
        ]);
        $this->party->phones()->create(['type' => 'MOBILE', 'number' => '+380501112233']);
        $this->party->documents()->create([
            'type' => 'PASSPORT', 'number' => 'СН123456', 'issued_by' => null, 'issued_at' => '2010-01-01',
        ]);
        $user = User::create([
            'email' => Str::uuid() . '@example.test', 'password' => bcrypt('test'), 'party_id' => $this->party->id,
        ]);
        $this->employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $this->legalEntity->id,
            'legal_entity_uuid' => $this->legalEntity->uuid, 'party_id' => $this->party->id, 'user_id' => $user->id,
            'employee_type' => 'HR', 'position' => 'P8', 'status' => Status::APPROVED, 'start_date' => '2024-01-01',
            'is_active' => true,
        ]);
        $this->actingAs($user);
        Gate::before(fn (): bool => true);
    }

    #[Test]
    public function locked_documents_point_to_the_personal_data_form(): void
    {
        $hint = __('employees.document_issuer_locked');

        Livewire::test(EmployeePositionAdd::class, ['legalEntity' => $this->legalEntity, 'party' => $this->party]);
        $this->assertSame($hint, session('warning'));

        session()->forget('warning');
        $component = Livewire::test(
            EmployeeEdit::class,
            ['legalEntity' => $this->legalEntity, 'employee' => $this->employee]
        );
        $this->assertSame($hint, session('warning'));

        $component->call('save');
        $this->assertSame([$hint], $component->errors()->get('form.documents.0.issuedBy'));
    }

    #[Test]
    public function editable_documents_keep_the_plain_error(): void
    {
        $component = Livewire::test(PartyEdit::class, ['legalEntity' => $this->legalEntity, 'party' => $this->party]);
        $this->assertNull(session('warning'));

        $component->call('save');
        $this->assertSame(
            [__('validation.custom.employee.document_issuer_required')],
            $component->errors()->get('form.documents.0.issuedBy')
        );
    }

    #[Test]
    public function a_complete_document_opens_without_the_hint(): void
    {
        $this->party->documents()->update(['issued_by' => 'РВ ГУ МВС']);

        Livewire::test(EmployeeEdit::class, ['legalEntity' => $this->legalEntity, 'employee' => $this->employee->fresh()]);

        $this->assertNull(session('warning'));
    }
}
