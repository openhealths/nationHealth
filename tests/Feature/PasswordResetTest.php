<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * @return void
     */
    public function test_reset_password_link_screen_can_be_rendered(): void
    {
        $this->get(route('forgot.password'))->assertOk()->assertSeeLivewire(\App\Livewire\Auth\ForgotPassword::class);
    }
}
