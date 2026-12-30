<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetails;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\EHealth;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Enums\Status;
use App\Jobs\EmployeeDetailsUpsert;
use App\Listeners\eHealth\EmployeeCreate as EmployeeCreateListener;
use App\Livewire\Employee\EmployeeEdit;
use App\Livewire\Employee\EmployeePositionAdd;
use App\Livewire\EmployeeRequest\EmployeeRequestEdit;
use App\Livewire\Employee\EmployeeShow;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Relations\Party;
use App\Models\User;
use App\Repositories\EmployeeRepository;
use App\Repositories\Repository;
use App\Services\Employee\EmployeeRequestProcessor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use Tests\Concerns\FakesEmployeeDictionaries;
use Tests\TestCase;

class EmployeeSpecialityOwnershipTest extends TestCase
{
    use DatabaseTransactions;
    use FakesEmployeeDictionaries;

    private LegalEntity $legalEntity;
    private Party $party;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEmployeeDictionaries();
        Cache::put('knedp_certificate_authority', [], 60);
        $type = LegalEntityType::firstOrCreate(['name' => 'OUTPATIENT']);
        $this->legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $type->id, 'is_active' => true,
        ]);
        $this->instance('legalEntity', $this->legalEntity);
        $this->party = Party::create([
            'uuid' => (string) Str::uuid(), 'first_name' => 'Тест', 'last_name' => 'Ізоляція',
            'birth_date' => '1990-01-01', 'gender' => 'MALE', 'tax_id' => '1234567890', 'no_tax_id' => false,
        ]);
        $this->actingAs(User::create(['email' => Str::uuid().'@example.test', 'password' => bcrypt('test')]));
        Gate::before(fn (): bool => true);
    }

    public static function medicalPositions(): array
    {
        return [
            'specialist' => ['OUTPATIENT', 'SPECIALIST', 'THERAPIST'],
            'assistant' => ['OUTPATIENT', 'ASSISTANT', 'NURSING'],
            'doctor' => ['PRIMARY_CARE', 'DOCTOR', 'FAMILY_DOCTOR'],
        ];
    }

    #[DataProvider('medicalPositions')]
    public function test_show_and_edit_only_load_the_current_positions_certificates(string $legalEntityType, string $employeeType, string $speciality): void
    {
        $this->legalEntity->type()->associate(LegalEntityType::firstOrCreate(['name' => $legalEntityType]));
        $this->legalEntity->save();
        $employee = $this->employee($employeeType, [$speciality]);
        $other = $this->employee('SPECIALIST', ['SURGERY']);
        $otherRequest = $this->request($other, ['NURSING']);
        $otherRequest->specialities()->create($this->certificate('PEDIATRICIAN'));

        foreach ([EmployeeShow::class, EmployeeEdit::class] as $component) {
            Livewire::test($component, ['legalEntity' => $this->legalEntity, 'employee' => $employee->fresh()])
                ->assertOk()
                ->assertSet('form.doctor.specialities', fn (array $rows): bool => array_column($rows, 'speciality') === [$speciality]);
        }
        $this->assertSame(['SURGERY'], $other->specialities()->pluck('speciality')->all());
    }

    public function test_adding_a_position_starts_with_no_specialities_from_the_party(): void
    {
        $this->request($this->employee('SPECIALIST', ['THERAPIST']), ['NURSING']);
        Livewire::test(EmployeePositionAdd::class, ['legalEntity' => $this->legalEntity, 'party' => $this->party])
            ->assertOk()->assertSet('form.doctor.specialities', []);
    }

    /**
     * Editing a position held by the new owner keeps its own account through approval and synchronization.
     *
     * @return void
     */
    public function test_edit_preserves_the_linked_positions_account_after_owner_replacement(): void
    {
        $formerOwner = User::factory()->create([
            'party_id' => $this->party->id, 'inserted_at' => '2023-01-01 00:00:00',
        ]);
        $currentOwner = User::factory()->create([
            'party_id' => $this->party->id, 'inserted_at' => '2023-06-01 00:00:00',
        ]);
        $this->employee('OWNER', [])->update(['user_id' => $formerOwner->id, 'status' => Status::STOPPED]);
        $this->employee('OWNER', [])->update(['user_id' => $currentOwner->id]);
        $employee = $this->employee('HR', []);
        $employee->update(['user_id' => $currentOwner->id]);

        $editor = Livewire::test(EmployeeEdit::class, ['legalEntity' => $this->legalEntity, 'employee' => $employee])
            ->assertSet('form.party.email', $currentOwner->email)
            ->instance();
        $draft = new ReflectionMethod(EmployeeEdit::class, 'saveDraft')->invoke($editor);
        $this->assertSame($currentOwner->email, $draft->email);
        $this->assertSame($currentOwner->id, $draft->userId);

        // Reopen a draft saved before the fix with the former owner's account.
        $data = $draft->revision->data;
        $data['party']['email'] = $formerOwner->email;
        $draft->revision->update(['data' => $data]);
        $draft->update(['user_id' => $formerOwner->id, 'email' => $formerOwner->email]);
        Livewire::test(EmployeeEdit::class, ['legalEntity' => $this->legalEntity, 'employee' => $employee])
            ->assertSet('form.party.email', $currentOwner->email);

        $editor = Livewire::test(EmployeeRequestEdit::class, [
            'legalEntity' => $this->legalEntity, 'employee_request' => $draft,
        ])->assertSet('form.party.email', $currentOwner->email)->instance();
        $editor->form->party['email'] = $formerOwner->email;
        $saved = new ReflectionMethod(EmployeeRequestEdit::class, 'saveDraft')->invoke($editor);
        $this->assertSame($currentOwner->email, $saved->email);
        $this->assertSame($currentOwner->id, $saved->userId);
        $this->assertSame($currentOwner->email, data_get($saved->revision->data, 'party.email'));

        $saved->update(['uuid' => (string) Str::uuid()]);
        app(EmployeeRequestProcessor::class)->applyApprovedRequest($saved, [
            'employee_id' => $employee->uuid, 'status' => 'APPROVED',
        ]);
        Repository::employee()->syncEmployeeAccounts([], $this->legalEntity);

        $this->assertSame($currentOwner->id, $employee->fresh()->userId);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $currentOwner->id]);
    }

    /**
     * An editable request associates its draft with the account matching the submitted email.
     *
     * @return void
     */
    public function test_an_unlocked_request_edit_can_select_a_different_account(): void
    {
        $previous = User::factory()->create(['party_id' => $this->party->id]);
        $selected = User::factory()->create(['party_id' => $this->party->id]);
        $employee = $this->employee('HR', []);
        $employee->update(['user_id' => $previous->id]);
        $draft = $this->request($employee, []);
        $draft->update(['user_id' => $previous->id, 'email' => $previous->email]);

        $editor = Livewire::test(EmployeeRequestEdit::class, [
            'legalEntity' => $this->legalEntity, 'employee_request' => $draft,
        ])->assertSet('form.party.email', $previous->email)
            ->set('form.party.email', $selected->email)->instance();
        $saved = new ReflectionMethod(EmployeeRequestEdit::class, 'saveDraft')->invoke($editor);

        $this->assertSame($selected->email, $saved->email);
        $this->assertSame($selected->id, $saved->userId);
        $this->assertSame($selected->email, data_get($saved->revision->data, 'party.email'));
        $this->assertSame($previous->id, $employee->fresh()->userId);
    }

    /**
     * Reopening a position must carry the requested email through validation and the signing preview.
     *
     * @param  bool  $isSent
     * @param  bool  $hasAccount
     * @return void
     */
    #[TestWith([false, true], 'draft with another account of the same party')]
    #[TestWith([true, true], 'sent request with another account of the same party')]
    #[TestWith([false, false], 'draft with a new email')]
    #[TestWith([true, false], 'sent request with a new email')]
    public function test_position_edit_keeps_the_email_selected_in_the_request(bool $isSent, bool $hasAccount): void
    {
        [$employee, $previous] = $this->positionForEmailEdit();
        $selected = $hasAccount ? User::factory()->create(['party_id' => $this->party->id]) : null;
        $email = $selected?->email ?? 'new-login@example.test';
        $edit = fn () => Livewire::test(EmployeeEdit::class, [
            'legalEntity' => $this->legalEntity, 'employee' => $employee->fresh(),
        ]);

        $edit()->assertSet('form.party.email', $previous->email)->call('save')->assertHasNoErrors();
        $request = EmployeeRequest::whereEmployeeId($employee->id)->sole();
        Livewire::test(EmployeeRequestEdit::class, [
            'legalEntity' => $this->legalEntity, 'employee_request' => $request,
        ])->set('form.party.email', $email)->call('save')->assertHasNoErrors();
        $this->assertSame($email, $request->refresh()->email);
        $this->assertSame($selected?->id, $request->userId);

        if ($isSent) {
            $request->update(['uuid' => (string) Str::uuid(), 'status' => RequestStatus::NEW]);
            $request->revision->update(['status' => RevisionStatus::SENT]);
        }

        $editor = $edit()->assertSet('employeeRequestId', $isSent ? null : $request->id)
            ->assertSet('form.party.email', $email)
            ->assertSet('canEnterEmail', false)
            ->set('form.party.email', 'forged@example.test')
            ->call('prepareForSigning')->assertHasNoErrors()->assertDispatched('open-request-preview-modal');
        $draft = EmployeeRequest::findOrFail($editor->get('employeeRequestId'));
        $this->assertTrue($draft->isLocalDraft());
        $this->assertSame($isSent, $draft->id !== $request->id);
        $this->assertSame($email, $draft->email);
        $this->assertSame($email, $draft->revision->data['party']['email']);
        $this->assertSame($selected?->id, $draft->userId);
        $this->assertSame($this->party->id, $draft->partyId);
        $this->assertSame($previous->id, $employee->fresh()->userId);
        if ($isSent) {
            $this->assertSame(RevisionStatus::SENT, $request->fresh()->revision->status);
        }
    }

    /**
     * Recheck ownership on save even when the draft was opened before the owner changed.
     *
     * @return void
     */
    public function test_position_edit_uses_the_current_account_if_the_party_becomes_owner_before_save(): void
    {
        [$employee, $current] = $this->positionForEmailEdit();
        $other = User::factory()->create(['party_id' => $this->party->id]);
        $draft = $this->request($employee, []);
        $draft->update(['email' => $other->email, 'user_id' => $other->id]);
        $editor = Livewire::test(EmployeeEdit::class, ['legalEntity' => $this->legalEntity, 'employee' => $employee])
            ->assertSet('form.party.email', $other->email);

        $this->employee('OWNER', [])->update(['user_id' => $current->id]);
        $editor->call('save')->assertHasNoErrors();

        $this->assertSame($current->id, $draft->refresh()->userId);
        $this->assertSame($current->email, $draft->email);
        $this->assertSame($current->email, $draft->revision->data['party']['email']);
    }

    /**
     * The requested email must still pass the tax ID check when a position is reopened.
     *
     * @return void
     */
    public function test_position_edit_rejects_a_request_email_with_a_different_tax_id(): void
    {
        [$employee, $current] = $this->positionForEmailEdit();
        $otherParty = Party::factory()->create(['tax_id' => '0987654321']);
        $other = User::factory()->create(['party_id' => $otherParty->id]);
        $draft = $this->request($employee, []);
        $draft->update(['email' => $other->email, 'user_id' => $other->id]);

        Livewire::test(EmployeeEdit::class, ['legalEntity' => $this->legalEntity, 'employee' => $employee])
            ->call('prepareForSigning')->assertHasErrors(['form.party.taxId'])
            ->assertNotDispatched('open-request-preview-modal');

        $this->assertSame($current->id, $employee->fresh()->userId);
        $this->assertSame($other->email, $draft->fresh()->email);
    }

    /**
     * Create an HR position with all personal data required by the public save action.
     *
     * @return array{Employee, User}
     */
    protected function positionForEmailEdit(): array
    {
        $this->party->phones()->create(['type' => 'MOBILE', 'number' => '+380501112233']);
        $this->party->documents()->create([
            'type' => 'PASSPORT', 'number' => 'СН123456', 'issued_by' => 'РВ ГУ МВС', 'issued_at' => '2010-01-01',
        ]);
        $user = User::factory()->create(['party_id' => $this->party->id]);
        $employee = $this->employee('HR', []);
        $employee->update(['user_id' => $user->id, 'position' => config('ehealth.employee_type.HR.position')[0]]);

        return [$employee, $user];
    }

    public function test_aggregated_person_qualifications_remain_accessible_and_survive_edit_draft_roundtrip(): void
    {
        $employee = $this->employee('SPECIALIST', ['PEDIATRICIAN', 'OBSTETRICS_AND_GYNECOLOGY']);
        $other = $this->employee('ASSISTANT', ['NURSING']);
        $originalRows = $employee->specialities->map(fn ($row) => $row->getRawOriginal())->all();

        foreach ([EmployeeShow::class, EmployeeEdit::class] as $component) {
            Livewire::test($component, ['legalEntity' => $this->legalEntity, 'employee' => $employee->fresh()])
                ->assertOk()
                ->assertSeeHtml('data-speciality-group="position"')
                ->assertSeeHtml('data-speciality-group="person"')
                ->assertSee(__('employees.position_speciality'))
                ->assertSee(__('employees.additional_person_specialities'))
                ->assertSet('form.doctor.specialities', fn (array $rows): bool => count($rows) === 2
                    && $rows[0]['specialityOfficio'] === true && $rows[1]['specialityOfficio'] === false);
        }

        $component = Livewire::test(EmployeeEdit::class, ['legalEntity' => $this->legalEntity, 'employee' => $employee->fresh()]);
        $request = (new ReflectionMethod(EmployeeEdit::class, 'saveDraft'))->invoke($component->instance());
        $saved = collect($request->revision->data['doctor']['specialities'])->keyBy('speciality');
        $this->assertTrue($saved['PEDIATRICIAN']['speciality_officio']);
        $this->assertFalse($saved['OBSTETRICS_AND_GYNECOLOGY']['speciality_officio']);
        $this->assertCount(2, $saved);
        $payload = EHealth::employeeRequest()->schemaCreate($request->revision->data)['employee_request'];
        $this->assertSame($employee->uuid, $payload['employee_id']);
        $payloadSpecialities = collect($payload['specialist']['specialities'])->keyBy('speciality');
        $this->assertCount(2, $payloadSpecialities);
        $this->assertTrue($payloadSpecialities['PEDIATRICIAN']['speciality_officio']);
        $this->assertFalse($payloadSpecialities['OBSTETRICS_AND_GYNECOLOGY']['speciality_officio']);
        $this->assertTrue(Repository::employee()->requestMatchesEmployee($request, $employee));
        $this->assertSame($originalRows, $employee->fresh()->specialities->map(fn ($row) => $row->getRawOriginal())->all());
        $this->assertSame(['NURSING'], $other->specialities()->pluck('speciality')->all());

        Livewire::test(EmployeeEdit::class, ['legalEntity' => $this->legalEntity, 'employee' => $employee->fresh()])
            ->assertSet('form.doctor.specialities', fn (array $rows): bool => count($rows) === 2
                && collect($rows)->firstWhere('speciality', 'OBSTETRICS_AND_GYNECOLOGY')['specialityOfficio'] === false);
    }

    public function test_non_medical_position_does_not_show_professional_blocks_even_when_party_has_qualifications(): void
    {
        $employee = $this->employee('HR', ['OBSTETRICS_AND_GYNECOLOGY']);
        Livewire::test(EmployeeShow::class, ['legalEntity' => $this->legalEntity, 'employee' => $employee])
            ->assertOk()->assertDontSeeHtml('data-speciality-group=');
    }

    public function test_edit_does_not_load_another_positions_draft_even_if_it_was_wrongly_linked(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $request = $this->request($this->employee('ASSISTANT', ['NURSING']), ['NURSING']);
        $request->update(['employee_id' => $employee->id]);
        Livewire::test(EmployeeEdit::class, ['legalEntity' => $this->legalEntity, 'employee' => $employee])
            ->assertOk()->assertSet('employeeRequestId', null)->assertSet('form.employeeType', 'SPECIALIST')
            ->assertSet('form.doctor.specialities', fn (array $rows): bool => array_column($rows, 'speciality') === ['THERAPIST']);
    }

    public function test_a_request_does_not_inherit_certificates_from_a_wrongly_linked_employee(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST', 'SURGERY']);
        $request = $this->request($this->employee('ASSISTANT', ['NURSING']), ['NURSING']);
        $request->update(['employee_id' => $employee->id]);
        Livewire::test(EmployeeRequestEdit::class, ['legalEntity' => $this->legalEntity, 'employee_request' => $request])
            ->assertOk()->assertSet('form.employeeType', 'ASSISTANT')
            ->assertSet('form.doctor.specialities', fn (array $rows): bool => array_column($rows, 'speciality') === ['NURSING']);
    }

    public static function replacementLists(): array
    {
        return ['shorter list' => [['THERAPIST']], 'empty list' => [[]]];
    }

    #[DataProvider('replacementLists')]
    public function test_draft_specialities_replace_the_list_instead_of_leaving_original_tail_rows(array $codes): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST', 'SURGERY']);
        $request = $this->request($employee, $codes);
        Livewire::test(EmployeeEdit::class, ['legalEntity' => $this->legalEntity, 'employee' => $employee])
            ->assertOk()->assertSet('employeeRequestId', $request->id)
            ->assertSet('form.doctor.specialities', fn (array $rows): bool => array_column($rows, 'speciality') === $codes);
    }

    public function test_detail_sync_does_not_relink_a_request_from_another_employee_of_the_same_party(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $other = $this->employee('SPECIALIST', ['SURGERY']);
        $request = $this->request($other, ['SURGERY']);
        $this->syncDetails($employee);
        $this->assertSame($other->id, $request->fresh()->employeeId);
        $this->assertSame(['SURGERY'], $other->specialities()->pluck('speciality')->all());
        $this->assertSame(['THERAPIST'], $employee->specialities()->pluck('speciality')->all());
    }

    public static function existingUserLinks(): array
    {
        return ['resolve user by email' => [false], 'preserve existing user' => [true]];
    }

    #[DataProvider('existingUserLinks')]
    public function test_detail_sync_resolves_request_email_without_hydrating_a_partial_user(bool $hasExistingLink): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $request = $this->request($employee, ['THERAPIST']);
        $emailUser = User::create(['email' => Str::uuid().'@example.test', 'party_id' => $this->party->id, 'password' => bcrypt('test')]);
        $request->update(['uuid' => (string) Str::uuid(), 'email' => $emailUser->email]);
        $expectedUserId = $emailUser->id;
        if ($hasExistingLink) {
            $existingUser = User::create(['email' => Str::uuid().'@example.test', 'party_id' => $this->party->id, 'password' => bcrypt('test')]);
            $employee->update(['user_id' => $existingUser->id]);
            $expectedUserId = $existingUser->id;
        } else {
            $request->update([
                'status' => RequestStatus::APPROVED,
                'sync_status' => JobStatus::COMPLETED->value,
                'applied_at' => '2024-01-02 12:00:00',
            ]);
        }

        $wasStrict = Model::preventsAccessingMissingAttributes();
        Model::preventAccessingMissingAttributes();
        try {
            $this->syncDetails($employee);
        } finally {
            Model::preventAccessingMissingAttributes($wasStrict);
        }

        $this->assertSame($expectedUserId, $employee->fresh()->userId);
        $this->assertSame($employee->id, $request->fresh()->employeeId);
        $this->assertSame(['THERAPIST'], $employee->specialities()->pluck('speciality')->all());
    }

    public function test_detail_sync_does_not_relink_a_request_from_another_party(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $request = $this->request($this->employee('SPECIALIST', ['SURGERY']), ['SURGERY']);
        $otherParty = Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Інший', 'last_name' => 'Працівник']);
        $request->update(['employee_id' => null, 'party_id' => $otherParty->id]);
        $this->syncDetails($employee);
        $this->assertNull($request->fresh()->employeeId);
    }

    public function test_detail_sync_can_link_the_current_positions_unlinked_request(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $request = $this->request($employee, ['THERAPIST']);
        $request->update(['employee_id' => null, 'uuid' => (string) Str::uuid()]);
        $this->syncDetails($employee);
        $this->assertSame($employee->id, $request->fresh()->employeeId);
    }

    public function test_detail_sync_does_not_link_an_unsigned_new_position_draft(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $employee->update(['inserted_at' => '2024-01-01 12:00:00']);
        $request = $this->request($employee, ['SURGERY']);
        $request->update(['employee_id' => null]);
        $this->syncDetails($employee);
        $this->assertNull($request->fresh()->employeeId);
        $this->assertSame('2024-01-01 12:00:00', $employee->fresh()->getRawOriginal('inserted_at'));
    }

    public function test_detail_sync_can_match_a_first_login_request_by_verified_revision_party_identity(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $request = $this->request($employee, ['THERAPIST']);
        $request->update(['employee_id' => null, 'party_id' => null, 'uuid' => (string) Str::uuid()]);
        $data = $request->revision->data;
        unset($data['employee_uuid']);
        $request->revision->update(['data' => $data]);
        $this->syncDetails($employee);
        $this->assertSame($employee->id, $request->fresh()->employeeId);
    }

    public function test_detail_sync_does_not_guess_between_unlinked_requests_for_two_identical_positions(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $first = $this->request($employee, ['THERAPIST']);
        $second = $this->request($employee, ['SURGERY']);
        foreach ([$first, $second] as $request) {
            $request->update(['employee_id' => null, 'uuid' => (string) Str::uuid()]);
        }
        $this->syncDetails($employee);
        $this->assertNull($first->fresh()->employeeId);
        $this->assertNull($second->fresh()->employeeId);
    }

    public function test_a_wrongly_linked_request_cannot_be_saved_or_used_as_a_legacy_certificate_source(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $request = $this->request($this->employee('ASSISTANT', ['NURSING']), ['NURSING']);
        $request->update(['employee_id' => $employee->id]);
        $this->assertSame([], (new EmployeeRepository())->originalSpecialities($request, $this->legalEntity->id, 'SPECIALIST'));
        $editor = Livewire::test(EmployeeRequestEdit::class, ['legalEntity' => $this->legalEntity, 'employee_request' => $request])->instance();
        $this->expectException(ValidationException::class);
        (new ReflectionMethod($editor, 'saveDraft'))->invoke($editor);
    }

    public function test_approved_new_position_specialities_are_applied_only_to_that_employee(): void
    {
        $existing = $this->employee('SPECIALIST', ['THERAPIST']);
        $assistant = new Employee([
            'legal_entity_id' => $this->legalEntity->id, 'party_id' => $this->party->id,
            'employee_type' => 'ASSISTANT', 'position' => 'P3',
        ]);
        $request = $this->request($assistant, ['NURSING']);
        $request->update(['uuid' => (string) Str::uuid()]);
        $newUuid = (string) Str::uuid();
        app(EmployeeRequestProcessor::class)->applyApprovedRequest($request, [
            'employee_id' => $newUuid, 'status' => 'APPROVED', 'is_active' => true,
        ]);
        $assistant = Employee::whereUuid($newUuid)->sole();
        $this->assertNotSame($existing->id, $assistant->id);
        $this->assertSame($assistant->id, $request->fresh()->employeeId);
        $this->assertSame(['NURSING'], $assistant->specialities()->pluck('speciality')->all());
        $this->assertSame(['THERAPIST'], $existing->specialities()->pluck('speciality')->all());
    }

    public function test_edit_ignores_a_foreign_revision_even_when_the_request_columns_match(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $request = $this->request($employee, ['NURSING']);
        $data = $request->revision->data;
        $data['employee_uuid'] = (string) Str::uuid();
        $request->revision->update(['data' => $data]);
        Livewire::test(EmployeeEdit::class, ['legalEntity' => $this->legalEntity, 'employee' => $employee])
            ->assertOk()->assertSet('employeeRequestId', null)
            ->assertSet('form.doctor.specialities', fn (array $rows): bool => array_column($rows, 'speciality') === ['THERAPIST']);
    }

    public static function changedPositionAttributes(): array
    {
        return [
            'position' => ['P3', 'SPECIALIST', 'THERAPIST'],
            'employee type' => ['P8', 'ASSISTANT', 'NURSING'],
            'position and type' => ['P3', 'ASSISTANT', 'NURSING'],
        ];
    }

    #[DataProvider('changedPositionAttributes')]
    public function test_own_edit_with_changed_position_attributes_can_be_reopened_saved_and_applied(string $position, string $employeeType, string $speciality): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $other = $this->employee('SPECIALIST', ['SURGERY']);
        $request = $this->request($employee, [$speciality]);
        $request->update(['position' => $position, 'employee_type' => $employeeType]);
        $data = $request->revision->data;
        $data['employee_request_data']['position'] = $position;
        $data['employee_request_data']['employee_type'] = $employeeType;
        $request->revision->update(['data' => $data]);

        $this->assertSame($request->id, (new EmployeeRepository())->latestDraftForEmployee($employee)?->id);
        Livewire::test(EmployeeEdit::class, ['legalEntity' => $this->legalEntity, 'employee' => $employee])
            ->assertOk()->assertSet('employeeRequestId', $request->id)
            ->assertSet('form.position', $position)->assertSet('form.employeeType', $employeeType);

        $editor = Livewire::test(EmployeeRequestEdit::class, ['legalEntity' => $this->legalEntity, 'employee_request' => $request])->instance();
        $saved = (new ReflectionMethod($editor, 'saveDraft'))->invoke($editor);
        $this->assertSame($request->id, $saved->id);
        $this->assertSame($employee->uuid, $saved->fresh()->revision->data['employee_uuid']);

        app(EmployeeRequestProcessor::class)->applyApprovedRequest($saved->fresh(), ['employee_id' => $employee->uuid, 'status' => 'APPROVED']);
        $this->assertSame($position, $employee->fresh()->position);
        $this->assertSame($employeeType, $employee->fresh()->employeeType);
        $this->assertSame([$speciality], $employee->specialities()->pluck('speciality')->all());
        $this->assertSame(['SURGERY'], $other->specialities()->pluck('speciality')->all());
        $this->assertSame($employee->id, $saved->fresh()->employeeId);
    }

    public function test_linked_legacy_edit_without_revision_uuid_can_change_position_attributes(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $request = $this->request($employee, ['NURSING']);
        $request->update(['position' => 'P3', 'employee_type' => 'ASSISTANT']);
        $data = $request->revision->data;
        unset($data['employee_uuid']);
        $data['employee_request_data'] = ['position' => 'P3', 'employee_type' => 'ASSISTANT'];
        $request->revision->update(['data' => $data]);

        $this->assertTrue((new EmployeeRepository())->requestMatchesEmployee($request->fresh(), $employee));
    }

    public function test_unlinked_request_without_stable_employee_identity_must_still_match_position_attributes(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $request = $this->request($employee, ['NURSING']);
        $request->update(['employee_id' => null, 'position' => 'P3', 'employee_type' => 'ASSISTANT']);
        $data = $request->revision->data;
        unset($data['employee_uuid']);
        $data['employee_request_data'] = ['position' => 'P3', 'employee_type' => 'ASSISTANT'];
        $request->revision->update(['data' => $data]);

        $this->assertFalse((new EmployeeRepository())->requestMatchesEmployee($request->fresh(), $employee));
    }

    public static function conflictingEmployeeIdentity(): array
    {
        return ['employee ID' => ['employee_id'], 'employee UUID' => ['employee_uuid'],
            'legal entity' => ['legal_entity_id'], 'party' => ['party_id']];
    }

    #[DataProvider('conflictingEmployeeIdentity')]
    public function test_changed_position_attributes_do_not_allow_conflicting_employee_identity(string $field): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $other = $this->employee('SPECIALIST', ['SURGERY']);
        $request = $this->request($employee, ['NURSING']);
        $request->update(['position' => 'P3', 'employee_type' => 'ASSISTANT']);
        $data = $request->revision->data;
        $data['employee_request_data'] = ['position' => 'P3', 'employee_type' => 'ASSISTANT'];
        if ($field === 'employee_uuid') {
            $data['employee_uuid'] = $other->uuid;
        } else {
            $value = match ($field) {
                'employee_id' => $other->id,
                'legal_entity_id' => LegalEntity::create(['uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $this->legalEntity->legalEntityTypeId])->id,
                'party_id' => Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Інша', 'last_name' => 'Особа'])->id,
            };
            $request->update([$field => $value]);
        }
        $request->revision->update(['data' => $data]);

        $this->assertFalse((new EmployeeRepository())->requestMatchesEmployee($request->fresh(), $employee));
    }

    public function test_approved_request_cannot_overwrite_a_different_employee_of_the_same_party(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $request = $this->request($this->employee('ASSISTANT', ['NURSING']), ['NURSING']);
        try {
            app(EmployeeRequestProcessor::class)->applyApprovedRequest($request, ['employee_id' => $employee->uuid, 'status' => 'APPROVED']);
            $this->fail('A request for another position must not overwrite this employee.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Cannot apply employee request to a different employee or position.', $exception->getMessage());
        }
        $this->assertSame('SPECIALIST', $employee->fresh()->employeeType);
        $this->assertSame(['THERAPIST'], $employee->specialities()->pluck('speciality')->all());
    }

    public function test_login_matching_does_not_reuse_a_request_linked_to_another_employee_with_identical_fields(): void
    {
        $employee = $this->employee('SPECIALIST', ['THERAPIST']);
        $other = $this->employee('SPECIALIST', ['SURGERY']);
        $request = $this->request($other, ['SURGERY']);
        $remote = [
            'uuid' => $employee->uuid, 'position' => $employee->position, 'employee_type' => $employee->employeeType,
            'start_date' => '2024-01-01', 'party' => ['uuid' => $this->party->uuid, 'tax_id' => $this->party->taxId,
                'first_name' => $this->party->firstName, 'last_name' => $this->party->lastName, 'second_name' => null],
        ];
        $listener = new EmployeeCreateListener();
        $method = new ReflectionMethod($listener, 'findMatchingLocalRequest');
        $this->assertNull($method->invoke($listener, collect([$request]), $remote));
        $remote['uuid'] = $other->uuid;
        $this->assertSame($request->id, $method->invoke($listener, collect([$request]), $remote)?->id);
    }

    private function employee(string $employeeType, array $codes): Employee
    {
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $this->legalEntity->id, 'legal_entity_uuid' => $this->legalEntity->uuid,
            'party_id' => $this->party->id, 'employee_type' => $employeeType, 'position' => $employeeType === 'ASSISTANT' ? 'P3' : 'P8',
            'status' => Status::APPROVED, 'start_date' => '2024-01-01', 'is_active' => true,
        ]);
        foreach ($codes as $index => $code) {
            $employee->specialities()->create($this->certificate($code, $index === 0));
        }

        return $employee;
    }

    private function request(Employee $employee, array $codes): EmployeeRequest
    {
        $request = EmployeeRequest::create([
            'legal_entity_id' => $employee->legalEntityId, 'party_id' => $employee->partyId, 'employee_id' => $employee->id,
            'employee_type' => $employee->employeeType, 'position' => $employee->position, 'start_date' => '2024-01-01',
            'status' => RequestStatus::NEW,
        ]);
        $request->revision()->create([
            'status' => RevisionStatus::PENDING,
            'data' => [
                'employee_uuid' => $employee->uuid,
                'party' => ['uuid' => $this->party->uuid, 'tax_id' => $this->party->taxId, 'first_name' => $this->party->firstName,
                    'last_name' => $this->party->lastName, 'second_name' => null],
                'employee_request_data' => ['employee_type' => $employee->employeeType, 'position' => $employee->position, 'start_date' => '2024-01-01'],
                'doctor' => ['specialities' => array_map(fn (string $code): array => $this->certificate($code), $codes)],
            ],
        ]);

        return $request;
    }

    private function certificate(string $code, bool $primary = true): array
    {
        return [
            'speciality' => $code, 'speciality_officio' => $primary, 'level' => 'SECOND', 'qualification_type' => 'AWARDING',
            'attestation_name' => 'МОЗ', 'attestation_date' => '2024-01-01', 'certificate_number' => 'CERT-'.$code,
        ];
    }

    private function syncDetails(Employee $employee): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'employee' => new EmployeeDetails([
                'uuid' => $employee->uuid, 'status' => Status::APPROVED->value, 'is_active' => true,
                'position' => $employee->position, 'start_date' => '2024-01-01',
            ]),
            'division' => null,
            'party' => ['uuid' => $this->party->uuid], 'documents' => [], 'phones' => [],
            'specialities' => [$this->certificate('THERAPIST')],
        ]);
        $job = new EmployeeDetailsUpsert($employee, $this->legalEntity);
        (new ReflectionMethod($job, 'processResponse'))->invoke($job, $response);
    }
}
