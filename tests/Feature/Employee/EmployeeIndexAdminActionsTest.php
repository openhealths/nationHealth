<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Enums\Status;
use App\Enums\User\Role;
use App\Livewire\Employee\EmployeeIndex;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Models\User;
use App\Policies\EmployeePolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmployeeIndexAdminActionsTest extends TestCase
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

    #[Test]
    public function policy_allows_admin_to_update_approved_employee_without_employee_write_scope(): void
    {
        [$legalEntity, $employee] = $this->createLegalEntityWithApprovedDoctor();
        $this->instance('legalEntity', $legalEntity);

        $admin = Mockery::mock(User::class)->makePartial();
        $admin->shouldReceive('can')->with('employee:write')->andReturn(false);
        $admin->shouldReceive('hasElevatedEmployeeRole')->andReturn(true);

        $response = (new EmployeePolicy())->update($admin, $employee);

        $this->assertTrue($response->allowed());
    }

    #[Test]
    public function policy_denies_update_and_deactivate_when_employee_is_not_approved(): void
    {
        [$legalEntity, $employee] = $this->createLegalEntityWithApprovedDoctor();
        $employee->update(['status' => Status::NEW->value]);
        $this->instance('legalEntity', $legalEntity);

        $admin = Mockery::mock(User::class)->makePartial();
        $admin->shouldReceive('can')->andReturn(true);
        $admin->shouldReceive('hasElevatedEmployeeRole')->andReturn(true);

        $this->assertTrue((new EmployeePolicy())->update($admin, $employee)->denied());
        $this->assertTrue((new EmployeePolicy())->deactivate($admin, $employee)->denied());
    }

    #[Test]
    public function policy_allows_deactivate_for_approved_employee_with_elevated_role(): void
    {
        [$legalEntity, $employee] = $this->createLegalEntityWithApprovedDoctor();
        $this->instance('legalEntity', $legalEntity);

        $admin = Mockery::mock(User::class)->makePartial();
        $admin->shouldReceive('can')->with('employee:deactivate')->andReturn(false);
        $admin->shouldReceive('hasElevatedEmployeeRole')->andReturn(true);

        $this->assertTrue((new EmployeePolicy())->deactivate($admin, $employee)->allowed());
    }

    #[Test]
    public function actions_dropdown_links_admin_to_edit_even_when_employee_has_no_user(): void
    {
        [$legalEntity, $employee] = $this->createLegalEntityWithApprovedDoctor();
        $this->instance('legalEntity', $legalEntity);

        $html = view('livewire.employee.parts.actions-dropdown', [
            'position' => $employee,
            'permissions' => [
                'employee_view' => true,
                'employee_write' => true,
                'employee_deactivate' => true,
                'employee_admin_hr' => true,
                'request_view' => true,
                'request_write' => true,
                'request_delete' => true,
            ],
        ])->render();

        $this->assertStringContainsString(
            route('employee.edit', ['legalEntity' => $legalEntity->id, 'employee' => $employee->id]),
            $html
        );
        $this->assertStringNotContainsString('tryEdit', $html);
    }

    #[Test]
    public function actions_dropdown_allows_edit_when_employee_has_no_user(): void
    {
        [$legalEntity, $employee] = $this->createLegalEntityWithApprovedDoctor();
        $this->instance('legalEntity', $legalEntity);

        $html = view('livewire.employee.parts.actions-dropdown', [
            'position' => $employee,
            'permissions' => [
                'employee_view' => true,
                'employee_write' => true,
                'employee_deactivate' => false,
                'employee_admin_hr' => false,
                'request_view' => false,
                'request_write' => false,
                'request_delete' => false,
            ],
        ])->render();

        $this->assertStringContainsString(
            route('employee.edit', ['legalEntity' => $legalEntity->id, 'employee' => $employee->id]),
            $html
        );
        $this->assertStringNotContainsString('tryEdit', $html);
    }

    #[Test]
    public function actions_dropdown_hides_edit_for_positions_that_are_not_approved(): void
    {
        [$legalEntity, $employee] = $this->createLegalEntityWithApprovedDoctor();
        $this->instance('legalEntity', $legalEntity);
        $editUrl = route('employee.edit', ['legalEntity' => $legalEntity->id, 'employee' => $employee->id]);

        // TV 3.23.1.7: only an active (APPROVED) position can be updated.
        foreach ($this->inactivePositionStatuses() as $status) {
            $employee->status = $status;
            $html = view('livewire.employee.parts.actions-dropdown', [
                'position' => $employee,
                'permissions' => ['employee_view' => true, 'employee_write' => true, 'employee_deactivate' => true],
            ])->render();

            $this->assertStringNotContainsString($editUrl, $html, $status->value);
        }
    }

    #[Test]
    public function policy_explains_a_denied_edit_of_an_inactive_position_with_a_translation(): void
    {
        [$legalEntity, $employee] = $this->createLegalEntityWithApprovedDoctor();
        $this->instance('legalEntity', $legalEntity);

        $admin = Mockery::mock(User::class)->makePartial();
        $admin->shouldReceive('hasElevatedEmployeeRole')->andReturn(true);

        foreach ($this->inactivePositionStatuses() as $status) {
            $employee->status = $status;
            $message = (new EmployeePolicy())->update($admin, $employee)->message();

            $this->assertSame(__('employees.policy.not_approved_no_edit'), $message, $status->value);
            $this->assertStringNotContainsString('employees.policy', $message);
        }
    }

    #[Test]
    public function the_edit_route_is_authorized_by_the_update_policy(): void
    {
        $route = app('router')->getRoutes()->getByName('employee.edit');

        // A denied edit (TV 3.23.1.7) answers 403 with the translated policy reason.
        $this->assertContains('can:update,employee', $route->gatherMiddleware());
    }

    #[Test]
    public function request_error_message_translates_missing_employee_deactivate_allowance(): void
    {
        $component = new EmployeeIndex();
        $method = new \ReflectionMethod(EmployeeIndex::class, 'translateRequestError');
        $method->setAccessible(true);

        $translated = $method->invoke(
            $component,
            '403: Your scope does not allow to access this resource. Missing allowances: employee:deactivate'
        );

        $this->assertSame(
            __('employees.errors.missing_allowance_employee_deactivate'),
            $translated
        );
    }

    #[Test]
    public function party_verification_meta_blade_gate_hides_for_non_elevated(): void
    {
        $snippet = <<<'BLADE'
            @if($permissions['employee_admin_hr'])
                <span data-tax>{{ __('forms.tax_id') }}: {{ $partyTaxId }}</span>
                <span data-verif>{{ __('party_verification.status') }}: {{ $partyVerificationLabel }}</span>
            @endif
        BLADE;

        $elevated = \Illuminate\Support\Facades\Blade::render($snippet, [
            'permissions' => ['employee_admin_hr' => true],
            'partyTaxId' => '3461807396',
            'partyVerificationLabel' => 'Потребує верифікації',
        ]);
        $this->assertStringContainsString('3461807396', $elevated);
        $this->assertStringContainsString('Потребує верифікації', $elevated);

        $restricted = \Illuminate\Support\Facades\Blade::render($snippet, [
            'permissions' => ['employee_admin_hr' => false],
            'partyTaxId' => '3461807396',
            'partyVerificationLabel' => 'Потребує верифікації',
        ]);
        $this->assertStringNotContainsString('3461807396', $restricted);
        $this->assertStringNotContainsString('Потребує верифікації', $restricted);
    }

    #[Test]
    public function party_email_is_plain_text_when_single_and_button_when_multiple(): void
    {
        $snippet = <<<'BLADE'
            @php
                $emailsCollection = collect($emails)->filter()->unique()->values();
                $emailCount = $emailsCollection->count();
                $visibleEmail = $emailsCollection->first();
            @endphp
            @if ($visibleEmail)
                @if ($emailCount === 1)
                    <span data-single>{{ $visibleEmail }}</span>
                @else
                    <button type="button" data-multi>{{ $visibleEmail }} +{{ $emailCount - 1 }}</button>
                    @foreach ($emailsCollection as $email)
                        <span data-all>{{ $email }}</span>
                    @endforeach
                @endif
            @endif
        BLADE;

        $single = \Illuminate\Support\Facades\Blade::render($snippet, [
            'emails' => ['only@example.com'],
        ]);
        $this->assertStringContainsString('data-single', $single);
        $this->assertStringNotContainsString('data-multi', $single);
        $this->assertStringNotContainsString('mailto:', $single);

        $multi = \Illuminate\Support\Facades\Blade::render($snippet, [
            'emails' => ['one@example.com', 'two@example.com'],
        ]);
        $this->assertStringContainsString('data-multi', $multi);
        $this->assertStringContainsString('two@example.com', $multi);
        $this->assertStringNotContainsString('data-single', $multi);
    }

    /**
     * Position statuses other than APPROVED; DEACTIVATED is included once the enum has it.
     *
     * @return list<Status>
     */
    private function inactivePositionStatuses(): array
    {
        $statuses = array_values(array_filter(
            Status::cases(),
            static fn (Status $status): bool => $status !== Status::APPROVED && $status->isEmploymentStatus()
        ));
        $this->assertNotEmpty($statuses);

        return $statuses;
    }

    /**
     * @return array{0: LegalEntity, 1: Employee}
     */
    private function createLegalEntityWithApprovedDoctor(): array
    {
        $typeId = \Illuminate\Support\Facades\DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? \Illuminate\Support\Facades\DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        $legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);

        $party = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Ivan',
            'last_name' => 'Petrenko',
            'tax_id' => '1234567890',
            'birth_date' => '1990-01-01',
            'gender' => 'MALE',
        ]);

        $employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => 'Ivan Petrenko',
            'employee_type' => Role::DOCTOR->value,
            'status' => Status::APPROVED->value,
            'legal_entity_id' => $legalEntity->id,
            'is_active' => true,
            'position' => 'P10',
            'start_date' => now()->format('Y-m-d'),
            'user_id' => null,
            'party_id' => $party->id,
        ]);

        return [$legalEntity, $employee];
    }
}
