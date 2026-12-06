<?php

declare(strict_types=1);

namespace Tests\Feature\LegalEntity;

use App\Livewire\LegalEntity\CreateLegalEntity;
use App\Livewire\LegalEntity\Forms\LegalEntitiesForms;
use App\Repositories\AddressRepository;
use App\Repositories\PhoneRepository;
use App\Models\LegalEntity;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LegalEntityPublicOfferTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
    }

    #[DataProvider('unacceptedOffers')]
    public function test_submission_rejects_unaccepted_offer(array $offer): void
    {
        Http::fake();
        $component = new CreateLegalEntity();
        $component->legalEntityForm = new LegalEntitiesForms($component, 'legalEntityForm');
        $component->boot(app(AddressRepository::class), app(PhoneRepository::class));
        $cacheKey = (new \ReflectionProperty($component, 'entityCacheKey'))->getValue($component);
        Cache::put($cacheKey, new LegalEntity(['edrpou' => '12345678']));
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

    public function test_submission_discards_changes_not_saved_by_next_button(): void
    {
        Http::fake();
        $component = new CreateLegalEntity();
        $component->legalEntityForm = new LegalEntitiesForms($component, 'legalEntityForm');
        $component->boot(app(AddressRepository::class), app(PhoneRepository::class));

        $cacheKey = (new \ReflectionProperty($component, 'entityCacheKey'))->getValue($component);
        Cache::put($cacheKey, new LegalEntity(['edrpou' => '12345678', 'email' => 'saved@example.com']));

        $component->legalEntityForm->edrpou = '87654321';
        $component->legalEntityForm->email = 'unsaved@example.com';
        $component->legalEntityForm->knedp = 'test';
        $component->legalEntityForm->publicOffer = ['consent' => false];

        try {
            $component->createLegalEntity('test-key', 'test-password');
        } catch (ValidationException) {
        }

        $this->assertSame('12345678', $component->legalEntityForm->edrpou);
        $this->assertSame('saved@example.com', $component->legalEntityForm->email);

        Cache::forget($cacheKey);
    }

    public function test_submission_stops_before_signing_when_the_open_forms_draft_is_removed(): void
    {
        Http::fake();
        $component = new CreateLegalEntity();
        $component->legalEntityForm = new LegalEntitiesForms($component, 'legalEntityForm');
        $component->boot(app(AddressRepository::class), app(PhoneRepository::class));

        $cacheKey = (new \ReflectionProperty($component, 'entityCacheKey'))->getValue($component);
        Cache::put($cacheKey, new LegalEntity(['edrpou' => '12345678', 'email' => 'saved@example.com']));
        $component->boot(app(AddressRepository::class), app(PhoneRepository::class));
        $component->legalEntityForm->email = 'unsaved@example.com';
        $component->legalEntityForm->knedp = 'test';
        $component->legalEntityForm->publicOffer = ['consent' => true];
        Cache::forget($cacheKey);

        $component->createLegalEntity('test-key', 'test-password');

        $this->assertSame('unsaved@example.com', $component->legalEntityForm->email);
        foreach (['keyContainer', 'password'] as $secret) {
            $this->assertSame('', (new \ReflectionProperty($component->legalEntityForm, $secret))
                ->getValue($component->legalEntityForm));
        }
        $events = \Livewire\store($component)->get('dispatched', []);
        $this->assertCount(1, $events);
        $this->assertSame([
            'name' => 'flashMessage',
            'params' => [[
                'message' => __('legal-entity.errors.draft_missing'),
                'type' => 'error',
                'errors' => [],
            ]],
        ], $events[0]->serialize());
        Http::assertNothingSent();
    }

    public function test_submission_restores_the_draft_when_it_disappears_after_the_first_cache_read(): void
    {
        Http::fake();
        $component = new CreateLegalEntity();
        $component->legalEntityForm = new LegalEntitiesForms($component, 'legalEntityForm');
        $component->boot(app(AddressRepository::class), app(PhoneRepository::class));

        $cacheKey = (new \ReflectionProperty($component, 'entityCacheKey'))->getValue($component);
        Cache::put($cacheKey, new LegalEntity(['edrpou' => '12345678', 'email' => 'saved@example.com']));
        $component->legalEntityForm->edrpou = '87654321';
        $component->legalEntityForm->email = 'unsaved@example.com';
        $component->legalEntityForm->knedp = 'test';
        $component->legalEntityForm->publicOffer = ['consent' => false];

        $store = Cache::store()->getStore();
        $expiringStore = Mockery::mock(Store::class);
        $expiringStore->shouldReceive('get')->andReturnUsing($store->get(...))->byDefault();
        $expiringStore->shouldReceive('get')->with($cacheKey)->once()->andReturnUsing(function () use ($store, $cacheKey) {
            $draft = $store->get($cacheKey);
            $store->forget($cacheKey);

            return $draft;
        });
        Cache::swap(new Repository($expiringStore));

        try {
            $component->createLegalEntity('test-key', 'test-password');
            $this->fail('Submission must require affirmative consent after restoring the draft.');
        } catch (ValidationException $exception) {
            $this->assertSame(['legalEntityForm.publicOffer.consent'], array_keys($exception->errors()));
        }

        $this->assertNull($store->get($cacheKey));
        $this->assertSame('12345678', $component->legalEntityForm->edrpou);
        $this->assertSame('saved@example.com', $component->legalEntityForm->email);
        Http::assertNothingSent();
    }

    #[DataProvider('ownerDrafts')]
    public function test_submission_restores_only_confirmed_owner_data(?array $savedOwner): void
    {
        Http::fake();
        $component = new CreateLegalEntity();
        $component->legalEntityForm = new LegalEntitiesForms($component, 'legalEntityForm');
        $component->boot(app(AddressRepository::class), app(PhoneRepository::class));

        $cacheKey = (new \ReflectionProperty($component, 'entityCacheKey'))->getValue($component);
        $ownerCacheKey = (new \ReflectionProperty($component, 'ownerCacheKey'))->getValue($component);
        Cache::put($cacheKey, new LegalEntity(['edrpou' => '12345678']));
        if ($savedOwner !== null) {
            Cache::put($ownerCacheKey, $savedOwner);
        }

        $component->legalEntityForm->owner = [
            'lastName' => 'Незбережене',
            'email' => 'unsaved@example.com',
            'taxId' => '1234567890',
            'phones' => [['type' => 'MOBILE', 'number' => '+380501234567']],
            'documents' => [['type' => 'PASSPORT', 'number' => 'АА123456']],
            'noTaxId' => true,
        ];
        $component->legalEntityForm->knedp = 'test';
        $component->legalEntityForm->publicOffer = ['consent' => false];

        try {
            $component->createLegalEntity('test-key', 'test-password');
            $this->fail('Submission must require affirmative consent after restoring the owner.');
        } catch (ValidationException $exception) {
            $this->assertSame(['legalEntityForm.publicOffer.consent'], array_keys($exception->errors()));
        }

        $this->assertSame($savedOwner ?? [
            'taxId' => '',
            'phones' => [],
            'documents' => [],
            'noTaxId' => false,
        ], $component->legalEntityForm->owner);
        $this->assertSame($savedOwner, Cache::get($ownerCacheKey));
        Http::assertNothingSent();
    }

    public static function ownerDrafts(): array
    {
        return [
            'owner step not confirmed' => [null],
            'owner step confirmed' => [[
                'lastName' => 'Збережене',
                'email' => 'saved@example.com',
                'taxId' => '0987654321',
                'phones' => [],
                'documents' => [],
                'noTaxId' => false,
            ]],
        ];
    }

    public static function unacceptedOffers(): array
    {
        return ['unchecked' => [['consent' => false]], 'missing' => [[]]];
    }
}
