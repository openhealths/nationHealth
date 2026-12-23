<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Auth\Login;
use App\Livewire\Auth\MisLogin;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return void
     */
    public function test_login_screen_can_be_rendered(): void
    {
        $this->get(route('login'))->assertRedirectToRoute('mis.login');
        $this->get(route('mis.login'))->assertOk()->assertSeeLivewire(MisLogin::class);

        $user = User::factory()->create();
        $this->withSession(['mis_2fa' => [
            'user_id' => $user->id,
            'email' => $user->email,
            'verified_at' => now()->toIso8601String(),
        ]])->get(route('login'))->assertOk()->assertSeeLivewire(Login::class);
    }
}
