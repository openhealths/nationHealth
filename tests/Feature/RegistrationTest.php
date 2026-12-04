<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Auth\Register;
use App\Livewire\Auth\VerifyEmail;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail as VerificationNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_registration_can_resend_verification_after_a_mail_failure(): void
    {
        Notification::shouldReceive('send')->once()->andThrow(new \RuntimeException('SMTP unavailable'));

        $email = 'registration-retry@example.com';
        Livewire::test(Register::class)
            ->set('email', $email)
            ->set('password', 'Retry-Password123!')
            ->set('passwordConfirmation', 'Retry-Password123!')
            ->call('register')
            ->assertRedirect(route('verification.notice', absolute: false));

        $user = User::whereEmail($email)->sole();
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertSame($user->id, session('unverified_user_id'));
        $this->assertSame(__('auth.login.error.registration_verification_failed'), session('error'));

        Notification::fake();
        Livewire::test(VerifyEmail::class)->call('sendVerification')->assertRedirect(route('login'));
        Notification::assertSentTo($user, VerificationNotification::class);
        $this->assertFalse(session()->has('unverified_user_id'));
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }
}
