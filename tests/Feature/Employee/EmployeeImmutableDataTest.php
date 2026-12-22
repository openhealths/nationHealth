<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\Status;
use App\Livewire\Employee\EmployeeEdit;
use App\Livewire\EmployeeRequest\EmployeeRequestEdit;
use App\Livewire\Party\PartyEdit;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Relations\Party;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FakesEmployeeDictionaries;
use Tests\TestCase;

/**
 * Fields that an update of an existing position may not change (TV 3.23.1.7.1).
 */
class EmployeeImmutableDataTest extends TestCase
{
    use DatabaseTransactions;
    use FakesEmployeeDictionaries;

    protected LegalEntity $legalEntity;
    protected Party $party;
    protected Employee $employee;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeEmployeeDictionaries();
        Cache::put('knedp_certificate_authority', [], 60);
        $this->legalEntity = $this->legalEntity();
        $this->instance('legalEntity', $this->legalEntity);
        $this->party = Party::create([
            'uuid' => (string) Str::uuid(), 'first_name' => 'Олена', 'last_name' => 'Коваль',
            'birth_date' => '1990-01-01', 'gender' => 'MALE', 'tax_id' => '2659719350', 'no_tax_id' => false,
        ]);
        $this->party->phones()->create(['type' => 'MOBILE', 'number' => '+380501112233']);
        $this->party->documents()->create([
            'type' => 'PASSPORT', 'number' => 'СН123456', 'issued_by' => 'РВ ГУ МВС', 'issued_at' => '2010-01-01',
        ]);
        $this->user = User::create([
            'email' => Str::uuid() . '@example.test', 'password' => bcrypt('test'), 'party_id' => $this->party->id,
        ]);
        $this->employee = $this->employee($this->legalEntity, $this->user);
        $this->actingAs($this->user);
        Gate::before(fn (): bool => true);
    }

    public static function editors(): array
    {
        return ['position' => ['position'], 'request draft' => ['request'], 'personal data' => ['party']];
    }

    #[Test]
    #[DataProvider('editors')]
    public function submitted_immutable_values_are_replaced_with_the_stored_ones(string $editor): void
    {
        $component = $this->editor($editor)
            ->set('form.party.birthDate', '05.05.1985')
            ->set('form.party.taxId', '3212312312')
            ->set('form.party.noTaxId', true)
            ->set('form.party.firstName', 'Марія')
            ->set('form.position', 'P10')
            ->set('form.employeeType', 'ASSISTANT')
            ->set('form.startDate', '01.02.2020')
            ->set('form.doctor.specialities', [$this->formSpeciality('PEDIATRICIAN', true)])
            ->call('save')
            ->assertHasNoErrors();

        $data = EmployeeRequest::findOrFail($component->get('employeeRequestId'))->revision->data;

        $this->assertSame('1990-01-01', toIsoDate($data['party']['birth_date']));
        $this->assertSame('2659719350', $data['party']['tax_id']);
        $this->assertFalse($data['party']['no_tax_id']);
        $this->assertSame($editor === 'position' ? 'Олена' : 'Марія', $data['party']['first_name']);
        $this->assertSame('P8', $data['employee_request_data']['position']);
        $this->assertSame('SPECIALIST', $data['employee_request_data']['employee_type']);
        $this->assertSame('2024-01-01', toIsoDate($data['employee_request_data']['start_date']));
        $this->assertSame(['THERAPIST'], array_column($data['doctor']['specialities'], 'speciality'));
        $this->assertTrue($data['doctor']['specialities'][0]['speciality_officio']);
        $component->assertSet('form.party.birthDate', '01.01.1990')->assertSet('form.position', 'P8');
    }

    #[Test]
    public function primary_speciality_keeps_its_code_while_its_certificate_and_the_additional_ones_change(): void
    {
        $component = $this->editor('position')
            ->assertSet('isPrimarySpecialityLocked', true)
            ->set('form.doctor.specialities', [
                [...$this->formSpeciality('THERAPIST', true), 'level' => 'HIGHEST', 'certificateNumber' => 'NEW-1'],
                $this->formSpeciality('PEDIATRICIAN', false),
            ])
            ->call('save')
            ->assertHasNoErrors();

        $specialities = EmployeeRequest::findOrFail($component->get('employeeRequestId'))
            ->revision->data['doctor']['specialities'];

        $this->assertSame(['THERAPIST', 'PEDIATRICIAN'], array_column($specialities, 'speciality'));
        $this->assertSame([true, false], array_column($specialities, 'speciality_officio'));
        $this->assertSame('HIGHEST', $specialities[0]['level']);
        $this->assertSame('NEW-1', $specialities[0]['certificate_number']);
    }

    #[Test]
    public function removed_primary_speciality_is_returned_in_a_valid_format(): void
    {
        $component = $this->editor('position')
            ->set('form.doctor.specialities', [])
            ->call('save')
            ->assertHasNoErrors();

        $specialities = EmployeeRequest::findOrFail($component->get('employeeRequestId'))
            ->revision->data['doctor']['specialities'];

        $this->assertSame(['THERAPIST'], array_column($specialities, 'speciality'));
        $this->assertSame('2024-01-01', toIsoDate($specialities[0]['attestation_date']));
    }

    #[Test]
    public function primary_speciality_lock_cannot_be_removed_from_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->editor('position')->set('isPrimarySpecialityLocked', false);
    }

    #[Test]
    public function personal_data_update_uses_the_position_of_the_current_legal_entity(): void
    {
        $foreign = $this->employee($this->legalEntity(), null, '2025-01-01');
        $component = $this->editor('party')->call('save')->assertHasNoErrors();
        $request = EmployeeRequest::findOrFail($component->get('employeeRequestId'));

        $this->assertSame($this->employee->id, $request->employeeId);
        $this->assertNotSame($foreign->uuid, $request->revision->data['employee_uuid']);
    }

    #[Test]
    public function tax_id_of_a_person_without_one_follows_the_new_identity_document(): void
    {
        $this->party->update(['tax_id' => 'СН123456', 'no_tax_id' => true]);
        $documents = [['type' => 'PASSPORT', 'number' => 'СН654321', 'issuedBy' => 'РВ ГУ МВС', 'issuedAt' => '01.01.2012']];
        $component = $this->editor('party')->set('form.documents', $documents)->call('save')->assertHasNoErrors();
        $party = EmployeeRequest::findOrFail($component->get('employeeRequestId'))->revision->data['party'];

        $this->assertTrue($party['no_tax_id']);
        $this->assertSame('СН654321', $party['tax_id']);
    }

    #[Test]
    public function empty_document_issue_date_blocks_only_the_form_where_it_can_be_entered(): void
    {
        $this->party->documents()->update(['issued_at' => null]);

        $this->editor('party')->call('save')->assertHasErrors('form.documents.0.issuedAt');
        $this->editor('position')->call('save')->assertHasNoErrors();
    }

    #[Test]
    public function missing_document_issuer_in_locked_documents_points_to_the_personal_data_form(): void
    {
        $this->party->documents()->update(['issued_by' => null]);
        $error = 'form.documents.0.issuedBy';
        $hint = __('employees.document_issuer_locked');

        $component = $this->editor('position');
        $this->assertSame($hint, session('warning'));
        $component->call('save')->assertHasErrors($error)->assertDispatched(
            'flashMessage',
            fn (string $event, array $params): bool => ($params[0]['message'] ?? null) === $hint
        );
        $this->assertSame([$hint], $component->errors()->get($error));

        session()->forget('warning');
        $component = $this->editor('party')->call('save')->assertHasErrors($error);
        $this->assertNull(session('warning'));
        $this->assertSame(
            [__('validation.custom.employee.document_issuer_required')],
            $component->errors()->get($error)
        );
    }

    #[Test]
    public function complete_locked_documents_open_without_a_warning(): void
    {
        $this->editor('position');

        $this->assertNull(session('warning'));
    }

    #[Test]
    public function errors_of_the_doctor_sections_name_the_field_and_the_section_in_ukrainian(): void
    {
        $empty = ['country' => '', 'city' => '', 'institutionName' => '', 'speciality' => '', 'issuedDate' => ''];
        $component = $this->editor('position')
            ->set('form.doctor.scienceDegree', [...$empty, 'degree' => '', 'diplomaNumber' => ''])
            ->set('form.doctor.educations', [[...$empty, 'degree' => '', 'diplomaNumber' => '']])
            ->set('form.doctor.qualifications', [[...$empty, 'type' => '', 'certificateNumber' => '']])
            ->call('save')
            ->assertHasErrors('form.doctor.scienceDegree.diplomaNumber');
        $errors = $component->errors();

        $this->assertStringContainsString(
            __('forms.diplomaNumber') . ' (' . __('forms.science_degree') . ')',
            $errors->first('form.doctor.scienceDegree.diplomaNumber')
        );
        $this->assertCount(1, $errors->get('form.doctor.scienceDegree.diplomaNumber'));
        $this->assertDoesNotMatchRegularExpression('/[a-z]/i', implode(' ', $errors->all()));
    }

    protected function editor(string $editor): Testable
    {
        return match ($editor) {
            'position' => Livewire::test(EmployeeEdit::class, [
                'legalEntity' => $this->legalEntity, 'employee' => $this->employee->fresh(),
            ]),
            'request' => Livewire::test(EmployeeRequestEdit::class, [
                'legalEntity' => $this->legalEntity, 'employee_request' => $this->request(),
            ]),
            'party' => Livewire::test(PartyEdit::class, [
                'legalEntity' => $this->legalEntity, 'party' => $this->party->fresh(),
            ]),
        };
    }

    protected function legalEntity(): LegalEntity
    {
        return LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'is_active' => true, 'status' => 'ACTIVE',
            'legal_entity_type_id' => LegalEntityType::firstOrCreate(['name' => 'OUTPATIENT'])->id,
        ]);
    }

    protected function employee(LegalEntity $legalEntity, ?User $user, string $startDate = '2024-01-01'): Employee
    {
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $legalEntity->id, 'legal_entity_uuid' => $legalEntity->uuid,
            'party_id' => $this->party->id, 'user_id' => $user?->id, 'employee_type' => 'SPECIALIST', 'position' => 'P8',
            'status' => Status::APPROVED, 'start_date' => $startDate, 'is_active' => true,
        ]);
        $employee->specialities()->create($this->speciality());
        $employee->educations()->create($this->education());

        return $employee;
    }

    protected function request(): EmployeeRequest
    {
        $request = EmployeeRequest::create([
            'legal_entity_id' => $this->legalEntity->id, 'party_id' => $this->party->id, 'employee_id' => $this->employee->id,
            'employee_type' => 'SPECIALIST', 'position' => 'P8', 'start_date' => '2024-01-01', 'status' => RequestStatus::NEW,
        ]);
        $request->revision()->create([
            'status' => RevisionStatus::PENDING,
            'data' => [
                'employee_uuid' => $this->employee->uuid,
                'party' => [
                    'uuid' => $this->party->uuid, 'tax_id' => $this->party->taxId, 'no_tax_id' => false, 'gender' => 'MALE',
                    'first_name' => 'Олена', 'last_name' => 'Коваль', 'second_name' => null, 'birth_date' => '1990-01-01',
                    'email' => $this->user->email,
                ],
                'phones' => [['type' => 'MOBILE', 'number' => '+380501112233']],
                'documents' => [[
                    'type' => 'PASSPORT', 'number' => 'СН123456', 'issued_by' => 'РВ ГУ МВС', 'issued_at' => '2010-01-01',
                ]],
                'employee_request_data' => ['employee_type' => 'SPECIALIST', 'position' => 'P8', 'start_date' => '2024-01-01'],
                'doctor' => ['specialities' => [$this->speciality()], 'educations' => [$this->education()]],
            ],
        ]);

        return $request;
    }

    protected function speciality(): array
    {
        return [
            'speciality' => 'THERAPIST', 'speciality_officio' => true, 'level' => 'SECOND', 'qualification_type' => 'AWARDING',
            'attestation_name' => 'МОЗ', 'attestation_date' => '2024-01-01', 'certificate_number' => 'CERT-1',
        ];
    }

    protected function education(): array
    {
        return [
            'country' => 'UA', 'city' => 'Київ', 'institution_name' => 'НМУ', 'issued_date' => '2012-06-01',
            'diploma_number' => 'ДП123', 'degree' => 'MASTER', 'speciality' => 'Лікар',
        ];
    }

    protected function formSpeciality(string $code, bool $primary): array
    {
        return [
            'speciality' => $code, 'specialityOfficio' => $primary, 'level' => 'SECOND', 'qualificationType' => 'AWARDING',
            'attestationName' => 'МОЗ', 'attestationDate' => '01.01.2024', 'certificateNumber' => 'CERT-' . $code,
        ];
    }
}
