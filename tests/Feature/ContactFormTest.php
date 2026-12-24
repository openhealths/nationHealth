<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Dto\EmailDTO;
use App\Mail\SendEmail;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ContactFormTest extends TestCase
{
    private const string RECIPIENT = 'contact@example.com';
    private const string EMAIL = 'visitor@example.com';
    private const string PHONE = '+380501234567';
    private const string TOKEN = 'contact-form-test-token';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.email' => self::RECIPIENT]);
        app()->setLocale('uk');
    }

    public function test_guest_can_send_contact_form_without_name(): void
    {
        Mail::fake();

        $this->submitContact()
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', __('forms.message_sent_successfully'));

        Mail::assertSent(SendEmail::class, static function (SendEmail $mail): bool {
            return $mail->hasTo(self::RECIPIENT)
                && $mail->emailDTO->email === self::EMAIL
                && $mail->emailDTO->phone === self::PHONE;
        });

        Mail::assertSentCount(1);
    }

    #[DataProvider('invalidContactData')]
    public function test_invalid_contact_data_does_not_send_email(array $data, array $fields): void
    {
        Mail::fake();

        $this->submitContact($data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($fields);

        Mail::assertNothingSent();
    }

    public static function invalidContactData(): array
    {
        return [
            'empty fields' => [
                ['email' => null, 'phone' => null],
                ['email', 'phone'],
            ],
            'invalid email' => [
                ['email' => 'not-an-email'],
                ['email'],
            ],
            'invalid phone' => [
                ['phone' => '0501234567'],
                ['phone'],
            ],
            'old name field without email' => [
                ['email' => null, 'name' => 'Visitor'],
                ['email'],
            ],
            'missing CSRF token' => [
                ['_token' => null],
                ['_token'],
            ],
            'incorrect CSRF token' => [
                ['_token' => 'incorrect-token'],
                ['_token'],
            ],
        ];
    }

    public function test_contact_email_contains_email_and_phone(): void
    {
        $mail = new SendEmail(new EmailDTO(self::EMAIL, self::PHONE));

        $html = $mail->render();

        self::assertStringContainsString(self::EMAIL, $html);
        self::assertStringContainsString(self::PHONE, $html);
    }

    public function test_mail_failure_returns_generic_error(): void
    {
        $pendingMail = Mockery::mock(PendingMail::class);
        $pendingMail->shouldReceive('send')
            ->once()
            ->with(Mockery::type(SendEmail::class))
            ->andThrow(new RuntimeException('Internal SMTP error'));

        Mail::shouldReceive('to')
            ->once()
            ->with(self::RECIPIENT)
            ->andReturn($pendingMail);

        $this->submitContact()
            ->assertStatus(500)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', __('forms.contact_form_send_failed'))
            ->assertDontSee('Internal SMTP error');
    }

    private function submitContact(array $overrides = []): TestResponse
    {
        $payload = array_replace([
            'email' => self::EMAIL,
            'phone' => self::PHONE,
            '_token' => self::TOKEN,
        ], $overrides);

        return $this->withSession(['_token' => self::TOKEN])
            ->postJson(route('send.email'), $payload, [
                'X-CSRF-TOKEN' => self::TOKEN,
                'X-Requested-With' => 'XMLHttpRequest',
            ]);
    }
}
