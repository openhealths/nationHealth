<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Classes\eHealth\Api\Address as AddressApi;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Settlements;
use App\Classes\eHealth\EHealthResponse;
use App\Livewire\Person\PersonCreate;
use App\Services\Dictionary\Collections\BasicDictionaryCollection;
use App\Services\Dictionary\DictionaryManager;
use App\Traits\Addresses\AddressSearch;
use App\Traits\Addresses\ReceptionAddressSearch;
use Illuminate\Support\ViewErrorBag;
use Livewire\Component;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddressExactSettlementMatchTest extends TestCase
{
    #[DataProvider('indexedExactSearches')]
    public function test_each_patient_address_uses_its_own_exact_search_flag(array $flags, array $expectedCounts): void
    {
        $component = new PersonCreate();
        $component->addresses = [1 => ['country' => 'UA'], 3 => ['country' => 'UA']];
        $component->exactSettlementMatches = $flags;
        $component->exactSettlementMatch = true;
        $this->mockSettlementSearch(2);

        foreach ($expectedCounts as $index => $count) {
            $results = $component->updateSettlement("addresses.$index", "settlements.$index", 'бориспіль');

            $this->assertCount($count, $results);
            $this->assertSame('exact-id', $results[0]['id']);
            $this->assertCount($count, $component->settlements[$index]);
        }
        $this->assertSame($flags, $component->exactSettlementMatches);
    }

    public static function indexedExactSearches(): array
    {
        return [
            'first address only' => [[1 => true, 3 => false], [1 => 1, 3 => 2]],
            'second address only' => [[1 => false, 3 => true], [1 => 2, 3 => 1]],
            'missing flags default to partial search' => [[], [1 => 2, 3 => 2]],
        ];
    }

    #[DataProvider('singleExactSearches')]
    public function test_single_and_reception_addresses_keep_their_own_flags(string $property, string $results, bool $exact): void
    {
        $component = new class extends Component
        {
            use AddressSearch;
            use ReceptionAddressSearch;
        };
        $component->{$property} = ['country' => 'UA'];
        $component->exactSettlementMatch = $property === 'address' ? $exact : !$exact;
        $component->exactSettlementReceptionMatch = $property === 'receptionAddress' ? $exact : !$exact;
        $this->mockSettlementSearch(1);

        $this->assertCount($exact ? 1 : 2, $component->updateSettlement($property, $results, 'бориспіль'));
    }

    public static function singleExactSearches(): array
    {
        return [
            'single exact' => ['address', 'settlements', true],
            'single partial' => ['address', 'settlements', false],
            'reception exact' => ['receptionAddress', 'receptionSettlements', true],
            'reception partial' => ['receptionAddress', 'receptionSettlements', false],
        ];
    }

    /**
     * @return void
     */
    public function test_rendered_checkboxes_bind_to_separate_flags_for_each_address(): void
    {
        view()->share('errors', new ViewErrorBag());
        $this->mock(DictionaryManager::class)->shouldReceive('basics')->andReturn(new BasicDictionaryCollection([
            ['name' => 'ADDRESS_TYPE', 'values' => []],
            ['name' => 'COUNTRY', 'values' => []],
        ]));

        foreach (['' => 'exactSettlementMatch', '.1' => 'exactSettlementMatches.1', '.3' => 'exactSettlementMatches.3'] as $suffix => $flag) {
            $this->view('components.forms.addresses-search', [
                'slot' => new \Illuminate\View\ComponentSlot(),
                'address' => [],
                'regions' => [],
                'dictionaries' => ['STREET_TYPE' => [], 'SETTLEMENT_TYPE' => []],
                'property' => $suffix === '' ? 'address' : 'addresses' . $suffix,
                'searchResultsSuffix' => $suffix,
                'uid' => str_replace('.', '-', $suffix),
                'readonly' => false,
                'enableType' => false,
                'enableCountry' => false,
                'settlementTypeRequired' => false,
                'class' => '',
            ])->assertSee("exactSearch: \$wire.entangle('$flag')", false);
        }
    }

    protected function mockSettlementSearch(int $times): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->times($times)->andReturn(new Settlements([
            ['id' => 'exact-id', 'name' => 'БОРИСПІЛЬ'],
            ['id' => 'partial-id', 'name' => 'БОРИСПІЛЬСЬКЕ'],
        ]));
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getSettlements')->times($times)->with(['name' => 'бориспіль'])->andReturn($response);
        $this->instance(AddressApi::class, $api);
    }
}
