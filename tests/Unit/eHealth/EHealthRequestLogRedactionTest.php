<?php

declare(strict_types=1);

namespace Tests\Unit\eHealth;

use App\Classes\eHealth\EHealth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

/**
 * Credentials of the eHealth login request never reach the request debug log.
 */
class EHealthRequestLogRedactionTest extends TestCase
{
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
}
