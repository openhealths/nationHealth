<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\EHealth;
use App\Enums\Status;
use App\Enums\User\Role;
use App\Livewire\Employee\EmployeeShow;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Models\User;
use App\Rules\BirthDate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\TestCase;
use Throwable;

/**
 * Employee module remarks of the TV 3.23 audit outside the deactivation flow.
 */
class EmployeeAuditRemarksTest extends TestCase
{
    use DatabaseTransactions;
    use MocksBasicDictionaries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mockBasicDictionaries();
    }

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

    public static function taxIds(): array
    {
        return [
            'valid number matching the birth date' => ['2659719350', '26.10.1972', null],
            'failed check digit' => ['2659719351', '26.10.1972', 'employees.tax_id_checksum_warning'],
            'birth date not encoded in the number' => ['2659719350', '27.10.1972', 'employees.tax_id_birth_date_warning'],
            'document number instead of a tax id' => ['123456789', '26.10.1972', null],
        ];
    }

    #[Test]
    #[DataProvider('taxIds')]
    public function tax_id_warning_checks_the_check_digit_and_the_encoded_birth_date(string $taxId, string $birthDate, ?string $warningKey): void
    {
        $component = $this->card();
        $component->set('form.party.taxId', $taxId)->set('form.party.birthDate', $birthDate);

        $this->assertSame($warningKey === null ? null : __($warningKey), $component->instance()->taxIdWarning());
    }

    #[Test]
    public function start_date_error_names_the_field_as_on_the_form(): void
    {
        $component = $this->card();
        $form = $component->instance()->form;
        $form->startDate = '';

        try {
            $form->validate(['startDate' => ['required']]);
            $this->fail('Validation passed without the start date.');
        } catch (ValidationException $exception) {
            $message = $exception->errors()['form.startDate'][0] ?? '';
            $this->assertStringContainsString(__('forms.start_date_work'), $message);
            $this->assertStringNotContainsString('договору', $message);
        }
    }

    #[Test]
    public function birth_date_errors_distinguish_a_future_date_from_a_date_before_1900(): void
    {
        $future = Validator::make(['date' => now()->addDay()->format('d.m.Y')], ['date' => [new BirthDate()]]);
        $tooEarly = Validator::make(['date' => '01.01.1899'], ['date' => [new BirthDate()]]);

        $this->assertSame([__('validation.employee.party.birth_date_future')], $future->errors()->get('date'));
        $this->assertSame(
            [__('validation.employee.party.birth_date_value', ['date' => '01.01.1900'])],
            $tooEarly->errors()->get('date')
        );
    }

    #[Test]
    public function login_request_log_hides_the_password(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid credentials']], 401)]);
        Log::spy();

        try {
            EHealth::auth()->login('employee@example.com', 'plain-secret-password');
        } catch (Throwable) {
        }

        Log::shouldHaveReceived('debug')->withArgs(
            static fn (string $message, array $context = []): bool => str_contains($message, 'auth/login')
                && data_get($context, 'options.json.token.password') === '[redacted]'
                && !str_contains(json_encode($context), 'plain-secret-password')
        );
    }

    private function card()
    {
        $typeId = DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        $legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
        $this->instance('legalEntity', $legalEntity);

        $party = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Олена',
            'last_name' => 'Коваль',
            'tax_id' => '2659719350',
            'birth_date' => '1972-10-26',
            'gender' => 'FEMALE',
        ]);

        $user = User::forceCreate([
            'email' => 'audit-remarks-' . Str::random(8) . '@example.com',
            'password' => bcrypt('password'),
            'party_id' => $party->id,
            'uuid' => (string) Str::uuid(),
            'email_verified_at' => now(),
        ]);

        $employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'employee_type' => Role::RECEPTIONIST->value,
            'status' => Status::APPROVED->value,
            'legal_entity_id' => $legalEntity->id,
            'is_active' => true,
            'position' => 'P10',
            'start_date' => '2020-01-01',
            'user_id' => $user->id,
            'party_id' => $party->id,
        ]);

        return Livewire::actingAs($user)->test(EmployeeShow::class, ['legalEntity' => $legalEntity, 'employee' => $employee]);
    }
}
