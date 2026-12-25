<?php

declare(strict_types=1);

namespace Tests\Unit\eHealth\Api;

use App\Classes\eHealth\Exceptions\ApiException;
use App\Livewire\LegalEntity\Forms\LegalEntitiesRequestApi;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LegalEntityRequestErrorTest extends TestCase
{
    /**
     * Verify the message used by both legal entity forms when eHealth cannot send the email.
     *
     * @return void
     * @throws ApiException
     */
    public function test_create_or_update_translates_the_email_attempts_limit(): void
    {
        app()->setLocale('uk');
        config(['ehealth.api.domain' => 'https://ehealth.test']);
        Http::preventStrayRequests();
        Http::fake([
            'https://ehealth.test/api/v2/legal_entities' => Http::response([
                'error' => ['message' => 'Failed to send email due to status attempts limit'],
            ], 409),
        ]);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('ЕСОЗ: Вичерпано ліміт спроб надсилання електронного листа. Спробуйте пізніше.');

        LegalEntitiesRequestApi::_createOrUpdate([
            'signed_legal_entity_request' => 'test',
            'signed_content_encoding' => 'base64',
        ]);
    }
}
