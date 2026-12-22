<?php

declare(strict_types=1);

namespace Tests\Unit\eHealth;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\Exceptions\ApiException;
use App\Classes\eHealth\Request;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Tests\TestCase;
use Throwable;

/**
 * Credentials of the eHealth token requests never reach the request logs.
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

    #[Test]
    public function token_refresh_log_hides_the_client_secret_and_the_refresh_token(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid token']], 401)]);
        Log::spy();

        try {
            EHealth::auth()->extendTokenLifetime('client-id', 'plain-client-secret', 'plain-refresh-token');
        } catch (Throwable) {
        }

        Log::shouldHaveReceived('debug')->withArgs(
            static fn (string $message, array $context = []): bool => str_contains($message, 'oauth/tokens')
                && data_get($context, 'options.json.token.client_secret') === '[redacted]'
                && data_get($context, 'options.json.token.refresh_token') === '[redacted]'
                && !str_contains(json_encode($context), 'plain-')
        );
    }

    #[Test]
    public function failed_code_exchange_log_hides_the_client_secret_and_the_code(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid code']], 422)]);
        $logger = Mockery::spy(LoggerInterface::class);
        Log::shouldReceive('channel')->with('api_errors')->andReturn($logger);

        try {
            new Request('POST', '/oauth/tokens', ['token' => [
                'client_id' => 'client-id', 'client_secret' => 'plain-client-secret', 'code' => 'plain-code',
            ]], false)->sendRequest();
            $this->fail('The failed exchange must throw');
        } catch (ApiException) {
        }

        Http::assertSent(
            static fn (ClientRequest $request): bool => data_get($request->data(), 'token.client_secret') === 'plain-client-secret'
                && data_get($request->data(), 'token.code') === 'plain-code'
        );
        $logger->shouldHaveReceived('error')->withArgs(
            static fn (string $message, array $context = []): bool => data_get($context, 'request.token') === [
                'client_id' => 'client-id', 'client_secret' => '[redacted]', 'code' => '[redacted]',
            ] && !str_contains(json_encode($context), 'plain-')
        );
    }
}
