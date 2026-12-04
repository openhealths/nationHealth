<?php

declare(strict_types=1);

namespace Tests\Feature\LegalEntity;

use App\Livewire\LegalEntity\CreateLegalEntity;
use App\Livewire\LegalEntity\Forms\LegalEntitiesForms;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LegalEntityPublicOfferTest extends TestCase
{
    #[DataProvider('unacceptedOffers')]
    public function test_submission_rejects_unaccepted_offer(array $offer): void
    {
        Http::fake();
        $component = new CreateLegalEntity();
        $component->legalEntityForm = new LegalEntitiesForms($component, 'legalEntityForm');
        $component->legalEntityForm->knedp = 'test';
        $component->legalEntityForm->publicOffer = $offer;

        try {
            $component->createLegalEntity('test-key', 'test-password');
            $this->fail('Submission must require affirmative consent.');
        } catch (ValidationException $exception) {
            $this->assertSame(['legalEntityForm.publicOffer.consent'], array_keys($exception->errors()));
        }

        Http::assertNothingSent();
    }

    public static function unacceptedOffers(): array
    {
        return ['unchecked' => [['consent' => false]], 'missing' => [[]]];
    }
}
