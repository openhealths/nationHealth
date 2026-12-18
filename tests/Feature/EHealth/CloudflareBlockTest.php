<?php

declare(strict_types=1);

namespace Tests\Feature\EHealth;

use App\Classes\eHealth\Api\Auth;
use App\Exceptions\EHealth\EHealthResponseException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CloudflareBlockTest extends TestCase
{
    /**
     * The login screen uses the exception message. Both log entries must omit the block page.
     *
     * @param  array<string, string>  $headers
     * @param  string  $rayId
     * @return void
     */
    #[TestWith([['CF-Ray' => 'abc123-KBP'], 'abc123-KBP'])]
    #[TestWith([[], 'abcdef1234567890'])]
    public function test_login_reports_the_ray_id_without_logging_html(array $headers, string $rayId): void
    {
        Log::spy();
        $body = '<!DOCTYPE html><html>Cloudflare Ray ID: <strong class="font-semibold">abcdef1234567890</strong></html>';
        $api = new Auth();
        $api->stub([static fn () => Http::response($body, 403, $headers)])->preventStrayRequests();

        try {
            $api->login('login@example.test', 'test');
            $this->fail('Expected a blocked login.');
        } catch (EHealthResponseException $exception) {
            $this->assertSame(403, $exception->getCode());
            $this->assertSame(__('errors.ehealth.messages.temporarily_unavailable'), $exception->getMessage());
            $exception->report();
        }

        Log::shouldHaveReceived('error')->twice()->withArgs(
            static fn (string $message, array $context): bool => ($context['cloudflare_ray_id'] ?? null) === $rayId
                && !array_key_exists('body', $context)
        );
    }
}
