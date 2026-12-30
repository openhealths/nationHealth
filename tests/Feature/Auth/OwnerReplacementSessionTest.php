<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\EHealth\Services\TokenStorage;
use App\Auth\SessionBinder;
use App\Classes\eHealth\Api\Auth as AuthApi;
use App\Classes\eHealth\Api\Employee as EmployeeApi;
use App\Classes\eHealth\Api\EmployeeRequest as EmployeeRequestApi;
use App\Classes\eHealth\Api\EmployeeApi as EmployeeOAuth;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Middleware\CheckSessionToken;
use App\Events\EHealthUserLogin;
use App\Events\LegalEntityCreate;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Http\Controllers\Auth\EHealthLoginController;
use App\Http\Controllers\HomeController;
use App\Listeners\OwnerNewReplace;
use App\Listeners\eHealth\EmployeeCreate;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\LoginDev;
use App\Livewire\LegalEntity\CreateLegalEntity;
use App\Livewire\LegalEntity\EditLegalEntity;
use App\Livewire\LegalEntity\Forms\LegalEntitiesForms;
use App\Livewire\LegalEntity\LegalEntity as LegalEntityComponent;
use App\Models\Connection;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\Role;
use App\Models\User;
use App\Repositories\Repository;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use Tests\TestCase;

class OwnerReplacementSessionTest extends TestCase
{
    use DatabaseTransactions;

    public function createApplication(): Application
    {
        $app = parent::createApplication();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'cache.default' => 'array',
            'permission.cache.store' => 'array',
            'ehealth.roles' => array_replace(array_fill_keys(array_keys(config('ehealth.roles')), []), ['OWNER' => ['employee:read']]),
            'ehealth.legal_entity_types' => array_fill_keys(array_keys(config('ehealth.legal_entity_types')), ['employee:read']),
        ]);
        Schema::create('persons', fn ($table) => $table->id());
        foreach ([
            '2025_12_10_000008_create_sessions_table.php',
            '2025_12_10_000012_create_legal_entity_types_table.php',
            '2025_12_10_000014_create_legal_entities_table.php',
            '2025_12_10_000016_create_permission_tables.php',
            '2025_12_10_000018_create_legal_entity_type_roles.php',
            '2025_12_10_000020_create_legal_entity_type_permissions_table.php',
            '2025_12_10_000022_create_divisions_table.php',
            '2025_12_10_000024_create_parties_table.php',
            '2025_12_10_000030_create_documents_table.php',
            '2025_12_10_000032_create_phones_table.php',
            '2025_12_10_000034_create_educations_table.php',
            '2025_12_10_000036_create_qualifications_table.php',
            '2025_12_10_000038_create_specialities_table.php',
            '2025_12_10_000040_create_science_degrees_table.php',
            '2025_12_10_000070_create_revisions_table.php',
            '2025_12_10_000088_create_users_table.php',
            '2025_12_10_000090_create_employees_table.php',
            '2025_12_10_000094_create_employee_requests_table.php',
            '2026_03_04_103846_create_employee_user_table.php',
        ] as $migration) {
            (require database_path('migrations/install/'.$migration))->up();
        }

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database', 'ehealth.api.callback_prod' => true]);
        Http::preventStrayRequests();
        // Exercise the real replacement listener through the OAuth callback,
        // without starting unrelated first-login synchronization jobs.
        Event::forget(EHealthUserLogin::class);
        Event::listen(EHealthUserLogin::class, OwnerNewReplace::class);
    }

    #[DataProvider('ownerScenarios')]
    public function test_new_owner_login_replaces_the_old_employee_and_keeps_the_new_session(string $scenario): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee, $details] = $this->fixture($scenario);
        $permission = Permission::findByName('employee:read', 'ehealth');
        $oldUser->syncPermissions($permission);
        $this->assertTrue($oldUser->fresh()->hasDirectPermission($permission));
        $details['position'] = 'P2';
        $this->mockEmployees($entity, $details);

        $response = $this->completeLogin($entity, $newUser);

        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertAuthenticatedAs($newUser, 'ehealth');
        $this->assertSame(Session::getId(), $newUser->fresh()->sessionId);
        $this->assertTrue(app(TokenStorage::class)->hasBearerToken());
        $this->assertFalse(session()->has('error'));
        $this->assertSame('STOPPED', $oldEmployee->fresh()->status->value);
        $this->assertDatabaseHas('employees', [
            'id' => $oldEmployee->id, 'uuid' => $oldEmployee->uuid, 'user_id' => $oldUser->id,
            'position' => 'P1', 'status' => 'STOPPED',
        ]);
        $newEmployee = Employee::whereUuid($details['uuid'])->sole();
        $this->assertNotSame($oldEmployee->id, $newEmployee->id);
        $this->assertSame('P2', $newEmployee->position);
        $this->assertSame($newUser->id, $newEmployee->userId);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $newEmployee->id, 'user_id' => $newUser->id]);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $oldEmployee->id, 'user_id' => $oldUser->id]);
        $this->assertSame($oldUser->is($newUser), $oldUser->fresh()->hasPermissionTo('employee:read'));
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($newUser->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($newUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            if (!$oldUser->is($newUser)) {
                $this->assertFalse($oldUser->fresh()->hasRole('OWNER', $guard));
                $this->assertFalse($oldUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
                $this->assertDatabaseMissing('employee_users', ['employee_id' => $newEmployee->id, 'user_id' => $oldUser->id]);
            }
        }
    }

    /**
     * @return void
     */
    public function test_successful_login_starts_a_fresh_inactivity_window(): void
    {
        $this->freezeSecond();
        [$entity, , $newUser, , $details] = $this->fixture('different_party');
        $this->mockEmployees($entity, $details);
        Session::put('last_activity', now()->subMinutes(61)->timestamp);

        $response = $this->completeLogin($entity, $newUser);

        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertSame(now()->timestamp, session('last_activity'));

        $middleware = new CheckSessionToken(app(TokenStorage::class));
        $request = Request::create('/livewire/update', 'POST');
        $nextResponse = $middleware->handle($request, fn () => response('active'));

        $this->assertSame('active', $nextResponse->getContent());
        $this->assertAuthenticatedAs($newUser, 'ehealth');

        $this->travel(61)->minutes();
        Http::fake(['*' => Http::response(['data' => []])]);
        $expiredResponse = $middleware->handle($request, fn () => $this->fail('An expired session reached the protected action.'));

        $this->assertFalse(session()->has('error'));
        $this->assertGuest('ehealth');
        $this->withoutVite();
        $this->get($expiredResponse->getTargetUrl())->assertOk()->assertSee(__('auth.session_expired'));
    }

    public static function ownerScenarios(): array
    {
        return [
            'another person' => ['different_party'],
            'new email in the same party' => ['same_party'],
            'new owner employee for the same user' => ['same_user'],
        ];
    }

    #[DataProvider('replacementLogins')]
    public function test_owner_replacement_preserves_other_roles_and_employment(string $scenario, bool $hasOtherEntity, ?string $loginRole): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee, $details] = $this->fixture($scenario);
        $details['position'] = 'P2';
        $details['party']['tax_id'] = '1234567890';
        $details['party']['second_name'] = 'Test';
        $otherEmployee = null;
        if ($hasOtherEntity) {
            [$otherEntity, $otherEmployee] = $this->employInAnotherEntity($entity, $oldUser, $oldEmployee);
            $otherEntity->update(['legal_entity_type_id' => DB::table('legal_entity_types')->whereName('OUTPATIENT')->value('id')]);
        }
        $otherPositions = [];
        foreach (array_diff(config('ehealth.legal_entity_employee_types.PRIMARY_CARE'), ['OWNER', 'REORGANIZATION_OWNER']) as $role) {
            $otherPositions[$role] = $this->additionalEmployee($entity, $oldUser, $role);
        }
        $before = array_map(fn (Employee $employee) => $employee->fresh()->getRawOriginal(), $otherPositions);
        $otherBefore = $otherEmployee?->fresh()->getRawOriginal();
        $this->mockEmployees($entity, $details);

        $response = $this->completeLogin($entity, $newUser, $loginRole);

        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertSame('STOPPED', $oldEmployee->fresh()->status->value);
        $this->assertSame($oldUser->id, $oldEmployee->fresh()->userId);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $oldEmployee->id]);
        $newEmployee = Employee::whereUuid($details['uuid'])->sole();
        $this->assertSame('APPROVED', $newEmployee->status->value);
        $this->assertSame('P2', $newEmployee->position);
        $this->assertSame($newUser->id, $newEmployee->userId);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $newEmployee->id, 'user_id' => $newUser->id]);
        $this->assertSame($before, array_map(fn (Employee $employee) => $employee->fresh()->getRawOriginal(), $otherPositions));
        $this->assertSame($otherBefore, $otherEmployee?->fresh()->getRawOriginal());
        foreach (['web', 'ehealth'] as $guard) {
            foreach (array_keys($otherPositions) as $role) {
                $this->assertTrue($oldUser->fresh()->hasRole($role, $guard));
            }
            $this->assertSame($oldUser->is($newUser), $oldUser->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($newUser->fresh()->hasRole('OWNER', $guard));
        }
        foreach ([...array_values($otherPositions), $otherEmployee] as $employee) {
            if ($employee) {
                $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $oldUser->id]);
            }
        }
        if ($otherEmployee) {
            setPermissionsTeamId($otherEmployee->legalEntityId);
            foreach (['web', 'ehealth'] as $guard) {
                $this->assertTrue($oldUser->fresh()->hasRole('OWNER', $guard));
            }
        }
    }

    public static function replacementLogins(): array
    {
        $cases = [];
        foreach (['different_party', 'same_party', 'same_user'] as $scenario) {
            foreach ([false, true] as $otherEntity) {
                foreach (['OWNER', null] as $role) {
                    $cases[$scenario.' '.($otherEntity ? 'two entities' : 'one entity').' '.($role ?? 'combined')] = [$scenario, $otherEntity, $role];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('remainingRoleLogins')]
    public function test_former_owner_can_log_in_using_remaining_positions(bool $hasOtherEntity, ?string $loginRole): void
    {
        [$entity, $oldUser, $newUser, $oldOwner, $details] = $this->fixture('different_party');
        $doctor = $this->additionalEmployee($entity, $oldUser, 'DOCTOR');
        $receptionist = $this->additionalEmployee($entity, $oldUser, 'RECEPTIONIST');
        if ($hasOtherEntity) {
            $this->employInAnotherEntity($entity, $oldUser, $oldOwner);
        }
        $this->mockEmployees($entity, $details);
        $this->completeLogin($entity, $newUser);

        // Give OWNER a distinct scope so a combined login with only employee:read cannot enter its listener.
        foreach (['web', 'ehealth'] as $guard) {
            $ownerScope = Permission::findOrCreate('connection:write', $guard);
            $ownerScope->legalEntityTypes()->syncWithoutDetaching([$entity->legal_entity_type_id]);
            Role::findByName('OWNER', $guard)->givePermissionTo($ownerScope);
            foreach (['DOCTOR', 'RECEPTIONIST'] as $role) {
                Role::findByName($role, $guard)->givePermissionTo(Permission::findOrCreate('employee:read', $guard));
            }
        }
        $oldUser = $oldUser->fresh();
        $this->assertTrue(User::withLegalEntityAccess($oldUser->uuid, $entity->uuid)->whereKey($oldUser->id)->exists());
        $login = new \App\Livewire\Auth\Login();
        $login->legalEntityUuid = $entity->uuid;
        $this->assertTrue(new \ReflectionMethod($login, 'userHasRolesForLegalEntity')->invoke($login, $oldUser));
        $url = new \ReflectionMethod($login, 'buildEHealthLoginUrl')->invoke($login, $oldUser);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('employee:read', $query['scope']);

        $response = $this->completeLogin($entity, $oldUser, $loginRole);

        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertAuthenticatedAs($oldUser, 'ehealth');
        $this->assertSame('STOPPED', $oldOwner->fresh()->status->value);
        $this->assertSame('APPROVED', $doctor->fresh()->status->value);
        $this->assertSame('APPROVED', $receptionist->fresh()->status->value);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $doctor->id, 'user_id' => $oldUser->id]);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $receptionist->id, 'user_id' => $oldUser->id]);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($oldUser->fresh()->hasRole('DOCTOR', $guard));
            $this->assertTrue($oldUser->fresh()->hasRole('RECEPTIONIST', $guard));
            $this->assertFalse($oldUser->fresh()->hasRole('OWNER', $guard));
        }
    }

    public static function remainingRoleLogins(): array
    {
        return [
            [false, 'DOCTOR'], [false, 'RECEPTIONIST'], [false, null],
            [true, 'DOCTOR'], [true, 'RECEPTIONIST'], [true, null],
        ];
    }

    #[DataProvider('supportedEntityTypes')]
    public function test_all_additional_employee_types_survive_owner_replacement(string $type): void
    {
        [$entity, $oldUser, $newUser, $oldOwner, $details] = $this->fixture('different_party');
        $entity->update(['legal_entity_type_id' => DB::table('legal_entity_types')->whereName($type)->value('id')]);
        $otherPositions = [];
        foreach (array_diff(config('ehealth.legal_entity_employee_types.'.$type), ['OWNER', 'REORGANIZATION_OWNER']) as $role) {
            $otherPositions[$role] = $this->additionalEmployee($entity, $oldUser, $role);
        }
        $before = array_map(fn (Employee $employee) => $employee->fresh()->getRawOriginal(), $otherPositions);
        $this->mockEmployees($entity, $details);

        $this->completeLogin($entity, $newUser, null);

        $this->assertSame('STOPPED', $oldOwner->fresh()->status->value);
        $this->assertSame($oldUser->id, $oldOwner->fresh()->userId);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $oldOwner->id]);
        $this->assertSame($before, array_map(fn (Employee $employee) => $employee->fresh()->getRawOriginal(), $otherPositions));
        foreach ($otherPositions as $role => $employee) {
            $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $oldUser->id]);
            foreach (['web', 'ehealth'] as $guard) {
                $this->assertTrue($oldUser->fresh()->hasRole($role, $guard));
            }
        }
    }

    public static function supportedEntityTypes(): array
    {
        return [['PRIMARY_CARE'], ['OUTPATIENT'], ['EMERGENCY'], ['PHARMACY']];
    }

    #[DataProvider('otherEmploymentStates')]
    public function test_original_owner_can_return_with_a_new_employee_uuid_on_combined_login(bool $hasOtherEntity): void
    {
        [$entity, $original, $temporary, $firstEmployee, $details] = $this->fixture('different_party');
        if ($hasOtherEntity) {
            $this->employInAnotherEntity($entity, $original, $firstEmployee);
        }
        $this->mockEmployees($entity, $details);
        $this->completeLogin($entity, $temporary);
        $temporaryEmployee = Employee::whereUuid($details['uuid'])->sole();
        // Reproduce links left by the previous implementation before the original owner returns.
        $firstEmployee->users()->attach($original->id);
        foreach (['web', 'ehealth'] as $guard) {
            Auth::shouldUse($guard);
            $original->unsetRelation('roles')->assignRole(['OWNER', 'REORGANIZATION_OWNER']);
        }
        Auth::shouldUse('ehealth');
        $details['uuid'] = (string) Str::uuid();
        $details['party']['uuid'] = $original->party->uuid;
        $this->mockEmployees($entity, $details);

        $response = $this->completeLogin($entity, $original, null);

        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertSame('STOPPED', $firstEmployee->fresh()->status->value);
        $this->assertSame('STOPPED', $temporaryEmployee->fresh()->status->value);
        $this->assertSame($original->id, $firstEmployee->fresh()->userId);
        $this->assertSame($temporary->id, $temporaryEmployee->fresh()->userId);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $firstEmployee->id]);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $temporaryEmployee->id]);
        $this->assertDatabaseHas('employees', ['uuid' => $details['uuid'], 'user_id' => $original->id, 'status' => 'APPROVED']);
        $this->assertSame(1, Employee::activeOwners($entity->id)->count());
    }

    /**
     * A returning owner can select OWNER after acceptance and keep all previous positions.
     *
     * @param  bool  $hasOtherEntity
     * @return void
     */
    #[DataProvider('otherEmploymentStates')]
    public function test_returning_owner_regains_owner_alongside_all_previous_positions_after_multiple_replacements(bool $hasOtherEntity): void
    {
        [$entity, $original, $second, $firstEmployee, $details] = $this->fixture('different_party');
        $second->revokeOwnerAccess();
        $third = $this->user($this->party());
        $positions = [];
        foreach (['ADMIN', 'DOCTOR', 'MED_ADMIN'] as $role) {
            $positions[$role] = $this->additionalEmployee($entity, $original, $role);
        }
        $positionsBefore = array_map(fn (Employee $employee) => $employee->fresh()->getRawOriginal(), $positions);
        $otherEmployee = null;
        if ($hasOtherEntity) {
            [, $otherEmployee] = $this->employInAnotherEntity($entity, $original, $firstEmployee);
        }
        $otherBefore = $otherEmployee?->fresh()->getRawOriginal();
        config(['ehealth.roles.OWNER' => ['employee:read', 'connection:write']]);
        foreach (['web', 'ehealth'] as $guard) {
            $permission = Permission::findOrCreate('connection:write', $guard);
            $permission->legalEntityTypes()->syncWithoutDetaching([$entity->legal_entity_type_id]);
            Role::findByName('OWNER', $guard)->givePermissionTo($permission);
            foreach (array_keys($positions) as $role) {
                Role::findByName($role, $guard)->givePermissionTo(Permission::findOrCreate('employee:read', $guard));
            }
        }
        $this->actingAs($original, 'ehealth');
        Event::fake([LegalEntityCreate::class]);
        $historicalOwners = [$firstEmployee];

        foreach ([$second, $third, $original] as $target) {
            if ($target->is($original)) {
                foreach (['web', 'ehealth'] as $guard) {
                    $this->assertFalse($original->fresh()->hasRole('OWNER', $guard));
                    foreach (array_keys($positions) as $role) {
                        $this->assertTrue($original->fresh()->hasRole($role, $guard));
                    }
                }
                $this->assertSame('employee:read', $original->fresh()->getScopes());
            }

            // Use the actual replacement preparation for an existing email.
            $component = new EditLegalEntity();
            $component->isOwnerChanged = true;
            $component->legalEntityForm = new LegalEntitiesForms($component, 'legalEntityForm');
            $component->legalEntityForm->owner = ['email' => $target->email];
            $preparedUser = new \ReflectionMethod(LegalEntityComponent::class, 'createUser')->invoke($component);
            $this->assertSame($target->id, $preparedUser->id);
            $this->assertFalse($preparedUser->hasRole(['OWNER', 'REORGANIZATION_OWNER']));

            // The replacement invitation is stored before its new OWNER position is available locally.
            EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $entity->id,
                'email' => $target->email, 'employee_type' => 'OWNER', 'status' => 'NEW',
            ]);
            // A background sync before the first OWNER login must preserve existing positions.
            Repository::party()->syncUserEmployeesAndRoles($target->party, $entity);

            $this->assertFalse($preparedUser->fresh()->hasRole(['OWNER', 'REORGANIZATION_OWNER']));
            $this->assertFalse($preparedUser->fresh()->hasPermissionTo('connection:write'));

            $login = new Login();
            $login->mount();
            $login->email = $preparedUser->email;
            $login->legalEntityUuid = $entity->uuid;
            $login->isSingleRoleAuth = true;
            $login->role = 'OWNER';
            $url = $login->login()->getTargetUrl();
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            $scopes = explode(' ', $query['scope']);
            $this->assertEqualsCanonicalizing(['employee:read', 'connection:write'], $scopes);
            $this->assertSame('OWNER', Session::get('single_role_login'));

            $details['uuid'] = (string) Str::uuid();
            $details['party']['uuid'] = $target->party->uuid;
            $this->mockEmployees($entity, $details);
            $response = $this->completeLogin($entity, $target, 'OWNER', $scopes);
            $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
            $this->app->instance('legalEntity', $entity);
            $this->assertTrue(Auth::user()->hasAllowedRole('OWNER'));
            $this->assertContains('connection:write', app(TokenStorage::class)->getTokenScopes());
            $this->assertTrue(Gate::forUser(Auth::user())->allows('edit', $entity));
            foreach ($historicalOwners as $employee) {
                $this->assertSame('STOPPED', $employee->fresh()->status->value);
                $this->assertSame($employee->userId, $employee->fresh()->userId);
                $this->assertDatabaseMissing('employee_users', ['employee_id' => $employee->id]);
            }
            $historicalOwners[] = Employee::whereUuid($details['uuid'])->sole();
        }

        $this->assertSame($positionsBefore, array_map(fn (Employee $employee) => $employee->fresh()->getRawOriginal(), $positions));
        foreach ($positions as $employee) {
            $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $original->id]);
        }
        $activeOwner = Employee::activeOwners($entity->id)->sole();
        $this->assertSame($original->id, $activeOwner->userId);
        $this->assertNotSame($firstEmployee->uuid, $activeOwner->uuid);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $activeOwner->id, 'user_id' => $original->id]);
        foreach (['web', 'ehealth'] as $guard) {
            foreach (['OWNER', ...array_keys($positions)] as $role) {
                $this->assertTrue($original->fresh()->hasRole($role, $guard));
            }
            $this->assertFalse($second->fresh()->hasRole('OWNER', $guard));
            $this->assertFalse($third->fresh()->hasRole('OWNER', $guard));
        }
        if ($otherEmployee) {
            $this->assertSame($otherBefore, $otherEmployee->fresh()->getRawOriginal());
            $this->assertDatabaseHas('employee_users', ['employee_id' => $otherEmployee->id, 'user_id' => $original->id]);
            setPermissionsTeamId($otherEmployee->legalEntityId);
            foreach (['web', 'ehealth'] as $guard) {
                $this->assertTrue($original->fresh()->hasRole('OWNER', $guard));
            }
        }
    }

    /**
     * A token with all OWNER scopes cannot undo an approved transfer of the same employee UUID.
     * The earlier account can still sign in with an independent staff position.
     *
     * @param  string|null  $role
     * @return void
     */
    #[TestWith(['OWNER'], 'single owner login')]
    #[TestWith([null], 'combined staff login')]
    public function test_owner_scopes_cannot_reverse_a_confirmed_email_change(?string $role): void
    {
        [$entity, $old, $current, $owner, $details] = $this->fixture('same_party');
        $hr = $this->additionalEmployee($entity, $old, 'HR');
        $details['uuid'] = $owner->uuid;
        $details['start_date'] = $owner->getRawOriginal('start_date');
        EmployeeRequest::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $entity->id, 'employee_id' => $owner->id,
            'party_id' => $owner->partyId, 'email' => $current->email, 'employee_type' => 'OWNER',
            'status' => 'APPROVED', 'sync_status' => 'COMPLETED', 'applied_at' => now(), 'start_date' => null,
        ]);
        Repository::employee()->linkAccountFromApprovedEdit($current, $entity);
        $this->assertSame($current->id, $owner->fresh()->userId);
        $before = $owner->fresh()->getRawOriginal();
        Event::forget(EHealthUserLogin::class);
        Event::listen(EHealthUserLogin::class, EmployeeCreate::class);
        Event::listen(EHealthUserLogin::class, OwnerNewReplace::class);
        $this->mockEmployees($entity, $details);

        $response = $this->completeLogin($entity, $old->fresh(), $role);
        if ($role === 'OWNER') {
            $this->assertSame(route('login'), $response->getTargetUrl());
            $this->assertSame(__('auth.login.error.owner_account_changed'), session('error'));
            $this->assertGuest('ehealth');
        } else {
            $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
            $this->assertAuthenticatedAs($old, 'ehealth');
        }
        $this->assertNull(session('owner_login_warning'));
        $this->assertSame($before, $owner->fresh()->getRawOriginal());
        $this->assertSame([$current->id], $owner->users()->get()->modelKeys());
        $this->assertDatabaseHas('employee_users', ['employee_id' => $hr->id, 'user_id' => $old->id]);
        foreach (activeGuards() as $guard) {
            $this->assertFalse($old->fresh()->hasRole('OWNER', $guard));
            $this->assertFalse($old->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertTrue($old->fresh()->hasRole('HR', $guard));
            $this->assertTrue($current->fresh()->hasRole('OWNER', $guard));
        }
    }

    #[TestWith(['APPROVED'])]
    #[TestWith(['NEW'])]
    #[TestWith(['APPROVED', false], 'different remote email')]
    #[TestWith([null], 'no request scope')]
    public function test_login_verifies_pending_owner_email_before_transferring_access(?string $status, bool $sameEmail = true): void
    {
        [$entity, $old, $target, $owner, $details] = $this->fixture('same_party');
        $details['uuid'] = $owner->uuid;
        $details['start_date'] = $owner->getRawOriginal('start_date');
        $this->mockEmployees($entity, $details);
        $fields = [
            'legal_entity_id' => $entity->id, 'employee_id' => $owner->id, 'party_id' => $owner->partyId,
            'employee_type' => 'OWNER', 'applied_at' => now(),
        ];
        if ($status === 'APPROVED' && $sameEmail) {
            EmployeeRequest::create($fields + [
                'uuid' => (string) Str::uuid(), 'email' => $old->email, 'status' => 'APPROVED', 'sync_status' => 'FAILED',
                'start_date' => $details['start_date'], 'user_id' => $old->id,
            ]);
            // Imported history has higher local IDs than the current position's original request.
            $history = EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $entity->id, 'party_id' => $old->partyId,
                'email' => $old->email, 'user_id' => $old->id, 'employee_type' => 'OWNER',
                'status' => 'APPROVED', 'sync_status' => 'PARTIAL', 'applied_at' => now()->subMonth(),
            ]);
            $history->created_at = now()->subMonth();
            $history->save();
        }
        $edit = EmployeeRequest::create($fields + [
            'uuid' => (string) Str::uuid(), 'email' => $target->email, 'status' => 'NEW', 'sync_status' => 'PARTIAL',
        ]);
        $edit->revision()->create(['status' => 'SENT', 'data' => ['party' => $details['party'] + ['tax_id' => '1234567890']]]);
        $api = Mockery::mock(EmployeeRequestApi::class)->makePartial();
        $this->instance(EmployeeRequestApi::class, $api);
        $scopes = ['employee:read'];
        if ($status !== null) {
            $scopes[] = 'employee_request:read';
            config(['ehealth.roles.OWNER' => $scopes]);
            Permission::findOrCreate('employee_request:read', 'ehealth')->legalEntityTypes()
                ->syncWithoutDetaching([$entity->legal_entity_type_id]);
            $api->shouldReceive('timeout')->once()->andReturnSelf();
            $api->shouldReceive('getDetails')->once()->with($edit->uuid)->andReturn($this->response([
                'uuid' => $edit->uuid, 'legal_entity_uuid' => $entity->uuid, 'employee_type' => 'OWNER',
                'email' => $sameEmail ? $target->email : $old->email, 'status' => $status,
                'updated_at' => now()->toIso8601String(), 'start_date' => null,
            ]));
        } else {
            $api->shouldNotReceive('getDetails');
        }

        $response = $this->completeLogin($entity, $target, 'OWNER', $scopes);
        if ($status !== 'APPROVED' || !$sameEmail) {
            $this->assertSame(__('auth.login.error.owner_account_changed'), session('error'));
            $this->assertSame($old->id, $owner->fresh()->userId);
            $this->assertGuest('ehealth');

            return;
        }

        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl(), (string) session('error'));
        $this->assertSame('COMPLETED', $edit->fresh()->syncStatus);
        $this->assertSame($target->id, $owner->fresh()->userId);
        $this->assertFalse(Repository::employee()->isPendingOwnerRequest($old, $entity->id));
        foreach (activeGuards() as $guard) {
            foreach (['OWNER', 'REORGANIZATION_OWNER'] as $name) {
                $role = Role::findByName($name, $guard);
                $fields = ['legal_entity_id' => $entity->id, 'role_id' => $role->id, 'model_type' => $old->getMorphClass()];
                $this->assertDatabaseMissing('model_has_roles', $fields + ['model_id' => $old->id]);
                $this->assertDatabaseHas('model_has_roles', $fields + ['model_id' => $target->id]);
            }
        }
        $this->assertNull(session('owner_login_warning'));
    }

    /**
     * Display the risk warning once across the dashboard redirect for an external email change.
     *
     * @param  bool  $hasCreation
     * @return void
     */
    #[TestWith([false], 'no local requests')]
    #[TestWith([true], 'only the original creation')]
    public function test_owner_email_changed_outside_the_mis_warns_without_blocking_login(bool $hasCreation): void
    {
        [$entity, $old, $target, $owner, $details] = $this->fixture('same_party');
        $details['uuid'] = $owner->uuid;
        $details['start_date'] = $owner->getRawOriginal('start_date');
        if ($hasCreation) {
            EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $entity->id, 'employee_id' => $owner->id,
                'party_id' => $owner->partyId, 'email' => $old->email, 'employee_type' => 'OWNER',
                'status' => 'APPROVED', 'sync_status' => 'COMPLETED', 'applied_at' => $owner->insertedAt, 'start_date' => $details['start_date'],
            ]);
        }
        $this->mockEmployees($entity, $details);
        $this->loginWithOwnerIdentity($entity, $target);

        $this->assertSame($target->id, $owner->fresh()->userId);
        $this->assertSame([$target->id], $owner->users()->get()->modelKeys());
        foreach (activeGuards() as $guard) {
            $this->assertFalse($old->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($target->fresh()->hasRole('OWNER', $guard));
        }
        Session::ageFlashData();
        $this->instance('legalEntity', $entity);
        $this->assertSame(route('employee.index', [$entity]), (new HomeController())->dashboard()->getTargetUrl());
        Session::ageFlashData();
        $this->assertSame(__('auth.login.external_owner_email'), session('warning'));
        $this->assertNull(session('owner_login_warning'));
        Session::ageFlashData();
        $this->assertNull(session('warning'));

        Repository::employee()->syncEmployeeAccounts([$owner->id], $entity);
        $this->assertSame($target->id, $owner->fresh()->userId);
        $this->mockEmployees($entity, $details);
        $this->loginWithOwnerIdentity($entity, $target->fresh());
        $this->assertNull(session('owner_login_warning'));
    }

    /**
     * Revoke only the previous account's session in the legal entity where OWNER changed.
     *
     * @param  bool  $sameEntity
     * @return void
     */
    #[TestWith([true], 'revoke session for this legal entity')]
    #[TestWith([false], 'preserve session for another legal entity')]
    public function test_owner_transfer_scopes_session_revocation_to_the_legal_entity(bool $sameEntity): void
    {
        [$entity, $old, $target, $owner, $details] = $this->fixture('same_party');
        $owner->users()->detach();
        $sessionId = Str::random(40);
        $old->forceFill(['session_id' => $sessionId])->save();
        DB::table('sessions')->insert([
            'id' => $sessionId, 'user_id' => $old->id, 'last_activity' => time(),
            'payload' => base64_encode(serialize([
                'ehealth_legal_entity_uuid' => $sameEntity ? $entity->uuid : (string) Str::uuid(),
                config('ehealth.api.oauth.bearer_token') => 'former-owner-token',
            ])),
        ]);
        $auth = Mockery::mock(AuthApi::class);
        $auth->shouldReceive('timeout')->times((int) $sameEntity)->andReturnSelf();
        $auth->shouldReceive('logout')->with('former-owner-token')->times((int) $sameEntity)->andReturn($this->response([]));
        $this->instance(AuthApi::class, $auth);
        $details['uuid'] = $owner->uuid;
        $this->mockEmployees($entity, $details);
        $this->loginWithOwnerIdentity($entity, $target);
        $this->assertSame($sameEntity ? null : $sessionId, $old->fresh()->sessionId);
        $this->assertSame(Session::getId(), $target->fresh()->sessionId);
    }

    public function test_owner_role_is_not_shared_with_an_hr_user_in_the_same_party(): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee, $details] = $this->fixture('same_party');
        $hrUser = $this->user($oldUser->party);
        $hr = $this->additionalEmployee($entity, $hrUser, 'HR');
        $before = $hr->fresh()->getRawOriginal();
        $this->mockEmployees($entity, $details);

        $this->completeLogin($entity, $newUser);

        // A stale single-role selection must not bypass OWNER identity in the shared synchronizer.
        $this->actingAs($hrUser, 'ehealth');
        Session::put('single_role_login', 'OWNER');
        Repository::party()->syncUserEmployeesAndRoles($hrUser->party, $entity);

        $this->assertSame($before, $hr->fresh()->getRawOriginal());
        $this->assertDatabaseHas('employee_users', ['employee_id' => $hr->id, 'user_id' => $hrUser->id]);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($hrUser->fresh()->hasRole('HR', $guard));
            $this->assertFalse($hrUser->fresh()->hasRole('OWNER', $guard));
            $this->assertFalse($hrUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
        }
        $this->assertDatabaseMissing('employee_users', ['employee_id' => Employee::whereUuid($details['uuid'])->sole()->id, 'user_id' => $hrUser->id]);
    }

    /**
     * Verify that synchronization revokes OWNER access when only a stopped position links the account.
     *
     * @param  bool  $hasDirectLink
     * @param  bool  $hasPivot
     * @param  bool  $hasPendingInvitation
     * @param  bool  $hasActivePartyPosition
     * @param  bool  $isActive
     * @return void
     */
    #[DataProvider('stoppedOwnerLinks')]
    public function test_role_sync_revokes_access_to_a_stopped_owner_position(
        bool $hasDirectLink,
        bool $hasPivot,
        bool $hasPendingInvitation,
        bool $hasActivePartyPosition = true,
        bool $isActive = false
    ): void {
        [$entity, $user, , $owner] = $this->fixture('different_party');
        [$otherEntity, $otherOwner] = $this->employInAnotherEntity($entity, $user, $owner);
        $permission = Permission::findByName('employee:read', 'ehealth');
        $user->syncPermissions($permission);
        $this->assertTrue($user->fresh()->hasDirectPermission($permission));

        $userId = $hasDirectLink ? $user->id : null;
        $owner->update(['status' => 'STOPPED', 'is_active' => $isActive, 'user_id' => $userId]);
        if (!$hasPivot) {
            $owner->users()->detach($user->id);
        }

        // The other account's active HR position is newer than the stopped owner's registration.
        if ($hasActivePartyPosition) {
            $hrUser = $this->user($user->party);
            $hr = $this->additionalEmployee($entity, $hrUser, 'HR');
        }

        Auth::guard('ehealth')->setUser($user);
        Session::put('single_role_login', 'OWNER');

        if ($hasPendingInvitation) {
            $invitation = EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $entity->id,
                'email' => $user->email, 'employee_type' => 'OWNER', 'status' => 'NEW',
            ]);

            Repository::employee()->syncEmployeeAccounts([$owner->id], $entity);

            $this->assertTrue($user->fresh()->hasRole('OWNER', 'ehealth'));
            $this->assertDatabaseHas('employee_users', ['employee_id' => $owner->id, 'user_id' => $user->id]);
            $invitation->update(['status' => 'REJECTED']);
        }

        Repository::employee()->syncEmployeeAccounts([$owner->id], $entity);

        $this->assertSame($userId, $owner->fresh()->userId);
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $owner->id, 'user_id' => $user->id]);
        if ($hasActivePartyPosition) {
            $this->assertDatabaseMissing('employee_users', ['employee_id' => $hr->id, 'user_id' => $user->id]);
            $this->assertDatabaseHas('employee_users', ['employee_id' => $hr->id, 'user_id' => $hrUser->id]);
        }
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertFalse($user->fresh()->hasRole('OWNER', $guard));
            $this->assertFalse($user->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertFalse($user->fresh()->hasRole('HR', $guard));
        }
        $this->assertFalse($user->fresh()->hasDirectPermission($permission));

        setPermissionsTeamId($otherEntity->id);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $otherOwner->id, 'user_id' => $user->id]);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($user->fresh()->hasRole('OWNER', $guard));
        }
    }

    /**
     * Cover historical links, pending invitations, and parties with no remaining active positions.
     *
     * @return array<string, array{bool, bool, bool, 3?: bool, 4?: bool}>
     */
    public static function stoppedOwnerLinks(): array
    {
        return [
            'direct link only' => [true, false, false],
            'pivot link only' => [false, true, false],
            'direct and pivot links' => [true, true, false],
            'pivot only with pending invitation' => [false, true, true],
            'direct link without active party positions' => [true, false, false, false],
            'pivot link without active party positions' => [false, true, false, false],
            'stopped position still marked active' => [true, true, false, false, true],
        ];
    }

    /**
     * Keep previously assigned roles only while the invitation is current.
     *
     * @param  string  $scenario
     * @param  bool  $keepOwner
     * @return void
     */
    #[DataProvider('ownerInvitationStates')]
    public function test_role_sync_keeps_prepared_owner_access_only_for_an_unfinished_invitation(string $scenario, bool $keepOwner): void
    {
        [$entity, $user, , $oldOwner] = $this->fixture('different_party');
        $oldOwner->update(['status' => 'STOPPED']);
        $doctor = $this->additionalEmployee($entity, $user, 'DOCTOR');
        $this->createOwnerInvitation($entity, $user, $scenario);

        Repository::party()->syncUserEmployeesAndRoles($user->party, $entity);

        foreach (['web', 'ehealth'] as $guard) {
            $this->assertSame($keepOwner, $user->fresh()->hasRole('OWNER', $guard));
            $this->assertSame($keepOwner, $user->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
            $this->assertTrue($user->fresh()->hasRole('DOCTOR', $guard));
        }
        $this->assertSame('STOPPED', $oldOwner->fresh()->status->value);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $doctor->id, 'user_id' => $user->id]);
    }

    /**
     * An unaccepted OWNER invitation must not expand ADMIN and HR scopes at either OAuth step.
     *
     * @param  bool  $isDevLogin
     * @return void
     */
    #[TestWith([false], 'standard login')]
    #[TestWith([true], 'development login')]
    public function test_combined_login_ignores_an_unaccepted_owner_invitation(bool $isDevLogin): void
    {
        [$entity, , $user] = $this->fixture('different_party');
        $user->revokeOwnerAccess();
        $scopes = ['ADMIN' => 'employee:read', 'HR' => 'employee:write'];
        foreach ([...$scopes, 'OWNER' => 'connection:write'] as $role => $scope) {
            if ($role !== 'OWNER') {
                $this->additionalEmployee($entity, $user, $role);
            }
            $permission = Permission::findOrCreate($scope, 'ehealth');
            $permission->legalEntityTypes()->syncWithoutDetaching([$entity->legal_entity_type_id]);
            Role::findByName($role, 'ehealth')->givePermissionTo($permission);
        }
        $this->createOwnerInvitation($entity, $user, 'NEW');
        $this->assertTrue(Repository::employee()->isPendingOwnerRequest($user, $entity->id));

        $expected = array_values($scopes);
        $login = $isDevLogin ? new LoginDev() : new Login();
        $login->mount();
        $login->email = $user->email;
        $login->legalEntityUuid = $entity->uuid;
        if ($isDevLogin) {
            $login->password = 'password';
            $auth = Mockery::mock(AuthApi::class);
            $auth->shouldReceive('login')->once()->andReturn($this->response(['user_id' => $user->uuid, 'value' => 'app-token']));
            $auth->shouldReceive('authorize')->once()->with('app-token', Mockery::capture($requested), $entity->uuid)
                ->andReturn($this->response(['value' => 'test-code', 'details' => ['client_id' => $entity->uuid]]));
            $this->instance(AuthApi::class, $auth);
            $login->login();
        } else {
            $url = $login->login()->getTargetUrl();
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            $requested = $query['scope'];
        }
        $this->assertEqualsCanonicalizing($expected, explode(' ', $requested));

        config(['ehealth.api.oauth.tokens' => 'https://example.test/tokens']);
        Http::fake(['example.test/tokens' => Http::response(['data' => []])]);
        EmployeeOAuth::authenticate('test-code', $entity->uuid);
        $this->assertEqualsCanonicalizing($expected, explode(' ', Http::recorded()->sole()[0]['token']['scope']));
        $this->assertFalse($user->fresh()->hasRole(['OWNER', 'REORGANIZATION_OWNER']));
    }

    /**
     * Set up the submitted request and any later decision for an invitation scenario.
     *
     * @param  LegalEntity  $entity
     * @param  User  $user
     * @param  string  $scenario
     * @return void
     */
    protected function createOwnerInvitation(LegalEntity $entity, User $user, string $scenario): void
    {
        $attributes = [
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $entity->id,
            'email' => $user->email, 'employee_type' => 'OWNER', 'status' => 'NEW',
        ];

        if ($scenario === 'another legal entity') {
            $otherEntity = $entity->replicate();
            $otherEntity->uuid = (string) Str::uuid();
            $otherEntity->save();
            $attributes['legal_entity_id'] = $otherEntity->id;
        } elseif ($scenario === 'another email') {
            $attributes['email'] = 'another-'.$user->email;
        } elseif ($scenario === 'another employee type') {
            $attributes['employee_type'] = 'DOCTOR';
        } elseif ($scenario === 'unsigned draft') {
            $attributes['uuid'] = null;
        } elseif ($scenario === 'SIGNED') {
            $attributes['status'] = 'SIGNED';
        } elseif (in_array($scenario, ['REJECTED', 'EXPIRED'], true)) {
            $attributes['status'] = $scenario;
        } elseif (in_array($scenario, ['unresolved approval', 'completed approval'], true)) {
            $attributes['status'] = 'APPROVED';
            $attributes['sync_status'] = $scenario === 'unresolved approval' ? 'PARTIAL' : 'COMPLETED';
        }

        $request = EmployeeRequest::create($attributes);
        if ($scenario === 'outdated invitation') {
            $request->revision()->create(['status' => 'OUTDATED', 'data' => []]);
        } elseif ($scenario === 'newer rejected invitation') {
            EmployeeRequest::create(array_replace($attributes, ['uuid' => (string) Str::uuid(), 'status' => 'REJECTED']));
        }
    }

    public static function ownerInvitationStates(): array
    {
        return [
            ['NEW', true], ['SIGNED', true], ['unresolved approval', true],
            ['completed approval', false], ['REJECTED', false], ['EXPIRED', false],
            ['unsigned draft', false], ['another legal entity', false], ['another email', false],
            ['another employee type', false], ['outdated invitation', false], ['newer rejected invitation', false],
        ];
    }

    #[DataProvider('otherEmploymentStates')]
    public function test_an_unaccepted_invitation_keeps_the_owner_returned_by_ehealth(bool $hasOtherEntity): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee, $details] = $this->fixture('different_party');
        if ($hasOtherEntity) {
            $this->employInAnotherEntity($entity, $oldUser, $oldEmployee);
        }
        $details['uuid'] = $oldEmployee->uuid;
        $details['party']['uuid'] = $oldUser->party->uuid;
        $this->mockEmployees($entity, $details);

        $this->completeLogin($entity, $oldUser, null);

        $this->assertSame('APPROVED', $oldEmployee->fresh()->status->value);
        $this->assertSame($oldUser->id, $oldEmployee->fresh()->userId);
        $this->assertSame(1, Employee::activeOwners($entity->id)->count());
        $this->assertDatabaseHas('employee_users', ['employee_id' => $oldEmployee->id, 'user_id' => $oldUser->id]);
    }

    public function test_repeated_combined_login_does_not_duplicate_the_owner(): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee, $details] = $this->fixture('different_party');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->mockEmployees($entity, $details);
            $this->completeLogin($entity, $newUser, null);
        }

        $this->assertSame(1, Employee::activeOwners($entity->id)->count());
        $this->assertSame(1, Employee::whereUuid($details['uuid'])->count());
        $this->assertSame('STOPPED', $oldEmployee->fresh()->status->value);
        $this->assertSame($oldUser->id, $oldEmployee->fresh()->userId);
    }

    #[DataProvider('nonOwnerRoles')]
    public function test_other_roles_are_not_processed_as_owner_replacements(string $role): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee] = $this->fixture('different_party');
        if ($role === 'PHARMACY_OWNER') {
            $entity->update(['legal_entity_type_id' => DB::table('legal_entity_types')->whereName('PHARMACY')->value('id')]);
        }
        $employee = $this->additionalEmployee($entity, $oldUser, $role);
        $before = $employee->fresh()->getRawOriginal();
        $api = Mockery::mock(EmployeeApi::class);
        $api->shouldReceive('getMany')->never();
        $this->instance(EmployeeApi::class, $api);

        $this->completeLogin($entity, $oldUser, $role);
        Repository::legalEntity()->disableOldOwner($employee, $newUser->id, $entity);

        $this->assertSame($before, $employee->fresh()->getRawOriginal());
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $oldUser->id]);
        $this->assertSame('APPROVED', $oldEmployee->fresh()->status->value);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($oldUser->fresh()->hasRole($role, $guard));
        }
    }

    public static function nonOwnerRoles(): array
    {
        return array_map(fn ($role) => [$role], ['ADMIN', 'HR', 'DOCTOR', 'PHARMACY_OWNER', 'REORGANIZATION_OWNER']);
    }

    #[DataProvider('ownerScopes')]
    public function test_missing_or_incomplete_owner_scopes_do_not_trigger_replacement(bool $emptyRole): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee] = $this->fixture('different_party');
        $role = Role::findByName('OWNER', 'ehealth');
        if ($emptyRole) {
            $role->permissions()->detach();
        } else {
            $permission = Permission::findOrCreate('connection:write', 'ehealth');
            $permission->legalEntityTypes()->syncWithoutDetaching([$entity->legal_entity_type_id]);
            $role->givePermissionTo($permission);
        }
        $api = Mockery::mock(EmployeeApi::class);
        $api->shouldReceive('getMany')->never();
        $this->instance(EmployeeApi::class, $api);

        $this->completeLogin($entity, $newUser, null);

        $this->assertSame('APPROVED', $oldEmployee->fresh()->status->value);
        $this->assertSame(1, Employee::whereLegalEntityId($entity->id)->count());
    }

    public static function ownerScopes(): array
    {
        return ['empty OWNER configuration' => [true], 'only non-owner scopes granted' => [false]];
    }

    /**
     * A combined login can discover an external replacement without claiming another account's position.
     * Owner discovery must not unlock connection creation before the next scoped login.
     *
     * @param  string  $scenario
     * @return void
     */
    #[TestWith(['unlinked'])]
    #[TestWith(['linked'])]
    #[TestWith(['other account'])]
    #[TestWith(['other party'])]
    #[TestWith(['inactive'])]
    #[TestWith(['wrong legal entity'])]
    #[TestWith(['unavailable'])]
    #[TestWith(['ambiguous'])]
    #[TestWith(['assigned during login'])]
    public function test_combined_owner_discovery_and_dashboard_notice(string $scenario): void
    {
        [$entity, $oldUser, $user, $previous, $details] = $this->fixture('different_party');
        $user->revokeOwnerAccess();
        $this->instance('legalEntity', $entity);
        foreach (['ADMIN', 'HR', 'RECEPTIONIST'] as $role) {
            $this->additionalEmployee($entity, $user, $role);
        }
        $scopes = ['employee:read', 'employee:details'];
        config(['ehealth.roles.ADMIN' => $scopes, 'ehealth.roles.OWNER' => [...$scopes, 'connection:write']]);
        foreach (['web', 'ehealth'] as $guard) {
            foreach (config('ehealth.roles.OWNER') as $name) {
                $permission = Permission::findOrCreate($name, $guard);
                $permission->legalEntityTypes()->syncWithoutDetaching([$entity->legal_entity_type_id]);
                Role::findByName('OWNER', $guard)->givePermissionTo($permission);
                if (in_array($name, $scopes, true)) {
                    Role::findByName('ADMIN', $guard)->givePermissionTo($permission);
                }
            }
        }

        if (in_array($scenario, ['linked', 'other account'], true)) {
            $account = $scenario === 'linked' ? $user : $this->user($user->party);
            Employee::create([
                'uuid' => $details['uuid'], 'legal_entity_id' => $entity->id,
                'user_id' => $account->id, 'party_id' => $user->partyId, 'employee_type' => 'OWNER',
                'status' => 'APPROVED', 'is_active' => true, 'position' => $details['position'],
                'start_date' => $details['start_date'],
            ]);
        }
        if ($scenario === 'assigned during login') {
            Event::forget(EHealthUserLogin::class);
            Event::listen(EHealthUserLogin::class, function (EHealthUserLogin $event): void {
                $event->user->assignRole(['OWNER', 'REORGANIZATION_OWNER']);
            });
            Event::listen(EHealthUserLogin::class, OwnerNewReplace::class);
        }
        if ($scenario === 'other party') {
            $details['party']['uuid'] = $oldUser->party->uuid;
        }
        if ($scenario === 'wrong legal entity') {
            $details['legal_entity_uuid'] = (string) Str::uuid();
        }
        $details['is_active'] = $scenario !== 'inactive';
        $calls = [];
        $this->stubOwnerDiscovery($details, $scenario, $entity, $calls);
        $response = $this->completeLogin($entity, $user, null, $scopes);
        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertSame(match ($scenario) {
            'assigned during login' => [],
            'other party', 'ambiguous' => ['/api/employees'],
            default => ['/api/employees', '/api/employees/' . $details['uuid']],
        }, $calls);
        $assigned = in_array($scenario, ['linked', 'assigned during login'], true);
        $this->assertSame($assigned, $user->fresh()->hasRole('OWNER', 'ehealth'));
        $this->assertSame($scenario === 'linked', $previous->fresh()->status->value === 'STOPPED');
        $this->assertSame($scenario !== 'linked', $oldUser->fresh()->hasRole('OWNER', 'ehealth'));
        $this->assertFalse($user->fresh()->hasDirectPermission('connection:write'));
        $this->assertFalse($user->fresh()->can('connection:write'));
        $this->assertFalse($user->fresh()->can('create', Connection::class));
        if ($scenario === 'other account') {
            $this->assertSame($account->id, Employee::whereUuid($details['uuid'])->sole()->userId);
        }

        // Advance through the intermediate dashboard redirect before the layout consumes the message.
        Session::ageFlashData();
        $redirect = (new HomeController())->dashboard();
        $this->assertSame(route('employee.index', [$entity]), $redirect->getTargetUrl());
        Session::ageFlashData();
        $notice = match ($scenario) {
            'linked', 'assigned during login' => __('auth.login.owner_assigned'),
            'unlinked' => __('auth.login.confirm_owner'),
            default => null,
        };
        $this->assertSame($notice, session('info'));
        Session::ageFlashData();
        $this->assertNull(session('info'));
        $this->assertNull(session('owner_login_notice'));

        if ($scenario === 'unlinked') {
            $this->assertDatabaseMissing('employees', ['uuid' => $details['uuid']]);
            $this->mockEmployees($entity, $details);
            $response = $this->completeLogin($entity, $user->fresh(), 'OWNER', config('ehealth.roles.OWNER'));
            $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
            $this->assertSame($user->id, Employee::whereUuid($details['uuid'])->sole()->userId);
            $this->assertTrue($user->fresh()->hasAllowedRole('OWNER'));
            $this->assertTrue($user->fresh()->can('create', Connection::class));
            $this->assertSame('STOPPED', $previous->fresh()->status->value);
            $this->assertNull(session('owner_login_notice'));
        }
    }

    /**
     * Exercise the employee validators with the list and details responses returned by eHealth.
     *
     * @param  array  $details
     * @param  string  $scenario
     * @param  LegalEntity  $entity
     * @param  string[]  $calls
     * @return void
     */
    protected function stubOwnerDiscovery(array $details, string $scenario, LegalEntity $entity, array &$calls): void
    {
        $remote = $details;
        $remote['id'] = $details['uuid'];
        $remote['legal_entity_id'] = $details['legal_entity_uuid'] ?? $entity->uuid;
        $remote['party']['id'] = $details['party']['uuid'];
        $remote['party']['tax_id'] = '1234567890';
        $remote['party']['verification_status'] = 'VERIFIED';
        unset($remote['uuid'], $remote['legal_entity_uuid'], $remote['party']['uuid']);
        config(['ehealth.api.domain' => 'https://example.test']);
        $api = new EmployeeApi();
        $api->preventStrayRequests()->stub([function ($request) use ($remote, $scenario, $entity, &$calls) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $calls[] = $path;
            if ($path === '/api/employees') {
                $this->assertSame($entity->uuid, $request['legal_entity_id']);
                $this->assertSame('APPROVED', $request['status']);
                $this->assertSame('OWNER', $request['employee_type']);
                $listed = array_diff_key($remote, ['is_active' => true]);

                return Http::response(['data' => $scenario === 'ambiguous' ? [$listed, $listed] : [$listed]]);
            }
            if ($scenario === 'unavailable') {
                throw new EHealthConnectionException('offline');
            }

            return Http::response(['data' => $remote]);
        }]);
        $this->instance(EmployeeApi::class, $api);
    }

    public function test_combined_login_of_a_different_party_does_not_take_over_the_owner(): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee, $details] = $this->fixture('different_party');
        $details['uuid'] = $oldEmployee->uuid;
        $details['party']['uuid'] = $oldUser->party->uuid;
        $before = $oldEmployee->fresh()->getRawOriginal();
        $this->mockEmployees($entity, $details);

        $response = $this->completeLogin($entity, $newUser, null);

        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertSame($before, $oldEmployee->fresh()->getRawOriginal());
        $this->assertDatabaseMissing('employee_users', ['employee_id' => $oldEmployee->id, 'user_id' => $newUser->id]);
    }

    #[DataProvider('invalidRemoteOwners')]
    public function test_invalid_remote_owner_data_cannot_change_local_employees(string $field, mixed $value): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee, $details] = $this->fixture('different_party');
        data_set($details, $field, $value);
        $this->mockEmployees($entity, $details);

        $response = $this->completeLogin($entity, $newUser, null);

        $this->assertSame(route('login'), $response->getTargetUrl());
        $this->assertSame('APPROVED', $oldEmployee->fresh()->status->value);
        $this->assertDatabaseMissing('employees', ['uuid' => $details['uuid']]);
    }

    public static function invalidRemoteOwners(): array
    {
        return [
            ['employee_type', 'HR'], ['status', 'STOPPED'], ['is_active', false],
            ['party.uuid', null], ['legal_entity_uuid', '00000000-0000-4000-8000-000000000001'],
        ];
    }

    public function test_a_remote_uuid_cannot_overwrite_another_employee_type_or_entity(): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee, $details] = $this->fixture('different_party');
        [$otherEntity, $otherOwner] = $this->employInAnotherEntity($entity, $oldUser, $oldEmployee);
        $doctor = $this->additionalEmployee($entity, $oldUser, 'DOCTOR');
        foreach ([$doctor, $otherOwner] as $employee) {
            $before = $employee->fresh()->getRawOriginal();
            $details['uuid'] = $employee->uuid;
            $this->mockEmployees($entity, $details);

            $this->completeLogin($entity, $newUser, null);

            $this->assertSame($before, $employee->fresh()->getRawOriginal());
            $this->assertSame('APPROVED', $oldEmployee->fresh()->status->value);
        }
    }

    /**
     * Send credentials once for a new account and assign roles only on initial registration.
     *
     * @param  bool  $isReplacement
     * @return void
     */
    #[TestWith([true], 'replacement')]
    #[TestWith([false], 'registration')]
    public function test_creating_a_new_owner_account_defers_roles_only_for_replacement(bool $isReplacement): void
    {
        [$entity, $oldUser, , $oldEmployee] = $this->fixture('same_user');
        $guard = $isReplacement ? 'ehealth' : 'web';
        $this->actingAs($oldUser, $guard);
        Event::fake([LegalEntityCreate::class]);
        $component = $isReplacement ? new EditLegalEntity() : new CreateLegalEntity();
        $component->isOwnerChanged = $isReplacement;
        $component->legalEntityForm = new LegalEntitiesForms($component, 'legalEntityForm');
        $component->legalEntityForm->owner = ['email' => 'invited@example.test'];

        $user = new \ReflectionMethod(LegalEntityComponent::class, 'createUser')->invoke($component);

        $this->assertSame('invited@example.test', $user->email);
        $this->assertSame($guard, Auth::getDefaultDriver());
        Event::assertDispatchedOnce(LegalEntityCreate::class);
        Event::assertDispatched(LegalEntityCreate::class, fn ($event) => $event->authenticatedUser->is($oldUser) && $event->owner->is($user));
        foreach (['web', 'ehealth'] as $driver) {
            $this->assertSame(!$isReplacement, $user->fresh()->hasRole('OWNER', $driver));
            $this->assertSame(!$isReplacement, $user->fresh()->hasRole('REORGANIZATION_OWNER', $driver));
        }
        $this->assertSame($oldEmployee->id, $entity->getOwner()->id);
    }

    /**
     * Synchronize the confirmed position on first OWNER login without preassigned roles.
     *
     * @return void
     */
    public function test_a_new_owner_without_a_local_party_can_complete_the_first_login(): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee, $details] = $this->fixture('different_party');
        $newUser->revokeOwnerAccess();
        $newUser->update(['party_id' => null]);
        $newUser->unsetRelation('party');
        $this->mockEmployees($entity, $details);

        $response = $this->completeLogin($entity, $newUser);

        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertSame($details['party']['uuid'], $newUser->fresh()->party->uuid);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($newUser->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($newUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
        }
        $this->assertSame('STOPPED', $oldEmployee->fresh()->status->value);
        $this->assertSame($oldUser->id, $oldEmployee->fresh()->userId);
    }

    #[DataProvider('remoteOwnerCounts')]
    public function test_empty_or_ambiguous_remote_owner_lists_do_not_deactivate_anyone(int $count): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee] = $this->fixture('different_party');
        $api = Mockery::mock(EmployeeApi::class);
        $api->shouldReceive('getMany')->once()->andReturn($this->response(array_fill(0, $count, ['uuid' => (string) Str::uuid()])));
        $api->shouldReceive('getDetails')->never();
        $this->instance(EmployeeApi::class, $api);

        $response = $this->completeLogin($entity, $newUser, null);

        $this->assertSame(route('login'), $response->getTargetUrl());
        $this->assertSame('APPROVED', $oldEmployee->fresh()->status->value);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $oldEmployee->id, 'user_id' => $oldUser->id]);
    }

    public static function remoteOwnerCounts(): array
    {
        return [[0], [2]];
    }

    /**
     * Exercise EmployeeCreate before the independent OWNER discovery listener can change the result.
     *
     * @param  string  $status
     * @param  bool|null  $active  Null means the list omits is_active.
     * @param  string  $details  Expected details lookup and response.
     * @param  bool  $replace
     * @param  bool  $imported
     * @return void
     */
    #[TestWith(['APPROVED', false, 'none', false], 'inactive pending creation')]
    #[TestWith(['APPROVED', false, 'none', false, true], 'inactive imported position')]
    #[TestWith(['STOPPED', true, 'none', false], 'stopped despite active flag')]
    #[TestWith(['REORGANIZED', true, 'none', false], 'reorganized owner')]
    #[TestWith(['APPROVED', true, 'none', true], 'confirmed by list')]
    #[TestWith(['APPROVED', null, 'active', true], 'confirmed by details')]
    #[TestWith(['APPROVED', null, 'inactive', false], 'inactive details')]
    #[TestWith(['APPROVED', null, 'stopped', false], 'stopped details')]
    #[TestWith(['APPROVED', null, 'other employee', false], 'different employee UUID')]
    #[TestWith(['APPROVED', null, 'other party', false], 'different party UUID')]
    #[TestWith(['APPROVED', null, 'other type', false], 'different employee type')]
    #[TestWith(['APPROVED', null, 'other entity', false], 'another legal entity')]
    #[TestWith(['APPROVED', null, 'unavailable', false], 'details unavailable')]
    #[TestWith(['APPROVED', null, 'ambiguous', false], 'multiple possible owners without activity flags')]
    #[TestWith(['APPROVED', null, 'one candidate', true], 'ignore inactive and stopped positions before lookup')]
    public function test_employee_create_requires_an_active_approved_owner_in_the_login_legal_entity(
        string $status,
        ?bool $active,
        string $details,
        bool $replace,
        bool $imported = false,
    ): void {
        [$entity, $oldUser, $user, $owner, $remote] = $this->fixture('different_party');
        [$otherEntity, $otherOwner] = $this->employInAnotherEntity($entity, $oldUser, $owner);
        $remote['party']['tax_id'] = '1234567890';
        $remote['party']['second_name'] = 'Test';
        $remote['status'] = $status;
        if ($active === null) {
            unset($remote['is_active']);
        } else {
            $remote['is_active'] = $active;
        }

        $position = [
            'legal_entity_id' => $entity->id, 'legal_entity_uuid' => $entity->uuid, 'party_id' => $user->partyId,
            'employee_type' => 'OWNER', 'position' => $remote['position'], 'start_date' => $remote['start_date'],
        ];
        $employee = $imported ? Employee::create($position + [
            'uuid' => $remote['uuid'], 'status' => 'APPROVED', 'is_active' => false,
        ]) : null;
        $request = EmployeeRequest::create($position + [
            'uuid' => (string) Str::uuid(), 'email' => $user->email, 'employee_id' => $employee?->id,
            'status' => $imported ? 'APPROVED' : 'NEW', 'applied_at' => $imported ? now() : null,
            'sync_status' => $imported ? 'COMPLETED' : null,
        ]);
        $request->revision()->create(['status' => 'SENT', 'data' => ['party' => $remote['party']]]);

        $listed = [$remote];
        if ($details === 'ambiguous') {
            $listed[] = array_replace($remote, ['uuid' => (string) Str::uuid()]);
        } elseif ($details === 'one candidate') {
            $listed[] = array_replace($remote, ['uuid' => (string) Str::uuid(), 'is_active' => false]);
            $listed[] = array_replace($remote, ['uuid' => (string) Str::uuid(), 'status' => 'STOPPED', 'is_active' => true]);
        }

        $api = Mockery::mock(EmployeeApi::class);
        $api->shouldReceive('getMany')->once()->andReturn($this->response($listed));
        if ($details === 'none' || $details === 'ambiguous') {
            $api->shouldNotReceive('getDetails');
        } elseif ($details === 'unavailable') {
            $api->shouldReceive('getDetails')->once()->with($remote['uuid'])
                ->andThrow(new EHealthConnectionException('Test connection failure'));
        } else {
            $response = array_replace_recursive($remote, [
                'is_active' => true, 'legal_entity_uuid' => $entity->uuid,
            ], match ($details) {
                'active', 'one candidate' => [],
                'inactive' => ['is_active' => false],
                'stopped' => ['status' => 'STOPPED'],
                'other employee' => ['uuid' => $owner->uuid],
                'other party' => ['party' => ['uuid' => $oldUser->party->uuid]],
                'other type' => ['employee_type' => 'HR'],
                'other entity' => ['legal_entity_uuid' => $otherEntity->uuid],
            });
            $api->shouldReceive('getDetails')->once()->with($remote['uuid'])->andReturn($this->response($response));
        }
        $this->instance(EmployeeApi::class, $api);
        Event::forget(EHealthUserLogin::class);
        Event::listen(EHealthUserLogin::class, EmployeeCreate::class);
        $response = $this->completeLogin($entity, $user);

        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertSame($replace ? 'STOPPED' : 'APPROVED', $owner->fresh()->status->value);
        $this->assertSame($replace ? $remote['uuid'] : $owner->uuid, Employee::activeOwners($entity->id)->sole()->uuid);
        $this->assertSame($replace ? [] : [$oldUser->id], $owner->users()->get()->modelKeys());
        $this->assertSame($replace ? $user->id : null, $request->fresh()->userId);
        if (!$replace) {
            $this->assertSame($employee?->id, $request->fresh()->employeeId);
            $this->assertSame($imported ? 'APPROVED' : 'NEW', $request->fresh()->status->value);
            $this->assertSame($imported ? 1 : 0, Employee::whereUuid($remote['uuid'])->count());
        }
        $this->assertSame($replace ? 'APPLIED' : 'SENT', $request->revision->status->value);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertSame(!$replace, $oldUser->fresh()->hasRole('OWNER', $guard));
            $this->assertSame(!$replace, $oldUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
        }

        // The same account and party remain OWNER in the other legal entity.
        setPermissionsTeamId($otherEntity->id);
        $this->assertSame($otherOwner->id, Employee::activeOwners($otherEntity->id)->sole()->id);
        $this->assertSame([$oldUser->id], $otherOwner->users()->get()->modelKeys());
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($oldUser->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($oldUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
        }
    }

    public function test_ambiguous_employee_requests_do_not_block_combined_owner_replacement(): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee, $details] = $this->fixture('different_party');
        $details['party']['tax_id'] = '1234567890';
        $details['party']['second_name'] = 'Test';
        foreach (range(1, 2) as $attempt) {
            $request = EmployeeRequest::create([
                'uuid' => (string) Str::uuid(), 'legal_entity_id' => $entity->id, 'legal_entity_uuid' => $entity->uuid,
                'employee_type' => 'OWNER', 'position' => $details['position'], 'start_date' => $details['start_date'],
                'status' => 'NEW', 'email' => $newUser->email, 'party_id' => $newUser->partyId,
            ]);
            $request->revision()->create(['status' => 'SENT', 'data' => ['party' => $details['party']]]);
        }
        $api = Mockery::mock(EmployeeApi::class);
        $api->shouldReceive('getMany')->once()->with([
            'legal_entity_id' => $entity->uuid,
            'tax_id' => '1234567890',
            'page_size' => config('ehealth.api.page_size'),
        ], 1, true)
            ->andReturn($this->response([$details]));
        $api->shouldReceive('getMany')->once()->with(['legal_entity_id' => $entity->uuid, 'status' => 'APPROVED', 'employee_type' => 'OWNER'])
            ->andReturn($this->response([['uuid' => $details['uuid']]]));
        $api->shouldReceive('getDetails')->once()->with($details['uuid'])->andReturn($this->response($details));
        $this->instance(EmployeeApi::class, $api);
        Event::forget(EHealthUserLogin::class);
        Event::listen(EHealthUserLogin::class, EmployeeCreate::class);
        Event::listen(EHealthUserLogin::class, OwnerNewReplace::class);

        $response = $this->completeLogin($entity, $newUser, null);

        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertSame('STOPPED', $oldEmployee->fresh()->status->value);
        $this->assertDatabaseHas('employees', ['uuid' => $details['uuid'], 'user_id' => $newUser->id, 'status' => 'APPROVED']);
        $this->assertSame(1, Employee::activeOwners($entity->id)->count());
    }

    private function additionalEmployee(LegalEntity $entity, User $user, string $type): Employee
    {
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $entity->id, 'legal_entity_uuid' => $entity->uuid,
            'employee_type' => $type, 'status' => 'APPROVED', 'position' => 'P14', 'is_active' => true,
            'user_id' => $user->id, 'party_id' => $user->partyId,
            'start_date' => '2025-02-01', 'inserted_at' => '2025-02-01 00:00:00',
        ]);
        $employee->users()->attach($user->id);
        foreach (['web', 'ehealth'] as $guard) {
            Auth::shouldUse($guard);
            Role::findOrCreate($type, $guard);
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $user->assignRole($type);
        }
        Auth::shouldUse('ehealth');

        return $employee;
    }

    #[DataProvider('ownerScenarios')]
    public function test_new_owner_login_stops_the_old_employee_without_affecting_another_legal_entity(string $scenario): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee, $details] = $this->fixture($scenario);
        [$otherEntity, $otherEmployee] = $this->employInAnotherEntity($entity, $oldUser, $oldEmployee);
        $this->mockEmployees($entity, $details);

        $response = $this->completeLogin($entity, $newUser);

        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertAuthenticatedAs($newUser, 'ehealth');
        $this->assertSame(Session::getId(), $newUser->fresh()->sessionId);
        $this->assertTrue(app(TokenStorage::class)->hasBearerToken());
        $this->assertSame('STOPPED', $oldEmployee->fresh()->status->value);
        $this->assertFalse(Employee::activeOwners($entity->id)->whereKey($oldEmployee->id)->exists());
        $newEmployee = Employee::whereUuid($details['uuid'])->sole();
        $this->assertSame('APPROVED', $newEmployee->status->value);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $newEmployee->id, 'user_id' => $newUser->id]);

        $this->assertSame('APPROVED', $otherEmployee->fresh()->status->value);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $otherEmployee->id, 'user_id' => $oldUser->id]);
        setPermissionsTeamId($otherEntity->id);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($oldUser->fresh()->hasRole('OWNER', $guard));
            $this->assertTrue($oldUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
        }
    }

    #[DataProvider('otherEmploymentStates')]
    public function test_failed_new_owner_login_keeps_the_old_owner_and_preserves_the_original_error(bool $hasOtherEmployment): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee, $details] = $this->fixture('different_party');
        if ($hasOtherEmployment) {
            $this->employInAnotherEntity($entity, $oldUser, $oldEmployee);
        }
        $this->mockEmployees($entity, $details, failDetails: true);
        Http::fake(['*' => Http::response(['data' => []])]);

        $response = $this->completeLogin($entity, $newUser);

        $this->assertSame(route('login'), $response->getTargetUrl());
        $this->assertSame(__('auth.login.error.owner_replacement.new_owner_details_not_found'), session('error'));
        $this->assertGuest('ehealth');
        $this->assertGuest('web');
        $this->assertNull($newUser->fresh()->sessionId);
        $this->assertFalse(app(TokenStorage::class)->hasBearerToken());
        $this->assertSame('APPROVED', $oldEmployee->fresh()->status->value);
        $this->assertDatabaseMissing('employees', ['uuid' => $details['uuid']]);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $oldEmployee->id, 'user_id' => $oldUser->id]);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($oldUser->fresh()->hasRole('OWNER', $guard));
        }
    }

    /**
     * Log out the current owner without sending credentials to an existing replacement account.
     *
     * @param  bool  $hasOtherEmployment
     * @return void
     */
    #[DataProvider('otherEmploymentStates')]
    public function test_submitting_an_owner_replacement_logs_out_the_current_owner_with_the_success_message(bool $hasOtherEmployment): void
    {
        [$entity, $oldUser, $newUser, $oldEmployee] = $this->fixture('different_party');
        if ($hasOtherEmployment) {
            $this->employInAnotherEntity($entity, $oldUser, $oldEmployee);
        }
        Event::fake([LegalEntityCreate::class]);
        Gate::before(fn () => true);
        Session::start();
        app(TokenStorage::class)->store($this->tokenData($entity, $oldUser));
        Auth::guard('ehealth')->login($oldUser);
        Auth::shouldUse('ehealth');
        new SessionBinder()->bind($oldUser);
        Session::save();
        $sessionId = Session::getId();
        $request = Request::create('/livewire/update', 'POST');
        $request->setLaravelSession(app('session.store'));
        $this->app->instance('request', $request);
        $api = Mockery::mock(AuthApi::class);
        $api->shouldReceive('logout')->once()->with('test-access-token')->andReturn($this->response([]));
        $this->instance(AuthApi::class, $api);

        // Keep the real updateLegalEntity(), handleSuccessResponse(), createUser()
        // and Logout; isolate signing, validation and upstream response mapping.
        $component = Mockery::mock(EditLegalEntity::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $form = Mockery::mock(LegalEntitiesForms::class, [$component, 'legalEntityForm'])->makePartial();
        $form->shouldReceive('allFieldsValidate')->once()->andReturnNull();
        $form->owner = ['email' => $newUser->email];
        $component->legalEntityForm = $form;
        $component->isOwnerChanged = true;
        foreach (['legalEntity' => $entity, 'entityCacheKey' => 'test.entity', 'ownerCacheKey' => 'test.owner', 'stepCacheKey' => 'test.steps'] as $property => $value) {
            new ReflectionProperty(LegalEntityComponent::class, $property)->setValue($component, $value);
        }
        $upstreamResponse = ['urgent' => ['employee_request_id' => 'request-uuid']];
        $component->shouldReceive('signLegalEntity')->once()->andReturn(['request' => [], 'response' => $upstreamResponse]);
        $component->shouldReceive('filterUnprovidedFields')->once()->andReturn($upstreamResponse);
        $component->shouldReceive('createNewLegalEntity')->once()->andReturn($entity);
        $component->shouldReceive('createEmployeeRequest')->once()->with($entity, [], 'request-uuid')->andReturnNull();

        $response = $component->updateLegalEntity();

        $this->assertNotNull($response);
        $this->assertFalse(session()->has('success'));
        $this->assertFalse(session()->has('error'));
        $this->assertGuest('ehealth');
        $this->assertNull($oldUser->fresh()->sessionId);
        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);
        $this->assertFalse(app(TokenStorage::class)->hasBearerToken());
        Event::assertNotDispatched(LegalEntityCreate::class);
        $this->assertSame('APPROVED', $oldEmployee->fresh()->status->value);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $oldEmployee->id, 'user_id' => $oldUser->id]);

        $this->withoutVite();
        $html = $this->get($response->getTargetUrl())->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, e(__('forms.replace_successful'))));
        $this->assertFalse(session()->has('success'));
        $this->get(route('mis.login'))->assertOk()->assertDontSee(__('forms.replace_successful'));
    }

    public static function otherEmploymentStates(): array
    {
        return [
            'only the current entity' => [false],
            'also employed in another entity' => [true],
        ];
    }

    private function employInAnotherEntity(LegalEntity $entity, User $user, Employee $employee): array
    {
        $otherEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'legal_entity_type_id' => $entity->legal_entity_type_id,
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'is_active' => true,
        ]);
        $otherEmployee = $employee->replicate()->fill([
            'uuid' => (string) Str::uuid(),
            'legal_entity_id' => $otherEntity->id,
            'legal_entity_uuid' => $otherEntity->uuid,
        ]);
        $otherEmployee->save();
        $otherEmployee->users()->attach($user->id);
        setPermissionsTeamId($otherEntity->id);
        foreach (['web', 'ehealth'] as $guard) {
            Auth::shouldUse($guard);
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $user->assignRole(['OWNER', 'REORGANIZATION_OWNER']);
        }
        setPermissionsTeamId($entity->id);
        $user->unsetRelation('roles')->unsetRelation('permissions');
        Auth::shouldUse('ehealth');

        return [$otherEntity, $otherEmployee];
    }

    /**
     * Each step represents an accepted invitation confirmed by eHealth during OWNER login.
     *
     * @param  list<array{string, string}>  $steps
     * @return void
     */
    #[DataProvider('ownerLoginSequences')]
    public function test_owner_logins_preserve_positions_in_both_legal_entities(array $steps): void
    {
        [$entities, $owners, $accounts, $staff, $details] = $this->twoLegalEntitiesWithSharedStaff();

        if (in_array('existingEmail', array_column($steps, 1), true)) {
            $accounts['existingEmail'] = $this->user($accounts['original']->party);
        }

        // Run approved email recovery before the replacement listener, as on a real login.
        Event::forget(EHealthUserLogin::class);
        Event::listen(EHealthUserLogin::class, EmployeeCreate::class);
        Event::listen(EHealthUserLogin::class, OwnerNewReplace::class);
        config(['ehealth.api.oauth.user' => 'https://example.test/oauth/user']);
        $responses = Http::fakeSequence('example.test/oauth/user');
        Mail::fake();
        $this->assertOwnerAndStaffLinks($entities, $owners, $staff, $accounts);

        foreach ($steps as [$key, $name]) {
            $entity = $entities[$key];
            setPermissionsTeamId($entity->id);
            $previous = $owners[$key];
            $target = $accounts[$name] ?? null;
            $email = $target?->email ?? $name.'@example.test';
            $party = $target?->party;
            if (!$party && in_array($name, ['newEmail', 'otherEmail'], true)) {
                $party = Party::findOrFail($previous->partyId);
            }
            if (!$party) {
                $party = new Party([
                    'uuid' => (string) Str::uuid(), 'first_name' => 'External', 'last_name' => $name,
                    'gender' => 'MALE', 'tax_id' => (string) (2000000000 + count($accounts)),
                ]);
                $this->assertDatabaseMissing('parties', ['tax_id' => $party->taxId]);
            }

            $emailChange = $party->id === $previous->partyId;
            $details['legal_entity_uuid'] = $entity->uuid;
            $details['uuid'] = $emailChange ? $previous->uuid : (string) Str::uuid();
            $details['party'] = array_merge($details['party'], $party->only(['uuid', 'first_name', 'last_name', 'tax_id']));
            if ($emailChange && $target) {
                EmployeeRequest::create([
                    'uuid' => (string) Str::uuid(), 'legal_entity_id' => $entity->id, 'employee_id' => $previous->id,
                    'party_id' => $party->id, 'email' => $email, 'employee_type' => 'OWNER', 'status' => 'APPROVED',
                    'sync_status' => 'COMPLETED', 'applied_at' => now(), 'start_date' => null,
                ]);
            }

            if (!$target) {
                $this->assertDatabaseMissing('users', ['email' => $email]);
                $this->assertDatabaseMissing('employee_requests', ['email' => $email]);
                $target = new User();
                $target->uuid = (string) Str::uuid();
                $responses->push(['data' => [
                    'id' => $target->uuid, 'email' => $email, 'is_blocked' => false,
                    'inserted_at' => '2026-01-01T00:00:00Z', 'updated_at' => '2026-01-01T00:00:00Z',
                ]]);
            }
            $this->mockEmployees($entity, $details);
            $this->loginWithOwnerIdentity($entity, $target);
            $account = User::whereEmail($email)->sole();
            $this->assertSame($target->uuid, $account->uuid);
            $this->assertSame($party->uuid, $account->party->uuid);
            $this->assertSame($party->taxId, $account->party->taxId);
            $this->assertAuthenticatedAs($account, 'ehealth');
            $accounts[$name] = $account;

            if (!$emailChange) {
                $this->assertSame('STOPPED', $previous->fresh()->status->value);
                $this->assertSame($previous->userId, $previous->fresh()->userId);
                $this->assertDatabaseMissing('employee_users', ['employee_id' => $previous->id]);
            }

            $owner = Employee::whereUuid($details['uuid'])->sole();
            if ($emailChange) {
                $this->assertSame($previous->id, $owner->id);
            }
            $this->assertSame($account->id, $owner->userId);
            $this->assertSame($account->partyId, $owner->partyId);
            $owners[$key] = $owner;
            $this->assertOwnerAndStaffLinks($entities, $owners, $staff, $accounts);
        }
    }

    /**
     * @return array<string, array{list<array{string, string}>}>
     */
    public static function ownerLoginSequences(): array
    {
        $promote = [['primary', 'B'], ['outpatient', 'A']];
        $restore = [['primary', 'original'], ['outpatient', 'original']];
        $changeEmails = [['primary', 'newEmail'], ['outpatient', 'otherEmail']];

        return [
            'staff promotions and original owner returning' => [[...$promote, ...$restore]],
            'reverse order' => [[...array_reverse($promote), ...array_reverse($restore)]],
            'owners from another MIS' => [[['primary', 'externalB'], ['outpatient', 'externalA'], ...$restore]],
            'shared owner first seen in another MIS' => [[
                ...$promote, ['primary', 'externalOriginal'], ['outpatient', 'externalOriginal'],
            ]],
            'new emails and return to the original email' => [[...$changeEmails, ...$restore]],
            'existing account shared across legal entities' => [[['outpatient', 'existingEmail'], ['primary', 'existingEmail']]],
            'staff keep their original jobs when owner emails change' => [[...$promote, ...$changeEmails, ...$promote]],
        ];
    }

    /**
     * A verified MIS account cannot authorize the creation of a different user during the regular callback.
     *
     * @return void
     */
    public function test_regular_owner_callback_rejects_an_unknown_identity_after_another_users_two_factor_check(): void
    {
        [$entities, $owners, $accounts, $staff] = $this->twoLegalEntitiesWithSharedStaff();
        $entity = $entities['primary'];
        $external = new User();
        $external->uuid = (string) Str::uuid();
        $email = 'external-owner@example.test';
        config(['ehealth.api.oauth.user' => 'https://example.test/oauth/user']);
        Http::fake([
            'example.test/oauth/user' => Http::response(['data' => [
                'id' => $external->uuid, 'email' => $email, 'is_blocked' => false,
                'inserted_at' => '2026-01-01T00:00:00Z', 'updated_at' => '2026-01-01T00:00:00Z',
            ]]),
            '*' => Http::response(['data' => []]),
        ]);
        Session::start();
        Session::put('selected_legal_entity_uuid_for_ehealth', $entity->uuid);
        Session::put('logined_guard', 'ehealth');
        Session::put('single_role_login', 'OWNER');
        Session::put('mis_2fa', ['user_id' => $accounts['original']->id, 'verified_at' => now()->toIso8601String()]);
        $controller = Mockery::mock(EHealthLoginController::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $controller->shouldReceive('sendEHealthTokenRequest')->once()->andReturn($this->tokenData($entity, $external));

        $response = $controller(Request::create('/ehealth/oauth', 'GET', ['code' => 'test-code']));

        $this->assertSame(route('login'), $response->getTargetUrl());
        $this->assertSame(__('auth.login.error.user_authentication'), session('error'));
        $this->assertGuest('ehealth');
        $this->assertDatabaseMissing('users', ['email' => $email]);
        $this->assertOwnerAndStaffLinks($entities, $owners, $staff, $accounts);
    }

    /**
     * Create the same owner and two staff accounts with distinct jobs in both legal entities.
     *
     * @return array{array<string, LegalEntity>, array<string, Employee>, array<string, User>, array<string, array<string, Employee>>, array}
     */
    protected function twoLegalEntitiesWithSharedStaff(): array
    {
        [$primary, $original, , $firstOwner, $details] = $this->fixture('same_user');
        [$outpatient, $secondOwner] = $this->employInAnotherEntity($primary, $original, $firstOwner);
        $typeId = DB::table('legal_entity_types')->where('name', LegalEntity::TYPE_OUTPATIENT)->value('id');
        $outpatient->update(['legal_entity_type_id' => $typeId]);
        foreach (['web', 'ehealth'] as $guard) {
            Permission::findByName('employee:read', $guard)->legalEntityTypes()->syncWithoutDetaching([$typeId]);
        }

        $entities = ['primary' => $primary, 'outpatient' => $outpatient];
        $owners = ['primary' => $firstOwner, 'outpatient' => $secondOwner];
        $accounts = ['original' => $original, 'A' => $this->user($this->party()), 'B' => $this->user($this->party())];
        foreach (['original' => '1000000001', 'A' => '1000000002', 'B' => '1000000003'] as $name => $taxId) {
            $accounts[$name]->party->update(['tax_id' => $taxId]);
        }

        $staff = [];
        foreach ($entities as $key => $entity) {
            setPermissionsTeamId($entity->id);
            $staff[$key] = [
                'A' => $this->additionalEmployee($entity, $accounts['A'], $key === 'primary' ? 'RECEPTIONIST' : 'ADMIN'),
                'B' => $this->additionalEmployee($entity, $accounts['B'], $key === 'primary' ? 'DOCTOR' : 'RECEPTIONIST'),
            ];
        }
        $this->assertSame(LegalEntity::TYPE_PRIMARY_CARE, $primary->fresh()->type->name);
        $this->assertSame(LegalEntity::TYPE_OUTPATIENT, $outpatient->fresh()->type->name);

        return [$entities, $owners, $accounts, $staff, $details];
    }

    /**
     * Use the real account lookup, including first login via the local eHealth callback.
     *
     * @param  LegalEntity  $entity
     * @param  User  $target
     * @return void
     */
    protected function loginWithOwnerIdentity(LegalEntity $entity, User $target): void
    {
        Session::start();
        Session::put('selected_legal_entity_uuid_for_ehealth', $entity->uuid);
        Session::put('logined_guard', 'ehealth');
        Session::put('single_role_login', 'OWNER');
        $environment = $this->app->environment();
        if ($target->exists) {
            Session::put('mis_2fa', ['user_id' => $target->id, 'verified_at' => now()->toIso8601String()]);
        } else {
            // Only the local callback accepts an identity without a pre-existing MIS account.
            $this->app->instance('env', 'local');
        }

        try {
            $controller = Mockery::mock(EHealthLoginController::class)->makePartial()->shouldAllowMockingProtectedMethods();
            $controller->shouldReceive('sendEHealthTokenRequest')->once()->andReturn($this->tokenData($entity, $target));
            $response = $controller(Request::create('/ehealth/oauth', 'GET', ['code' => 'test-code']));
            $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl(), (string) session('error'));
        } finally {
            $this->app->instance('env', $environment);
        }
    }

    /**
     * Verify direct and pivot links and the complete role set for each guard after every login.
     *
     * @param  array<string, LegalEntity>  $entities
     * @param  array<string, Employee>  $owners
     * @param  array<string, array<string, Employee>>  $staff
     * @param  array<string, User>  $accounts
     * @return void
     */
    protected function assertOwnerAndStaffLinks(array $entities, array $owners, array $staff, array $accounts): void
    {
        foreach ($entities as $key => $entity) {
            setPermissionsTeamId($entity->id);
            $owner = Employee::currentOwners($entity->id)->sole();
            $this->assertTrue((bool) $owner->isActive);
            $this->assertSame($owners[$key]->id, $owner->id);
            $this->assertSame($owners[$key]->userId, $owner->userId);
            $this->assertSame($owners[$key]->partyId, $owner->partyId);
            $this->assertSame([$owner->userId], $owner->users()->get()->modelKeys());
            foreach ($accounts as $name => $account) {
                $expected = $account->id === $owner->userId ? ['OWNER', 'REORGANIZATION_OWNER'] : [];
                if (isset($staff[$key][$name])) {
                    $job = $staff[$key][$name];
                    $expected[] = $job->employeeType;
                    $this->assertDatabaseHas('employees', [
                        'id' => $job->id, 'legal_entity_id' => $entity->id, 'employee_type' => $job->employeeType,
                        'user_id' => $account->id, 'party_id' => $account->partyId, 'status' => 'APPROVED', 'is_active' => true,
                    ]);
                    $this->assertSame([$account->id], $job->users()->get()->modelKeys());
                }
                $roles = $account->fresh()->roles;
                foreach (['web', 'ehealth'] as $guard) {
                    $this->assertEqualsCanonicalizing($expected, $roles->where('guard_name', $guard)->pluck('name')->all(), "$key $name $guard");
                }
            }
        }
    }

    private function fixture(string $scenario): array
    {
        $typeId = DB::table('legal_entity_types')->where('name', LegalEntity::TYPE_PRIMARY_CARE)->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => LegalEntity::TYPE_PRIMARY_CARE]);
        $entity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'legal_entity_type_id' => $typeId,
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'is_active' => true,
        ]);
        setPermissionsTeamId($entity->id);
        $oldParty = $this->party();
        $newParty = $scenario === 'different_party' ? $this->party() : $oldParty;
        $oldUser = $this->user($oldParty);
        $newUser = $scenario === 'same_user' ? $oldUser : $this->user($newParty);
        foreach (['web', 'ehealth'] as $guard) {
            Auth::shouldUse($guard);
            $permission = Permission::findOrCreate('employee:read', $guard);
            $permission->legalEntityTypes()->syncWithoutDetaching([$typeId]);
            $role = Role::findOrCreate('OWNER', $guard);
            $role->givePermissionTo($permission);
            Role::findOrCreate('REORGANIZATION_OWNER', $guard);
            $oldUser->assignRole(['OWNER', 'REORGANIZATION_OWNER']);
            $newUser->assignRole(['OWNER', 'REORGANIZATION_OWNER']);
        }
        Auth::shouldUse('ehealth');
        $oldEmployee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'legal_entity_id' => $entity->id,
            'legal_entity_uuid' => $entity->uuid,
            'party_id' => $oldParty->id,
            'user_id' => $oldUser->id,
            'employee_type' => 'OWNER',
            'status' => 'APPROVED',
            'is_active' => true,
            'position' => 'P1',
            'start_date' => '2025-02-01',
            'inserted_at' => '2025-02-01 00:00:00',
        ]);
        $oldEmployee->users()->attach($oldUser->id);
        $details = [
            'uuid' => (string) Str::uuid(),
            'employee_type' => 'OWNER',
            'status' => 'APPROVED',
            'is_active' => true,
            'position' => 'P1',
            'start_date' => '2026-01-01',
            'party' => array_merge($newParty->only(['uuid', 'first_name', 'last_name', 'gender']), [
                'birth_date' => '1990-01-01', 'phones' => [], 'documents' => [],
            ]),
        ];

        return [$entity, $oldUser, $newUser, $oldEmployee, $details];
    }

    private function party(): Party
    {
        return Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Test', 'last_name' => 'Owner', 'birth_date' => '1990-01-01', 'gender' => 'MALE']);
    }

    private function user(Party $party): User
    {
        return User::forceCreate([
            'uuid' => (string) Str::uuid(), 'email' => 'owner-'.Str::random(12).'@example.com',
            'password' => bcrypt('password'), 'party_id' => $party->id,
            'inserted_at' => '2025-01-01 00:00:00', 'email_verified_at' => now(),
        ]);
    }

    private function mockEmployees(LegalEntity $entity, array $details, bool $failDetails = false): void
    {
        $api = Mockery::mock(EmployeeApi::class);
        $api->shouldReceive('getMany')->once()->with(['legal_entity_id' => $entity->uuid, 'status' => 'APPROVED', 'employee_type' => 'OWNER'])
            ->andReturn($this->response([['uuid' => $details['uuid']]]));
        $expectation = $api->shouldReceive('getDetails')->once()->with($details['uuid']);
        if ($failDetails) {
            $expectation->andThrow(new EHealthConnectionException('Test connection failure'));
        } else {
            $expectation->andReturn($this->response($details));
        }
        $this->instance(EmployeeApi::class, $api);
    }

    private function completeLogin(LegalEntity $entity, User $user, ?string $role = 'OWNER', ?array $scopes = null): \Illuminate\Http\RedirectResponse
    {
        Session::start();
        Session::put('selected_legal_entity_uuid_for_ehealth', $entity->uuid);
        Session::put('logined_guard', 'ehealth');
        if ($role === null) {
            Session::forget('single_role_login');
        } else {
            Session::put('single_role_login', $role);
        }
        Session::put('mis_2fa', ['user_id' => $user->id, 'verified_at' => now()->toIso8601String()]);
        $controller = Mockery::mock(EHealthLoginController::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $tokenData = $this->tokenData($entity, $user);
        if ($scopes !== null) {
            $tokenData['details']['scope'] = implode(' ', $scopes);
        }
        $controller->shouldReceive('sendEHealthTokenRequest')->once()->andReturn($tokenData);
        $controller->shouldReceive('findOrCreateUser')->once()->andReturn($user);

        return $controller(Request::create('/ehealth/oauth', 'GET', ['code' => 'test-code']));
    }

    private function tokenData(LegalEntity $entity, User $user): array
    {
        return [
            'value' => 'test-access-token', 'user_id' => $user->uuid, 'expires_at' => now()->addHour()->timestamp,
            'details' => ['client_id' => $entity->uuid, 'refresh_token' => 'test-refresh-token', 'scope' => 'employee:read'],
        ];
    }

    private function response(array $data): EHealthResponse
    {
        return new EHealthResponse(new PsrResponse(200), fn () => $data);
    }
}
