<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\EHealth\Services\TokenStorage;
use App\Classes\eHealth\Api\Auth as AuthApi;
use App\Classes\eHealth\EHealthResponse;
use App\Events\EHealthUserLogin;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Http\Controllers\Auth\EHealthLoginController;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\LoginDev;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\Permission;
use App\Models\Relations\Party;
use App\Models\Role;
use App\Models\User;
use App\Repositories\PartyRepository;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use Tests\TestCase;

class CombinedRolesLoginTest extends TestCase
{
    use DatabaseTransactions;

    private const array ROLE_SCOPES = [
        'OWNER' => 'connection:write',
        'ASSISTANT' => 'encounter:write',
        'RECEPTIONIST' => 'person_request:write',
        'REORGANIZATION_OWNER' => 'client:read',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'permission.cache.store' => 'array']);
        Http::preventStrayRequests();
    }

    #[DataProvider('initialRoleAssignments')]
    public function test_combined_roles_are_assigned_to_both_guards_without_duplicates(array $initial): void
    {
        [$entity, $party, $user, $employees] = $this->fixture($initial);
        $this->actingAs($user, 'ehealth');
        session()->forget('single_role_login');

        new PartyRepository()->syncUserEmployeesAndRoles($party, $entity);
        new PartyRepository()->syncUserEmployeesAndRoles($party, $entity);

        $this->assertAllRoleRows($entity, $user);
        foreach ($employees as $employee) {
            $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
        }
        $this->assertSame('ehealth', Auth::getDefaultDriver());
    }

    public static function initialRoleAssignments(): array
    {
        $all = array_keys(self::ROLE_SCOPES);

        return [
            'no roles yet' => [[]],
            'all roles already assigned' => [['web' => $all, 'ehealth' => $all]],
            'only web roles exist' => [['web' => $all]],
            'only eHealth roles exist' => [['ehealth' => $all]],
            'eHealth is missing ASSISTANT' => [['web' => $all, 'ehealth' => ['OWNER', 'RECEPTIONIST', 'REORGANIZATION_OWNER']]],
        ];
    }

    #[DataProvider('grantedScopes')]
    public function test_oauth_callback_keeps_all_combined_roles_and_their_granted_scopes(array $scopes, array $activeRoles): void
    {
        $all = array_keys(self::ROLE_SCOPES);
        [$entity, $party, $user] = $this->fixture(['web' => $all, 'ehealth' => $all]);
        config(['ehealth.api.callback_prod' => true, 'ehealth.api.domain' => 'https://ehealth.example.test']);
        Event::forget(EHealthUserLogin::class);
        Event::listen(EHealthUserLogin::class, fn () => new PartyRepository()->syncUserEmployeesAndRoles($party, $entity));
        Session::start();
        Session::put(config('ehealth.api.auth_ehealth'), $user->id);
        Session::put('selected_legal_entity_uuid_for_ehealth', $entity->uuid);
        Session::put('logined_guard', 'ehealth');
        Session::put('mis_2fa', ['user_id' => $user->id, 'verified_at' => now()->toIso8601String()]);
        Http::fake(['*' => Http::response(['data' => [
            'value' => 'test-token', 'user_id' => $user->uuid, 'expires_at' => now()->addHour()->timestamp,
            'details' => ['client_id' => $entity->uuid, 'refresh_token' => 'test-refresh', 'scope' => implode(' ', $scopes)],
        ]])]);

        $response = new EHealthLoginController()(Request::create('/ehealth/oauth', 'GET', ['code' => 'test-code']));

        $this->assertSame(route('dashboard', [$entity]), $response->getTargetUrl());
        $this->assertAuthenticatedAs($user, 'ehealth');
        $this->assertAllRoleRows($entity, $user);
        $this->assertEqualsCanonicalizing($activeRoles, $user->fresh()->allowedRoles->all());
        $this->assertEqualsCanonicalizing($scopes, app(TokenStorage::class)->getTokenScopes());
        Http::assertSent(function (HttpRequest $request) {
            $requested = explode(' ', $request['token']['scope']);

            return count($requested) === count(self::ROLE_SCOPES) && array_diff($requested, array_values(self::ROLE_SCOPES)) === [];
        });
        $this->assertFalse(session()->has('single_role_login'));
    }

    public static function grantedScopes(): array
    {
        return [
            'all role scopes granted' => [array_values(self::ROLE_SCOPES), array_keys(self::ROLE_SCOPES)],
            'only assistant scope granted' => [['encounter:write'], ['ASSISTANT']],
        ];
    }

    /**
     * A newly assigned HR role supplies scopes for the next login only.
     *
     * @return void
     */
    public function test_employee_and_party_access_wait_for_hr_scopes_in_the_current_session(): void
    {
        [$entity, $party, $user] = $this->fixture(['ehealth' => ['RECEPTIONIST']]);
        $this->instance('legalEntity', $entity);
        $this->setEmployeeRoleScopes($entity);
        $this->actingAs($user, 'ehealth');
        $this->withSession([config('ehealth.api.oauth.bearer_token') => 'test-token']);
        $storage = app(TokenStorage::class);
        $user->syncPermissions(self::ROLE_SCOPES['RECEPTIONIST']);
        $storage->storeScopesFromUserPermissions($user);
        $this->assertFalse($user->can('create', EmployeeRequest::class));
        // The fixture also links an approved OWNER position without assigning its role.
        $this->assertFalse($user->can('viewVerification', $party));

        $user->assignRole('HR');
        $user = $user->fresh();
        $this->assertTrue($user->hasRole('HR', 'ehealth'));
        $this->assertFalse($user->hasDirectPermission('employee_request:write'));
        $nextScopes = explode(' ', $user->getScopes());
        $this->assertContains('employee_request:write', $nextScopes);
        $this->assertNotContains('employee_request:write', $storage->getTokenScopes());

        foreach ([null, 'RECEPTIONIST'] as $loginRole) {
            Session::put('single_role_login', $loginRole);
            $this->assertFalse($user->can('employee_request:write'));
            $this->assertFalse($user->hasElevatedEmployeeRole());
            $this->assertFalse($user->can('create', EmployeeRequest::class));
            $this->assertFalse($user->can('viewAnyVerification', Party::class));
            $this->assertFalse($user->can('viewVerification', $party));
            $this->assertFalse($user->can('updateVerification', $party));
        }

        Session::forget('single_role_login');
        $user->syncPermissions($nextScopes);
        $this->assertTrue($user->hasDirectPermission('employee_request:write'));
        $this->assertFalse($user->hasAllowedRole('HR'));
        $this->assertFalse($user->can('create', EmployeeRequest::class));

        $storage->storeScopesFromUserPermissions($user);
        $this->assertTrue($user->hasAllowedRole('HR'));
        $this->assertTrue($user->can('employee_request:write'));
        $this->assertTrue($user->can('create', EmployeeRequest::class));
        $this->assertTrue($user->can('viewVerification', $party));
        $this->assertTrue($user->can('updateVerification', $party));

        $storage->storeScopes([]);
        $this->assertFalse($user->can('employee_request:write'));
        $this->assertFalse($user->hasElevatedEmployeeRole());
        $this->assertFalse($user->can('viewVerification', $party));
    }

    /**
     * ADMIN can edit employees locally even without the extra employee:write scope of HR.
     *
     * @return void
     */
    public function test_admin_keeps_local_edit_access_without_inheriting_hr_permissions(): void
    {
        [$entity, , $user, $employees] = $this->fixture([]);
        $this->instance('legalEntity', $entity);
        $this->setEmployeeRoleScopes($entity);
        // A smaller web role must not satisfy the eHealth HR permission check.
        $webScope = Permission::findOrCreate('employee_request:write', 'web');
        $webScope->legalEntityTypes()->syncWithoutDetaching([$entity->legalEntityTypeId]);
        Role::findOrCreate('HR', 'web')->syncPermissions([$webScope]);
        $this->actingAs($user, 'ehealth');
        $this->withSession([config('ehealth.api.oauth.bearer_token') => 'test-token']);
        $user->assignRole('ADMIN');
        $user->syncPermissions('employee_request:write');
        app(TokenStorage::class)->storeScopesFromUserPermissions($user);
        $user->assignRole('HR');

        $this->assertTrue($user->hasAllowedRole('ADMIN'));
        $this->assertFalse($user->hasAllowedRole('HR'));
        $this->assertFalse($user->can('employee:write'));
        $this->assertTrue($user->can('update', $employees[1]));
        Session::put('single_role_login', 'ADMIN');
        $this->assertTrue($user->can('update', $employees[1]));
    }

    /**
     * Cached role coverage follows changes on the same model outside an eHealth session.
     *
     * @return void
     */
    public function test_allowed_roles_follow_permission_and_role_changes_on_the_same_user(): void
    {
        [$entity, , $user] = $this->fixture([]);
        $this->setEmployeeRoleScopes($entity);
        $user->assignRole('HR');
        $this->assertFalse($user->hasAllowedRole('HR'));
        $user->syncPermissions('employee_request:write', 'employee:write');
        $this->assertTrue($user->hasAllowedRole('HR'));
        $this->assertFalse($user->hasAllowedRole('ADMIN'));
        $user->assignRole('ADMIN');
        $this->assertTrue($user->hasAllowedRole('ADMIN'));
        $user->syncPermissions([]);
        $this->assertFalse($user->hasAllowedRole('HR'));
        $this->assertTrue($user->hasElevatedEmployeeRole());

        $this->actingAs(User::factory()->create(), 'ehealth');
        $this->withSession([config('ehealth.api.oauth.bearer_token') => 'other-user-token']);
        $this->assertTrue($user->can('employee:write'));
        $this->assertTrue($user->hasElevatedEmployeeRole());
    }

    /**
     * Set up the shared request scope and the additional write scope granted by HR.
     *
     * @param  LegalEntity  $entity
     * @return void
     */
    protected function setEmployeeRoleScopes(LegalEntity $entity): void
    {
        $requestWrite = Permission::findOrCreate('employee_request:write', 'ehealth');
        $employeeWrite = Permission::findOrCreate('employee:write', 'ehealth');
        foreach ([$requestWrite, $employeeWrite] as $permission) {
            $permission->legalEntityTypes()->syncWithoutDetaching([$entity->legalEntityTypeId]);
        }
        Role::findOrCreate('HR', 'ehealth')->syncPermissions([$requestWrite, $employeeWrite]);
        Role::findOrCreate('ADMIN', 'ehealth')->syncPermissions([$requestWrite]);
    }

    /**
     * Development login calls eHealth directly and must display a localized denial itself.
     *
     * @param  bool  $duringTokenExchange
     * @return void
     */
    #[TestWith([false], 'authorization')]
    #[TestWith([true], 'token exchange')]
    public function test_dev_login_shows_the_role_denial_on_its_own_form(bool $duringTokenExchange): void
    {
        $this->app['env'] = 'local';
        $this->withoutVite();
        Route::get('/dev/login', LoginDev::class)->name('dev.login');
        Route::getRoutes()->refreshNameLookups();
        config(['ehealth.api.callback_prod' => true, 'ehealth.api.domain' => 'https://ehealth.example.test']);
        [$entity, , $user] = $this->fixture([]);
        $api = Mockery::mock(AuthApi::class);
        $api->shouldReceive('login')->once()->andReturn($this->response(['user_id' => $user->uuid, 'value' => 'app-token']));
        $authorization = $api->shouldReceive('authorize')->once()->with('app-token', 'encounter:write', $entity->uuid);
        $denied = ['error' => ['message' => 'access_denied']];
        if ($duringTokenExchange) {
            $authorization->andReturn($this->response(['value' => 'test-code', 'details' => ['client_id' => $entity->uuid]]));
            Http::fake(['ehealth.example.test/oauth/tokens' => Http::response($denied, 403)]);
        } else {
            $authorization->andThrow(new EHealthResponseException(new HttpResponse(
                new PsrResponse(403, [], json_encode($denied, JSON_THROW_ON_ERROR))
            )));
        }
        $this->instance(AuthApi::class, $api);

        $form = Livewire::test(LoginDev::class)
            ->set('email', $user->email)->set('password', 'password')->set('legalEntityUuid', $entity->uuid)
            ->set('isSingleRoleAuth', true)->set('role', 'ASSISTANT')->call('login')->assertHasNoErrors();
        Redirect::clearResolvedInstance('redirect');
        if ($duringTokenExchange) {
            $form->assertRedirect(route('ehealth.oauth.callback', ['code' => 'test-code']));
            $this->get($form->effects['redirect'])->assertRedirect(route('dev.login'));
        } else {
            $form->assertRedirect(route('dev.login'));
        }

        $this->assertGuest('ehealth');
        $this->assertFalse(session()->has('single_role_login'));
        $this->get(route('dev.login'))->assertOk()->assertSeeText(__('auth.login.error.access_denied'))
            ->assertDontSeeText('API Exception')->assertDontSeeText('access_denied');
    }

    #[DataProvider('loginForms')]
    public function test_combined_login_clears_a_previously_selected_single_role(string $form): void
    {
        $all = array_keys(self::ROLE_SCOPES);
        [$entity, $party, $user] = $this->fixture(['web' => $all, 'ehealth' => $all]);
        Session::put('single_role_login', 'OWNER');
        if ($form === 'standard') {
            $component = new Login();
            $component->legalEntityUuid = $entity->uuid;
            $url = new ReflectionMethod(Login::class, 'buildEHealthLoginUrl')->invoke($component, $user);
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            $this->assertEqualsCanonicalizing(array_values(self::ROLE_SCOPES), explode(' ', $query['scope']));
        } else {
            $api = Mockery::mock(AuthApi::class);
            $api->shouldReceive('login')->once()->with($user->email, 'password')->andReturn($this->response(['user_id' => $user->uuid, 'value' => 'app-token']));
            $api->shouldReceive('authorize')->once()->withArgs(
                fn ($token, $scopes, $uuid) =>
                $token === 'app-token' && $uuid === $entity->uuid
                && count(explode(' ', $scopes)) === count(self::ROLE_SCOPES)
                && array_diff(array_values(self::ROLE_SCOPES), explode(' ', $scopes)) === []
            )->andReturn($this->response(['value' => 'test-code', 'details' => ['client_id' => $entity->uuid]]));
            $this->instance(AuthApi::class, $api);
            $component = Mockery::mock(LoginDev::class)->makePartial()->shouldAllowMockingProtectedMethods();
            $component->legalEntityUuid = $entity->uuid;
            $component->email = $user->email;
            $component->shouldReceive('validate')->once()->andReturn(['email' => $user->email, 'password' => 'password', 'legalEntityUuid' => $entity->uuid]);
            $component->shouldReceive('ensureIsNotRateLimited')->once()->andReturnTrue();
            $component->login();
        }

        $this->assertFalse(session()->has('single_role_login'));
    }

    public static function loginForms(): array
    {
        return [['standard'], ['dev']];
    }

    #[DataProvider('excludedRolePermissionGuards')]
    public function test_combined_login_excludes_scopes_granted_only_by_an_excluded_guard_role(string $permissionGuard): void
    {
        [$entity, , $user] = $this->fixture(['ehealth' => ['ASSISTANT']]);
        $excludedRole = Role::create(['name' => 'LEGACY_API_'.Str::random(12), 'guard_name' => 'api']);
        $permission = Permission::findOrCreate(self::ROLE_SCOPES['OWNER'], $permissionGuard);
        $permission->legalEntityTypes()->syncWithoutDetaching([$entity->legalEntityTypeId]);

        // Historical migrations wrote these links directly without validating matching guards.
        DB::table('role_has_permissions')->insert([
            'role_id' => $excludedRole->id, 'permission_id' => $permission->id,
        ]);
        DB::table('model_has_roles')->insert([
            'role_id' => $excludedRole->id, 'model_id' => $user->id,
            'model_type' => $user->getMorphClass(), 'legal_entity_id' => $entity->id,
        ]);

        $this->assertSame(self::ROLE_SCOPES['ASSISTANT'], $user->fresh()->getScopes());
        $component = new Login();
        $component->legalEntityUuid = $entity->uuid;
        $this->assertTrue(new ReflectionMethod(Login::class, 'userHasRolesForLegalEntity')->invoke($component, $user));
        $url = new ReflectionMethod(Login::class, 'buildEHealthLoginUrl')->invoke($component, $user);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame(self::ROLE_SCOPES['ASSISTANT'], $query['scope']);
    }

    public static function excludedRolePermissionGuards(): array
    {
        return [
            'API role with a web permission' => ['web'],
            'API role with an eHealth permission' => ['ehealth'],
            'API role with an API permission' => ['api'],
        ];
    }

    public function test_single_owner_login_does_not_grant_the_alias_to_an_ineligible_party_user(): void
    {
        [$entity, $party, $user] = $this->fixture([]);
        $otherUser = User::forceCreate([
            'uuid' => (string) Str::uuid(), 'email' => 'assistant-'.Str::random(12).'@example.com',
            'password' => bcrypt('password'), 'party_id' => $party->id,
            'inserted_at' => '2025-04-01 00:00:00', 'email_verified_at' => now(),
        ]);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'employee_type' => 'ASSISTANT',
            'legal_entity_id' => $entity->id, 'legal_entity_uuid' => $entity->uuid,
            'party_id' => $party->id, 'user_id' => $otherUser->id,
            'status' => 'APPROVED', 'is_active' => true, 'position' => 'P1',
            'start_date' => '2025-05-01', 'inserted_at' => '2025-05-01 00:00:00',
        ]);
        $employee->users()->attach($otherUser->id);
        $this->actingAs($user, 'ehealth');
        session()->put('single_role_login', 'OWNER');

        new PartyRepository()->syncUserEmployeesAndRoles($party, $entity);

        $this->assertAllRoleRows($entity, $user);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($otherUser->fresh()->hasRole('ASSISTANT', $guard));
            $this->assertFalse($otherUser->fresh()->hasRole('OWNER', $guard));
            $this->assertFalse($otherUser->fresh()->hasRole('REORGANIZATION_OWNER', $guard));
        }
    }

    public function test_combined_role_sync_preserves_roles_and_employees_in_another_legal_entity(): void
    {
        [$entity, $party, $user] = $this->fixture([]);
        $otherEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $entity->legal_entity_type_id,
            'status' => 'ACTIVE', 'sync_status' => 'COMPLETED', 'is_active' => true,
        ]);
        $employee = Employee::create([
            'uuid' => (string) Str::uuid(), 'employee_type' => 'HR',
            'legal_entity_id' => $otherEntity->id, 'legal_entity_uuid' => $otherEntity->uuid,
            'party_id' => $party->id, 'user_id' => $user->id,
            'status' => 'APPROVED', 'is_active' => true, 'position' => 'P1',
            'start_date' => '2025-02-01', 'inserted_at' => '2025-02-01 00:00:00',
        ]);
        $employee->users()->attach($user->id);
        setPermissionsTeamId($otherEntity->id);
        foreach (['web', 'ehealth'] as $guard) {
            Auth::shouldUse($guard);
            Role::findOrCreate('HR', $guard);
            $user->assignRole('HR');
        }
        setPermissionsTeamId($entity->id);
        $this->actingAs($user, 'ehealth');

        new PartyRepository()->syncUserEmployeesAndRoles($party, $entity);

        $this->assertAllRoleRows($entity, $user);
        $this->assertDatabaseHas('employee_users', ['employee_id' => $employee->id, 'user_id' => $user->id]);
        setPermissionsTeamId($otherEntity->id);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertTrue($user->fresh()->hasRole('HR', $guard));
            $this->assertFalse($user->fresh()->hasRole('OWNER', $guard));
        }
    }

    private function fixture(array $initial): array
    {
        $typeId = DB::table('legal_entity_types')->where('name', LegalEntity::TYPE_PRIMARY_CARE)->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => LegalEntity::TYPE_PRIMARY_CARE]);
        $entity = LegalEntity::create([
            'uuid' => (string) Str::uuid(), 'legal_entity_type_id' => $typeId,
            'status' => 'ACTIVE', 'sync_status' => 'COMPLETED', 'is_active' => true,
        ]);
        setPermissionsTeamId($entity->id);
        $party = Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Test', 'last_name' => 'Combined', 'birth_date' => '1990-01-01', 'gender' => 'MALE']);
        $user = User::forceCreate([
            'uuid' => (string) Str::uuid(), 'email' => 'combined-'.Str::random(12).'@example.com',
            'password' => bcrypt('password'), 'party_id' => $party->id,
            'inserted_at' => '2025-01-01 00:00:00', 'email_verified_at' => now(),
        ]);
        foreach (['web', 'ehealth'] as $guard) {
            Auth::shouldUse($guard);
            foreach (self::ROLE_SCOPES as $roleName => $scope) {
                $permission = Permission::findOrCreate($scope, $guard);
                $permission->legalEntityTypes()->syncWithoutDetaching([$typeId]);
                Role::findOrCreate($roleName, $guard)->syncPermissions([$permission]);
            }
            if (!empty($initial[$guard])) {
                $user->assignRole($initial[$guard]);
            }
        }
        $employees = [];
        foreach (['OWNER', 'ASSISTANT', 'RECEPTIONIST'] as $type) {
            $employee = Employee::create([
                'uuid' => (string) Str::uuid(), 'employee_type' => $type,
                'legal_entity_id' => $entity->id, 'legal_entity_uuid' => $entity->uuid,
                'party_id' => $party->id, 'user_id' => $user->id,
                'status' => 'APPROVED', 'is_active' => true, 'position' => 'P1',
                'start_date' => '2025-02-01', 'inserted_at' => '2025-02-01 00:00:00',
            ]);
            $employee->users()->attach($user->id);
            $employees[] = $employee;
        }
        Auth::shouldUse('ehealth');

        return [$entity, $party, $user, $employees];
    }

    private function assertAllRoleRows(LegalEntity $entity, User $user): void
    {
        $rows = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', $user->getMorphClass())
            ->where('model_has_roles.model_id', $user->id)
            ->where('model_has_roles.legal_entity_id', $entity->id)
            ->get(['roles.name', 'roles.guard_name']);
        $this->assertCount(8, $rows);
        foreach (['web', 'ehealth'] as $guard) {
            $this->assertEqualsCanonicalizing(array_keys(self::ROLE_SCOPES), $rows->where('guard_name', $guard)->pluck('name')->all());
        }
    }

    private function response(array $data): EHealthResponse
    {
        return new EHealthResponse(new PsrResponse(200), fn () => $data);
    }
}
