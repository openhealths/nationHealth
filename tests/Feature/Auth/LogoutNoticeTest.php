<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\LogoutRedirect;
use App\Enums\User\LogoutReason;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class LogoutNoticeTest extends TestCase
{
    /**
     * @return void
     */
    public function test_login_displays_a_signed_invalid_token_notice_as_an_error(): void
    {
        $this->withoutVite();
        $url = URL::temporarySignedRoute('mis.login', now()->addMinutes(2), ['reason' => 'invalid_access_token']);

        $this->assertSame('error', LogoutReason::INVALID_ACCESS_TOKEN->type());
        $this->get($url)->assertOk()
            ->assertSee(__('errors.ehealth.messages.invalid_access_token'))
            ->assertSessionMissing('error')
            ->assertHeaderMissing('Clear-Site-Data');
    }

    /**
     * @return void
     */
    public function test_changing_the_reason_or_expiration_invalidates_only_the_notice(): void
    {
        $this->withoutVite();
        $expiration = now()->addMinutes(2);
        $url = URL::temporarySignedRoute('mis.login', $expiration, ['reason' => 'session_expired']);
        $expires = $expiration->timestamp;

        $this->get(str_replace('session_expired', 'session_terminated', $url))
            ->assertOk()
            ->assertDontSee(__('auth.session_terminated'))
            ->assertDontSee(__('auth.session_expired'));

        $this->get(str_replace("expires=$expires", 'expires=' . ($expires + 60), $url))
            ->assertOk()
            ->assertDontSee(__('auth.session_expired'));
    }

    /**
     * @return void
     */
    public function test_login_ignores_unsigned_permanent_and_unknown_notices(): void
    {
        $this->withoutVite();
        $parameters = ['reason' => 'session_expired'];

        $this->get(route('mis.login', $parameters + ['expires' => now()->addMinute()->timestamp]))
            ->assertOk()->assertDontSee(__('auth.session_expired'));
        $this->get(URL::signedRoute('mis.login', $parameters))
            ->assertOk()->assertDontSee(__('auth.session_expired'));
        $this->get(URL::temporarySignedRoute('mis.login', now()->addMinute(), ['reason' => 'auth.session_expired']))
            ->assertOk()->assertDontSee(__('auth.session_expired'))->assertDontSeeText('auth.session_expired');
    }

    /**
     * @return void
     */
    public function test_local_logout_targets_the_development_login_form(): void
    {
        $this->withoutVite();
        $this->app['env'] = 'local';
        // The development login route is only registered in the local environment.
        Route::middleware('web')->group(base_path('routes/web.php'));
        Route::getRoutes()->refreshNameLookups();

        $this->assertSame(route('dev.login'), LogoutRedirect::toLogin()->getTargetUrl());
        $url = LogoutRedirect::toLogin(LogoutReason::EMPLOYEE_DISMISSED)->getTargetUrl();
        $this->assertStringStartsWith(route('dev.login') . '?', $url);
        $this->assertSame('success', LogoutReason::EMPLOYEE_DISMISSED->type());
        $this->get($url)->assertOk()->assertSee(__('employees.dismissalSuccess'));
    }
}
