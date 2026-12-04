<?php

declare(strict_types=1);

namespace Tests\Feature\LegalEntity;

use App\Classes\eHealth\Api\Address as AddressApi;
use App\Classes\eHealth\Api\Responses\Collections\Districts;
use App\Classes\eHealth\Api\Responses\Collections\Settlements;
use App\Classes\eHealth\Api\Responses\Collections\Streets;
use App\Classes\eHealth\EHealthResponse;
use App\Livewire\LegalEntity\LegalEntityDetails;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LegalEntityDetailsLifecycleTest extends TestCase
{
    use DatabaseTransactions;

    private LegalEntity $legalEntity;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->actingAs(new User(), 'ehealth');
        $this->legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
        ]);
        $this->app->instance('legalEntity', $this->legalEntity);
        $this->legalEntity->addresses()->create([
            'type' => 'RESIDENCE',
            'country' => 'UA',
            'area' => 'КИЇВСЬКА',
            'region' => 'Бучанський',
            'settlement' => 'Ірпінь',
            'settlement_type' => 'CITY',
            'settlement_id' => (string) Str::uuid(),
            'street_type' => 'STREET',
            'street' => 'Соборна',
        ]);
    }

    public function test_details_render_after_property_updates_and_refreshes(): void
    {
        Livewire::test(LegalEntityDetailsLifecycleComponent::class)
            ->assertSee($this->legalEntity->uuid)
            ->set('exactSettlementMatch', true)
            ->assertSee($this->legalEntity->uuid)
            ->call('$refresh')
            ->assertSee($this->legalEntity->uuid);
    }

    #[DataProvider('addressSearchActions')]
    public function test_details_render_after_address_search_requests(
        string $action,
        string $apiMethod,
        string $suggestionsProperty
    ): void {
        $suggestions = [['id' => 'result-id', 'name' => 'Новий запис']];
        $responseData = match ($apiMethod) {
            'getDistricts' => new Districts($suggestions),
            'getSettlements' => new Settlements($suggestions),
            'getStreets' => new Streets([[
                'id' => $suggestions[0]['id'],
                'street_name' => $suggestions[0]['name'],
                'street_type' => 'вул',
            ]]),
        };
        $mappedFields = match ($apiMethod) {
            'getDistricts' => ['areaId' => null, 'area' => null],
            'getSettlements' => ['settlementType' => null, 'region' => null, 'areaId' => null, 'area' => null],
            'getStreets' => ['streetType' => 'STREET'],
        };
        $expectedResult = new Collection(array_merge($suggestions[0], $mappedFields));
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn($responseData);
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive($apiMethod)->once()->andReturn($response);
        $this->instance(AddressApi::class, $api);

        Livewire::test(LegalEntityDetailsLifecycleComponent::class)
            ->set('address.area', '')
            ->call($action, 'address', $suggestionsProperty, 'Новий запис')
            ->assertSet($suggestionsProperty, [$expectedResult])
            ->assertSee($this->legalEntity->uuid);
    }

    #[DataProvider('districtAreaFilters')]
    public function test_district_search_filters_by_selected_area(array $address, array $query): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Districts());
        $api = Mockery::mock(AddressApi::class);
        $regionId = null;

        if (!empty($address['area'])) {
            $regionId = '1718a2a9-46cb-4f53-a3eb-2b341f7bb034';
            $api->shouldReceive('getDistrictsByRegion')->once()->with($regionId, ['name' => 'Ві'], $address['area'])->andReturn($response);
        } else {
            $api->shouldReceive('getDistricts')->once()->with($query)->andReturn($response);
        }
        $this->instance(AddressApi::class, $api);

        Livewire::test(LegalEntityDetailsLifecycleComponent::class)
            ->set('address', $address)
            ->call('updateRegion', 'address', 'districts', 'Ві', $regionId)
            ->assertSet('districts', [])
            ->assertSee($this->legalEntity->uuid);
    }

    public function test_district_search_maps_scoped_response_with_selected_area(): void
    {
        $regionId = '1718a2a9-46cb-4f53-a3eb-2b341f7bb034';
        $districtId = 'd9797e73-a70d-4351-9e6a-18edfcd8a77f';
        $districtsResponse = Mockery::mock(EHealthResponse::class);
        $districtsResponse->shouldReceive('validate')->once()->andReturn(new Districts([
            ['id' => $districtId, 'district' => 'ЛЬВІВСЬКИЙ'],
        ], $regionId, 'ЛЬВІВСЬКА'));
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getDistrictsByRegion')->once()->with($regionId, ['name' => 'Льв'], 'ЛЬВІВСЬКА')->andReturn($districtsResponse);
        $this->instance(AddressApi::class, $api);

        Livewire::test(LegalEntityDetailsLifecycleComponent::class)
            ->set('address.area', 'ЛЬВІВСЬКА')
            ->call('updateRegion', 'address', 'districts', 'Льв', $regionId)
            ->assertSet('districts', [new Collection([
                'id' => $districtId,
                'name' => 'ЛЬВІВСЬКИЙ',
                'areaId' => $regionId,
                'area' => 'ЛЬВІВСЬКА',
            ])]);
    }

    #[DataProvider('settlementGeographicFilters')]
    public function test_settlement_search_filters_by_selected_area_and_district(array $address, array $query): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Settlements());
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getSettlements')->once()->with($query)->andReturn($response);
        $this->instance(AddressApi::class, $api);

        Livewire::test(LegalEntityDetailsLifecycleComponent::class)
            ->set('address', $address)
            ->call('updateSettlement', 'address', 'settlements', 'Ірп')
            ->assertSet('settlements', [])
            ->assertSee($this->legalEntity->uuid);
    }

    public static function settlementGeographicFilters(): array
    {
        return [
            'no area or district' => [[], ['name' => 'Ірп']],
            'district only' => [['region' => 'БУЧАНСЬКИЙ'], ['name' => 'Ірп', 'district' => 'БУЧАНСЬКИЙ']],
            'area only' => [['area' => 'КИЇВСЬКА'], ['name' => 'Ірп', 'region' => 'КИЇВСЬКА']],
            'area and district' => [
                ['area' => 'КИЇВСЬКА', 'region' => 'БУЧАНСЬКИЙ'],
                ['name' => 'Ірп', 'region' => 'КИЇВСЬКА', 'district' => 'БУЧАНСЬКИЙ'],
            ],
            'empty area and district' => [['area' => '', 'region' => ''], ['name' => 'Ірп']],
            'null area and district' => [['area' => null, 'region' => null], ['name' => 'Ірп']],
            'dash without area' => [['region' => '-'], ['name' => 'Ірп']],
            'area and dash' => [
                ['area' => 'КИЇВСЬКА', 'region' => '-'],
                ['name' => 'Ірп', 'region' => 'КИЇВСЬКА'],
            ],
        ];
    }

    public static function districtAreaFilters(): array
    {
        return [
            'selected area' => [['area' => 'ЛЬВІВСЬКА'], ['name' => 'Ві', 'region' => 'ЛЬВІВСЬКА']],
            'empty area' => [['area' => ''], ['name' => 'Ві']],
            'null area' => [['area' => null], ['name' => 'Ві']],
            'missing area' => [[], ['name' => 'Ві']],
        ];
    }

    #[DataProvider('streetTypeFilters')]
    public function test_street_search_filters_by_selected_type(array $address, array $query): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Streets());
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getStreets')->once()->with($query)->andReturn($response);
        $this->instance(AddressApi::class, $api);

        Livewire::test(LegalEntityDetailsLifecycleComponent::class)
            ->set('address', $address + ['settlementId' => 'settlement-id', 'street' => 'Попередня назва'])
            ->call('updateStreet', 'address', 'streets', '  Шев  ')
            ->assertSet('streets', [])
            ->assertSee($this->legalEntity->uuid);
    }

    public static function streetTypeFilters(): array
    {
        $query = ['settlement_id' => 'settlement-id', 'name' => 'Шев'];

        return [
            'missing type' => [[], $query],
            'null type' => [['streetType' => null], $query],
            'empty type' => [['streetType' => ''], $query],
            'selected type' => [['streetType' => 'LANE'], $query + ['type' => 'LANE']],
        ];
    }

    public static function addressSearchActions(): array
    {
        return [
            'region' => ['updateRegion', 'getDistricts', 'districts'],
            'settlement' => ['updateSettlement', 'getSettlements', 'settlements'],
            'street' => ['updateStreet', 'getStreets', 'streets'],
        ];
    }
}

class LegalEntityDetailsLifecycleComponent extends LegalEntityDetails
{
    // Keep the inherited lifecycle and actions, omitting unrelated owner and dictionary setup.
    public function mount(?LegalEntity $legalEntity = null): void
    {
        $this->legalEntity = $this->getLegalEntity();
        $this->address = $this->legalEntity->addresses->first()->toArray();
    }

    public function render()
    {
        // Read the protected model the same way as the first line of the details view.
        return '<div>{{ $this->legalEntity->uuid }}</div>';
    }
}
