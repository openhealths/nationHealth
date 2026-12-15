<?php

declare(strict_types=1);

namespace Tests\Feature\LegalEntity;

use App\Classes\eHealth\Api\Address as AddressApi;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Districts;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Regions;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\SettlementDetails;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Settlements;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Streets;
use App\Classes\eHealth\EHealthResponse;
use App\Livewire\LegalEntity\LegalEntityDetails;
use App\Models\LegalEntity;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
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
            'getSettlements' => ['settlementType' => null, 'districtId' => null, 'region' => null, 'areaId' => null, 'area' => null],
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
            ->set('address.region', '')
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
            $this->expectRegions($api, [
                ['id' => $regionId, 'name' => $address['area']],
            ]);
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

    public function test_district_search_finds_the_registry_district_for_a_saved_address_missing_it(): void
    {
        $address = $this->legalEntity->addresses()->firstOrFail();
        $address->update(['region' => null]);
        $regionId = '1718a2a9-46cb-4f53-a3eb-2b341f7bb034';
        $districtId = 'd9797e73-a70d-4351-9e6a-18edfcd8a77f';
        $settlementResponse = Mockery::mock(EHealthResponse::class);
        $settlementResponse->shouldReceive('validate')->once()->andReturn(new SettlementDetails([
            'id' => $address->settlement_id,
            'name' => 'ІРПІНЬ',
            'region' => 'КИЇВСЬКА',
            'district' => 'БУЧАНСЬКИЙ',
        ]));
        $districtsResponse = Mockery::mock(EHealthResponse::class);
        $districtsResponse->shouldReceive('validate')->once()->andReturn(new Districts([
            ['id' => $districtId, 'district' => 'БУЧАНСЬКИЙ'],
            ['id' => (string) Str::uuid(), 'district' => 'ІНШИЙ'],
        ], $regionId, 'КИЇВСЬКА'));
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getSettlementDetails')->once()->with($address->settlement_id)->andReturn($settlementResponse);
        $this->expectRegions($api, [
            ['id' => $regionId, 'name' => 'КИЇВСЬКА'],
        ]);
        $api->shouldReceive('getDistrictsByRegion')->once()->with($regionId, ['name' => 'БУЧАНСЬКИЙ'], 'КИЇВСЬКА')->andReturn($districtsResponse);
        $this->instance(AddressApi::class, $api);

        Livewire::test(LegalEntityDetailsLifecycleComponent::class)
            ->call('updateRegion', 'address', 'districts', 'Буч', $regionId)
            ->assertSet('address', $address->toArray())
            ->assertSet('districts', [new Collection([
                'id' => $districtId,
                'name' => 'БУЧАНСЬКИЙ',
                'areaId' => $regionId,
                'area' => 'КИЇВСЬКА',
            ])]);
    }

    #[DataProvider('settlementGeographicFilters')]
    public function test_general_settlement_search_applies_geographic_filters(
        array $address,
        array $query,
        ?string $districtId = null,
        bool $withoutDistrict = false,
    ): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Settlements());
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getSettlements')->once()->with($query)->andReturn($response);
        $this->instance(AddressApi::class, $api);

        Livewire::test(LegalEntityDetailsLifecycleComponent::class)
            ->set('address', $address)
            ->call('updateSettlement', 'address', 'settlements', 'Ірп', $districtId, $withoutDistrict)
            ->assertSet('settlements', [])
            ->assertSet('address', $address)
            ->assertSee($this->legalEntity->uuid);
    }

    protected function expectRegions(Mockery\MockInterface $api, array $records): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Regions($records));
        $api->shouldReceive('getRegions')->once()->with(['page' => 1, 'page_size' => 50])->andReturn($response);
    }

    public static function settlementGeographicFilters(): array
    {
        return [
            'no area or district' => [[], ['name' => 'Ірп']],
            'area only' => [['area' => 'КИЇВСЬКА'], ['name' => 'Ірп', 'region' => 'КИЇВСЬКА']],
            'area and district with an empty UUID' => [
                ['area' => 'КИЇВСЬКА', 'region' => 'Бучанський'],
                ['name' => 'Ірп', 'region' => 'КИЇВСЬКА', 'district' => 'Бучанський'],
                '',
            ],
            'manual Kyiv district' => [
                ['area' => 'М.КИЇВ', 'region' => 'Шевченківський'],
                ['name' => 'Ірп', 'region' => 'М.КИЇВ'],
                null,
                true,
            ],
            'Kyiv with a supplied district UUID' => [
                ['area' => 'М.Київ', 'region' => 'Шевченківський'],
                ['name' => 'Ірп', 'region' => 'М.Київ'],
                'b9c32aa4-deb8-4823-aa63-b8e4c9740413',
                true,
            ],
            'empty area and district' => [['area' => '', 'region' => ''], ['name' => 'Ірп']],
            'null area and district' => [['area' => null, 'region' => null], ['name' => 'Ірп']],
            'dash without area' => [['region' => '-'], ['name' => 'Ірп']],
            'area and dash' => [
                ['area' => 'КИЇВСЬКА', 'region' => '-'],
                ['name' => 'Ірп', 'region' => 'КИЇВСЬКА'],
            ],
            'custom district for a settlement without a registry district' => [
                ['area' => 'РІВНЕНСЬКА', 'region' => 'Довільний район'],
                ['name' => 'Ірп', 'region' => 'РІВНЕНСЬКА'],
                null,
                true,
            ],
        ];
    }

    public function test_settlement_search_uses_the_saved_district_name_without_a_uuid(): void
    {
        $id = (string) Str::uuid();
        $address = ['area' => 'КИЇВСЬКА', 'region' => 'Бучанський'];
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Settlements([
            ['id' => $id, 'name' => 'ІРПІНЬ', 'region' => $address['area'], 'district' => $address['region']],
        ]));
        $api = Mockery::mock(AddressApi::class);
        $api->shouldNotReceive('getSettlementsByDistrict', 'getSettlementDetails');
        $api->shouldReceive('getSettlements')->once()
            ->with(['name' => 'Ірпінь', 'region' => $address['area'], 'district' => $address['region']])
            ->andReturn($response);
        $this->instance(AddressApi::class, $api);

        Livewire::test(LegalEntityDetailsLifecycleComponent::class)
            ->set('address', $address)
            ->set('exactSettlementMatch', true)
            ->call('updateSettlement', 'address', 'settlements', 'Ірпінь')
            ->assertSet('settlements', [new Collection([
                'id' => $id,
                'name' => 'ІРПІНЬ',
                'settlementType' => null,
                'districtId' => null,
                'region' => $address['region'],
                'areaId' => null,
                'area' => $address['area'],
            ])])
            ->assertSet('address', $address);
    }

    #[DataProvider('settlementDistrictNameMatches')]
    public function test_settlement_search_confirms_the_district_before_using_its_endpoint(bool $exactMatch): void
    {
        $districtId = 'b9c32aa4-deb8-4823-aa63-b8e4c9740413';
        $settlementId = '72d0f81a-f456-4928-af42-dd61a41eb8d2';
        $otherSettlementId = (string) Str::uuid();
        $area = 'ДНІПРОПЕТРОВСЬКА';
        $district = 'ДНІПРОВСЬКИЙ';
        config(['ehealth.api.domain' => 'https://addresses.test']);
        $scopedPath = "/api/uaddresses/districts/$districtId/settlements";
        $responses = [
            '/api/uaddresses/districts' => [
                ['id' => $districtId, 'name' => $district, 'region' => $area],
            ],
            $scopedPath => [
                ['id' => $settlementId, 'settlement_name' => 'СТАРОДНІПРОВСЬКЕ'],
                ['id' => $otherSettlementId, 'settlement_name' => 'СТАРОДНІПРОВСЬКЕ-ДРУГЕ', 'type' => 'VILLAGE'],
            ],
        ];
        $requests = [];
        $api = new AddressApi();
        $api->preventStrayRequests()->stub(function (Request $request) use ($responses, &$requests) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $requests[] = [$path, $query];

            $this->assertArrayHasKey($path, $responses);

            return Http::response(['data' => $responses[$path]]);
        });
        $this->instance(AddressApi::class, $api);

        $resultContext = [
            'settlementType' => null,
            'districtId' => $districtId,
            'region' => $district,
            'areaId' => null,
            'area' => $area,
        ];
        $expectedResults = [new Collection(['id' => $settlementId, 'name' => 'СТАРОДНІПРОВСЬКЕ'] + $resultContext)];
        if (!$exactMatch) {
            $expectedResults[] = new Collection([
                'id' => $otherSettlementId,
                'name' => 'СТАРОДНІПРОВСЬКЕ-ДРУГЕ',
                'settlementType' => 'VILLAGE',
            ] + $resultContext);
        }

        Livewire::test(LegalEntityDetailsLifecycleComponent::class)
            ->set('address', ['area' => $area, 'region' => $district])
            ->set('exactSettlementMatch', $exactMatch)
            ->call('updateSettlement', 'address', 'settlements', 'Стародніпровське', $districtId)
            ->assertSet('settlements', $expectedResults);

        $searchRequest = [$scopedPath, ['page' => '1', 'page_size' => '10', 'name' => 'Стародніпровське']];
        $this->assertSame([
            ['/api/uaddresses/districts', ['page' => '1', 'page_size' => '10', 'name' => $district, 'region' => $area]],
            $searchRequest,
        ], $requests);
    }

    public static function settlementDistrictNameMatches(): array
    {
        return [
            'full name' => [true],
            'partial name' => [false],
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
    public function test_street_search_filters_by_name_and_type(array $address, ?string $name, array $query): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Streets());
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getStreets')->once()->with($query)->andReturn($response);
        $this->instance(AddressApi::class, $api);

        Livewire::test(LegalEntityDetailsLifecycleComponent::class)
            ->set('address', $address + ['settlementId' => 'settlement-id', 'street' => 'Попередня назва'])
            ->call('updateStreet', 'address', 'streets', $name)
            ->assertSet('streets', [])
            ->assertSee($this->legalEntity->uuid);
    }

    public static function streetTypeFilters(): array
    {
        $query = ['settlement_id' => 'settlement-id', 'name' => 'Шев'];

        return [
            'missing type' => [[], '  Шев  ', $query],
            'null type' => [['streetType' => null], '  Шев  ', $query],
            'empty type' => [['streetType' => ''], '  Шев  ', $query],
            'name and type' => [['streetType' => 'LANE'], '  Шев  ', $query + ['type' => 'LANE']],
            'type with empty name' => [['streetType' => 'LANE'], '', ['settlement_id' => 'settlement-id', 'type' => 'LANE']],
            'type with null name' => [['streetType' => 'LANE'], null, ['settlement_id' => 'settlement-id', 'type' => 'LANE']],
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
