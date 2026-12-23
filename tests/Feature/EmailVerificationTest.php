<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return void
     */
    public function test_email_can_be_verified(): void
    {
        Event::fake([Verified::class]);

        $user = User::factory()->unverified()->create();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1(strtolower($user->getEmailForVerification()))],
        );

        $response = $this->get($verificationUrl);

        Event::assertDispatched(Verified::class, fn (Verified $event) => $event->user->is($user));

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $response->assertRedirectToRoute('login')->assertSessionHas('success', __('auth.login.success.verification'));
    }

    /**
     * @return void
     */
    public function test_email_can_not_verified_with_invalid_hash(): void
    {
        $user = User::factory()->unverified()->create();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1('wrong-email')],
        );

        $this->get($verificationUrl)->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }
}
