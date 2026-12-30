<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\EHealth\Services\TokenStorage;
use App\Auth\SessionBinder;
use App\Classes\eHealth\Api\Auth as AuthApi;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Middleware\CheckSessionToken;
use App\Enums\User\LogoutReason;
use App\Events\LegalEntityCreate;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Http\Controllers\Auth\EHealthLoginController;
use App\Http\Middleware\EnsureSingleSession;
use App\Livewire\Actions\Logout;
use App\Livewire\Auth\VerifyPersonality;
use App\Livewire\LegalEntity\CreateLegalEntity;
use App\Livewire\LegalEntity\Forms\LegalEntitiesForms;
use App\Livewire\LegalEntity\LegalEntity as LegalEntityComponent;
use App\Models\LegalEntity;
use App\Models\Role;
use App\Models\User;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Passport\ApiTokenCookieFactory;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

class SessionTerminationTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['session.driver' => 'database']);
        Http::preventStrayRequests();
    }

    /**
     * @param  string  $guard
     * @param  string  $defaultGuard
     * @param  string  $remoteResult
     * @return void
     */
    #[DataProvider('terminationScenarios')]
    public function test_only_the_logout_response_clears_site_data(
        string $guard,
        string $defaultGuard,
        string $remoteResult,
    ): void {
        [$user, , $sessionId] = $this->signIn($guard, $defaultGuard);
        $this->expectRemoteLogout($guard, $remoteResult);
        $cookie = config('session.cookie');

        $this->withCookies([
            $cookie => $sessionId,
            $cookie . '_binding' => session('session_binding.token'),
        ])->post(route('logout'))
            ->assertRedirect(route('mis.login'))
            ->assertHeader('Clear-Site-Data', '"cache", "cookies", "storage"')
            ->assertSessionMissing('error');

        $this->assertNull($user->fresh()->sessionId);
        $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);

        Auth::forgetGuards();
        $this->defaultCookies = [];
        $this->get(route('mis.login'))
            ->assertOk()
            ->assertHeaderMissing('Clear-Site-Data');
    }

    /**
     * @return void
     */
    public function test_forced_logout_shows_the_reason_without_the_old_cookies(): void
    {
        [, , $sessionId] = $this->signIn('web', 'web');

        // Without the binding cookie, EnsureSingleSession signs out before reaching the controller.
        $response = $this->withCookie(config('session.cookie'), $sessionId)
            ->get(route('dashboard.index'))
            ->assertRedirectContains(route('mis.login') . '?')
            ->assertSessionMissing('error')
            ->assertHeader('Clear-Site-Data', '"cache", "cookies", "storage"');

        Auth::forgetGuards();
        $this->defaultCookies = [];
        Session::flush();
        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertHeaderMissing('Clear-Site-Data')
            ->assertSee(__('auth.session_terminated'))
            ->assertSessionMissing('error');

        $this->get(route('mis.login'))->assertOk()->assertDontSee(__('auth.session_terminated'));
    }

    /**
     * @return void
     */
    public function test_livewire_logout_clears_data_on_the_final_json_response(): void
    {
        $snapshot = Livewire::test(VerifyPersonality::class)->snapshot;
        [$user, , $sessionId] = $this->signIn('ehealth', 'web');
        $this->expectRemoteLogout('ehealth', 'success');
        $cookie = config('session.cookie');

        $this->withCredentials()->withCookies([
            $cookie => $sessionId,
            $cookie . '_binding' => session('session_binding.token'),
        ])->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'updates' => [],
                'calls' => [['method' => 'cancel', 'params' => [], 'path' => '']],
            ]],
        ], ['X-Livewire' => 'true'])
            ->assertOk()
            ->assertJsonPath('components.0.effects.redirect', route('mis.login'))
            ->assertHeader('Clear-Site-Data', '"cache", "cookies", "storage"');

        $this->assertNull($user->fresh()->sessionId);
    }

    /**
     * @return void
     */
    public function test_livewire_timeout_notice_survives_the_background_redirect_and_browser_navigation(): void
    {
        [, , $sessionId] = $this->signIn('web', 'web');
        Session::put('last_activity', now()->subMinutes(61)->timestamp);
        Session::save();
        $cookie = config('session.cookie');

        $response = $this->withCredentials()->withCookies([
            $cookie => $sessionId,
            $cookie . '_binding' => session('session_binding.token'),
        ])->postJson(Livewire::getUpdateUri(), ['components' => []], ['X-Livewire' => 'true'])
            ->assertRedirectContains(route('mis.login') . '?')
            ->assertHeader('Clear-Site-Data', '"cache", "cookies", "storage"');

        $login = $response->headers->get('Location');
        Auth::forgetGuards();
        $this->defaultCookies = [];
        Session::flush();

        // The fetch follows the redirect before Livewire navigates to the same URL.
        $this->get($login, ['X-Livewire' => 'true'])->assertOk()->assertSee(__('auth.session_expired'));
        $this->get($login)->assertOk()->assertSee(__('auth.session_expired'))->assertHeaderMissing('Clear-Site-Data');
        $this->assertGuest('web');
    }

    public function test_expired_frontend_api_session_clears_site_data_and_keeps_the_json_error(): void
    {
        [$user, , $sessionId] = $this->signIn('web', 'web');
        Session::put('last_activity', now()->subMinutes(61)->timestamp);
        Session::save();
        $cookie = config('session.cookie');
        $apiCookie = app(ApiTokenCookieFactory::class)->make($user->id, session()->token());

        $this->withCredentials()->withCookies([
            $cookie => $sessionId,
            $cookie . '_binding' => session('session_binding.token'),
            $apiCookie->getName() => $apiCookie->getValue(),
        ])->getJson(route('api.current-user'), ['X-CSRF-TOKEN' => session()->token()])
            ->assertUnauthorized()
            ->assertJsonPath('message', __('auth.session_expired'))
            ->assertHeader('Clear-Site-Data', '"cache", "cookies", "storage"');
    }

    public function test_unauthenticated_api_request_does_not_clear_site_data(): void
    {
        $this->getJson(route('api.current-user'))
            ->assertUnauthorized()
            ->assertHeaderMissing('Clear-Site-Data');
    }

    /**
     * @param  bool  $missing
     * @param  string  $error
     * @return void
     */
    #[DataProvider('tokenFailures')]
    public function test_ehealth_token_failure_clears_site_data(bool $missing, string $error): void
    {
        [$user, , $sessionId] = $this->signIn('ehealth', 'web');
        if ($missing) {
            app(TokenStorage::class)->clear();
        } else {
            // Refresh is due, but there is no legal entity for which to renew the token.
            Session::put('auth_token_expires_at', now()->addMinute()->timestamp);
            Session::put('ehealth_legal_entity_uuid', (string) Str::uuid());
            Session::save();
        }

        $cookie = config('session.cookie');
        $response = $this->withCookies([
            $cookie => $sessionId,
            $cookie . '_binding' => session('session_binding.token'),
        ])->get(route('party.verify'))
            ->assertRedirectContains(route('mis.login') . '?')
            ->assertSessionMissing('error')
            ->assertHeader('Clear-Site-Data', '"cache", "cookies", "storage"');

        $this->assertNull($user->fresh()->sessionId);
        Auth::forgetGuards();
        $this->defaultCookies = [];
        $this->get($response->headers->get('Location'))->assertOk()->assertSee(__($error));
        Http::assertNothingSent();
    }

    public static function tokenFailures(): array
    {
        return [
            'missing token' => [true, 'auth.login.error.legal_entity.invalid_session'],
            'failed token refresh' => [false, 'auth.session_refresh_failed'],
        ];
    }

    /**
     * @return void
     */
    public function test_success_notice_expires_after_two_minutes_without_restoring_the_session(): void
    {
        $this->freezeSecond();
        $this->signIn('web', 'web');
        $response = new Logout()(reason: LogoutReason::EMPLOYEE_DISMISSED);
        Session::flush();
        Auth::forgetGuards();

        $this->travel(119)->seconds();
        $this->get($response->getTargetUrl())->assertOk()->assertSee(__('employees.dismissalSuccess'));
        $this->travel(2)->seconds();
        $this->get($response->getTargetUrl())
            ->assertOk()
            ->assertDontSee(__('employees.dismissalSuccess'))
            ->assertSessionMissing('success')
            ->assertHeaderMissing('Clear-Site-Data');
        $this->assertGuest('web');
    }

    public function test_client_input_cannot_trigger_cleanup_on_an_ordinary_redirect(): void
    {
        $this->get(route('login', ['clear_site_data' => 1]), ['X-Clear-Site-Data-Flag' => 'true'])
            ->assertRedirect(route('mis.login'))
            ->assertHeaderMissing('Clear-Site-Data');
    }

    /**
     * @param  string  $guard
     * @param  string  $defaultGuard
     * @param  string  $remoteResult
     * @return void
     */
    #[DataProvider('terminationScenarios')]
    public function test_inactivity_timeout_ends_the_bound_session(string $guard, string $defaultGuard, string $remoteResult): void
    {
        $this->freezeSecond();
        [$user, $request, $sessionId] = $this->signIn($guard, $defaultGuard);
        $this->expectRemoteLogout($guard, $remoteResult);
        Session::put('last_activity', now()->subMinutes(61)->timestamp);

        $response = new EnsureSingleSession(new SessionBinder())->handle(
            $request,
            fn ($request) => new CheckSessionToken(app(TokenStorage::class))->handle(
                $request,
                fn () => $this->fail('An expired session reached the protected action.')
            )
        );

        $this->assertSame(
            URL::temporarySignedRoute('mis.login', now()->addMinutes(2), ['reason' => 'session_expired']),
            $response->getTargetUrl()
        );
        $this->assertFalse(session()->has('error'));
        $this->assertSessionEnded($user, $sessionId, invalidated: false);
    }

    /**
     * @param  string  $guard
     * @param  string  $defaultGuard
     * @param  string  $remoteResult
     * @return void
     */
    #[DataProvider('terminationScenarios')]
    public function test_normal_logout_ends_the_bound_session(string $guard, string $defaultGuard, string $remoteResult): void
    {
        [$user, $request, $sessionId] = $this->signIn($guard, $defaultGuard);
        $this->expectRemoteLogout($guard, $remoteResult);
        $csrfToken = session()->token();

        $response = new Logout()();

        $this->assertSame(route('mis.login'), $response->getTargetUrl());
        $this->assertNotSame($sessionId, Session::getId());
        $this->assertNotSame($csrfToken, session()->token());
        $this->assertFalse(session()->has('error'));
        $this->assertSessionEnded($user, $sessionId);
    }

    public static function terminationScenarios(): array
    {
        return [
            'web without an eHealth token' => ['web', 'web', 'none'],
            'eHealth with its default guard' => ['ehealth', 'ehealth', 'success'],
            'eHealth on a request whose default guard is web' => ['ehealth', 'web', 'success'],
            'eHealth logout returns 401' => ['ehealth', 'web', 'unauthorized'],
            'eHealth logout loses its connection' => ['ehealth', 'web', 'connection'],
        ];
    }

    public function test_an_active_web_session_without_an_ehealth_token_continues(): void
    {
        [$user, $request, $sessionId] = $this->signIn('web', 'web');
        $this->expectRemoteLogout('web', 'none');
        Session::put('last_activity', now()->subMinutes(59)->timestamp);

        $response = new CheckSessionToken(app(TokenStorage::class))->handle($request, fn () => response('active'));

        $this->assertSame('active', $response->getContent());
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame($sessionId, $user->fresh()->sessionId);
        $this->assertFalse(session()->has('error'));
    }

    /**
     * Registration logs out the existing owner without sending new credentials.
     *
     * @return void
     */
    public function test_successful_legal_entity_creation_logs_out_the_web_user(): void
    {
        [$user, $request, $sessionId] = $this->signIn('web', 'web');
        $this->expectRemoteLogout('web', 'none');
        Event::fake([LegalEntityCreate::class]);
        $typeId = DB::table('legal_entity_types')->where('name', LegalEntity::TYPE_PRIMARY_CARE)->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => LegalEntity::TYPE_PRIMARY_CARE]);
        $entity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'legal_entity_type_id' => $typeId,
            'status' => 'NEW',
            'is_active' => false,
        ]);
        setPermissionsTeamId($entity->id);
        foreach (['web', 'ehealth'] as $guard) {
            foreach (['OWNER', 'REORGANIZATION_OWNER'] as $role) {
                Role::findOrCreate($role, $guard);
            }
        }

        // Isolate the final creation step from signing and upstream API data mapping.
        // Keep the real createUser(), guard switching, success handler and Logout action.
        $component = Mockery::mock(CreateLegalEntity::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $component->legalEntityForm = new LegalEntitiesForms($component, 'legalEntityForm');
        $component->legalEntityForm->owner = ['email' => $user->email];
        foreach (['legalEntity' => $entity, 'entityCacheKey' => 'test.entity', 'ownerCacheKey' => 'test.owner', 'stepCacheKey' => 'test.steps'] as $property => $value) {
            new ReflectionProperty(LegalEntityComponent::class, $property)->setValue($component, $value);
        }
        $component->shouldReceive('createNewLegalEntity')->once()->andReturn($entity);
        $component->shouldReceive('createEmployeeRequest')->once()->with($entity, [], 'request-uuid')->andReturnNull();

        $response = new ReflectionMethod(LegalEntityComponent::class, 'handleSuccessResponse')->invoke(
            $component,
            ['urgent' => ['employee_request_id' => 'request-uuid']]
        );

        $this->assertFalse(session()->has('success'));
        $this->assertFalse(session()->has('error'));
        $this->assertSame('web', Auth::getDefaultDriver());
        $this->assertDatabaseHas('legal_entities', ['id' => $entity->id]);
        Event::assertNotDispatched(LegalEntityCreate::class);
        $this->assertSessionEnded($user, $sessionId);
        $this->get($response->getTargetUrl())->assertOk()->assertSee(__('forms.le_create_successfully'));
    }

    #[DataProvider('loginGuards')]
    public function test_failed_oauth_login_releases_a_real_bound_user(string $guard): void
    {
        [$user, $request, $sessionId] = $this->signIn($guard, $guard);
        Http::fake(['*' => Http::response(['data' => []])]);

        $response = new ReflectionMethod(EHealthLoginController::class, 'breakAuth')->invoke(
            new EHealthLoginController(),
            'Original login error'
        );

        $this->assertSame(route('login'), $response->getTargetUrl());
        $this->assertSame('Original login error', session('error'));
        if ($guard === 'web') {
            Http::assertNothingSent();
        }
        $this->assertSessionEnded($user, $sessionId);
    }

    public static function loginGuards(): array
    {
        return [['web'], ['ehealth']];
    }

    private function signIn(string $guard, string $defaultGuard): array
    {
        $user = User::forceCreate([
            'uuid' => (string) Str::uuid(),
            'email' => 'session-'.Str::random(12).'@example.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        Session::start();
        if ($guard === 'ehealth') {
            app(TokenStorage::class)->store([
                'value' => 'test-access-token',
                'expires_at' => now()->addHour()->timestamp,
                'details' => ['refresh_token' => 'test-refresh-token'],
            ]);
        }
        Auth::guard($guard)->login($user);
        new SessionBinder()->bind($user);
        Session::put('single_role_login', 'OWNER');
        Session::save();
        Auth::shouldUse($defaultGuard);
        $request = Request::create('/livewire/update', 'POST', cookies: [
            config('session.cookie').'_binding' => session('session_binding.token'),
        ]);
        $request->setLaravelSession(app('session.store'));
        $this->app->instance('request', $request);

        return [$user, $request, Session::getId()];
    }

    private function expectRemoteLogout(string $guard, string $result): void
    {
        $api = Mockery::mock(AuthApi::class);
        if ($guard === 'web') {
            $api->shouldNotReceive('logout');
        } else {
            $expectation = $api->shouldReceive('logout')->once()->with('test-access-token');
            if ($result === 'unauthorized') {
                $expectation->andThrow(new EHealthResponseException(new EHealthResponse(new PsrResponse(
                    401,
                    ['Content-Type' => 'application/json'],
                    '{"error":{"message":"Token expired"}}'
                ))));
            } elseif ($result === 'connection') {
                $expectation->andThrow(new EHealthConnectionException('Test connection failure'));
            } else {
                $expectation->andReturn(new EHealthResponse(new PsrResponse(200)));
            }
        }
        $this->instance(AuthApi::class, $api);
    }

    private function assertSessionEnded(User $user, string $oldSessionId, bool $invalidated = true): void
    {
        // StartSession saves the cleared session after the middleware/action returns.
        Session::save();
        $this->assertNull($user->fresh()->sessionId);
        if ($invalidated) {
            $this->assertDatabaseMissing('sessions', ['id' => $oldSessionId]);
        } else {
            $payload = DB::table('sessions')->where('id', $oldSessionId)->value('payload');
            $this->assertNotNull($payload);
            $attributes = unserialize(base64_decode($payload), ['allowed_classes' => false]);
            $this->assertArrayNotHasKey(Auth::guard('web')->getName(), $attributes);
            $this->assertArrayNotHasKey(Auth::guard('ehealth')->getName(), $attributes);
            $this->assertArrayNotHasKey(config('ehealth.api.oauth.bearer_token'), $attributes);
        }
        $this->assertFalse(app(TokenStorage::class)->hasBearerToken());
        $this->assertFalse(session()->has('single_role_login'));
        $this->assertFalse(session()->has('session_binding'));
        $cookie = Cookie::queued(config('session.cookie').'_binding');
        $this->assertNotNull($cookie);
        $this->assertLessThanOrEqual(now()->timestamp, $cookie->getExpiresTime());

        // A fresh HTTP request resolves fresh guards from the remaining session data.
        Auth::forgetGuards();
        $this->assertGuest('web');
        $this->assertGuest('ehealth');
        $error = session('error');
        $response = new CheckSessionToken(app(TokenStorage::class))->handle(
            Request::create('/mis/login'),
            fn () => response('guest')
        );
        $this->assertSame('guest', $response->getContent());
        $this->assertSame($error, session('error'));
    }
}
