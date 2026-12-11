<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Classes\eHealth\Api\Address as AddressApi;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Districts;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Regions;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\SettlementDetails;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Settlements;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Traits\Addresses\AddressSearch;
use App\Traits\Addresses\ReceptionAddressSearch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Livewire\Component;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddressDistrictSearchTest extends TestCase
{
    public function test_settlement_search_omits_a_blank_unicode_district(): void
    {
        $component = new class extends Component
        {
            use AddressSearch;
        };
        $area = 'КИЇВСЬКА';
        $query = 'Бор';
        $component->address = ['area' => $area, 'region' => "\u{00a0}\t"];

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Settlements());
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getSettlements')->once()->with(['name' => $query, 'region' => $area])->andReturn($response);
        $this->instance(AddressApi::class, $api);

        $this->assertSame([], $component->updateSettlement('address', 'settlements', $query));
    }

    public function test_saved_settlement_details_can_be_used_to_search_in_the_same_district(): void
    {
        $component = new class extends Component
        {
            use AddressSearch;
        };
        $settlementId = '72d0f81a-f456-4928-af42-dd61a41eb8d2';
        $districtId = 'b9c32aa4-deb8-4823-aa63-b8e4c9740413';
        $replacementId = '9376c876-2603-4e53-af23-af1d1e081a39';
        $domain = 'https://addresses.test';
        $area = 'ІВАНО-ФРАНКІВСЬКА';
        $district = 'НАДВІРНЯНСЬКИЙ';
        $query = 'На';
        config(['ehealth.api.domain' => $domain]);

        $api = new AddressApi();
        $api->preventStrayRequests()->stub(
            static fn(Request $request) => match ($request->url()) {
                "$domain/api/uaddresses/settlements/$settlementId" => Http::response(['data' => [
                    'id' => $settlementId,
                    'settlement_name' => 'ВОРОХТА',
                    'region' => $area,
                    'district' => $district,
                    'district_id' => $districtId,
                    'mountain_group' => '1',
                ]]),
                "$domain/api/uaddresses/districts?page=1&page_size=10&name=" . rawurlencode($district) . '&region=' . rawurlencode($area) => Http::response([
                    'data' => [['id' => $districtId, 'name' => $district, 'region' => $area]],
                ]),
                "$domain/api/uaddresses/districts/$districtId/settlements?page=1&page_size=10&name=" . rawurlencode($query) => Http::response([
                    'data' => [['id' => $replacementId, 'settlement_name' => 'НАДВІРНА']],
                ]),
                default => null,
            },
        );
        $this->instance(AddressApi::class, $api);

        $details = $component->getSettlementDetails($settlementId);

        $this->assertSame($settlementId, $details['id']);
        $this->assertSame($districtId, $details['districtId']);
        $this->assertSame($district, $details['region']);
        $this->assertSame($area, $details['area']);

        $component->address = ['area' => $area, 'region' => $district, 'settlement' => $query, 'settlementId' => ''];
        $returned = $component->updateSettlement('address', 'settlements', $query, $details['districtId']);

        $this->assertCount(1, $component->settlements);
        $this->assertSame($replacementId, $component->settlements[0]->get('id'));
        $this->assertSame($districtId, $component->settlements[0]->get('districtId'));
        $this->assertSame([$component->settlements[0]->all()], $returned);
    }

    #[DataProvider('settlementDistrictSearches')]
    public function test_district_suggestions_match_the_settlements_current_district(
        string $property,
        string $results,
        ?string $areaId,
    ): void {
        $component = new class extends Component
        {
            use AddressSearch;
            use ReceptionAddressSearch;

            public array $addresses = [];
        };
        $address = [
            'area' => 'ДНІПРОПЕТРОВСЬКА', 'region' => null, 'settlement' => 'Дніпро', 'settlementId' => 'current-city',
        ];
        if ($property === 'addresses.1') {
            $component->addresses = [[], $address];
            $component->districts = [['id' => 'other-address-result'], []];
        } else {
            $component->{$property} = $address;
        }

        $detailsResponse = Mockery::mock(EHealthResponse::class);
        $detailsResponse->shouldReceive('validate')->once()->andReturn(new SettlementDetails([
            'id' => 'current-city', 'name' => 'ДНІПРО', 'region' => $address['area'], 'district' => 'Дніпровський',
        ]));
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Districts([
            ['id' => 'matching-district', 'name' => 'ДНІПРОВСЬКИЙ', 'region' => $address['area']],
            ['id' => 'other-district', 'name' => 'ДРУГИЙ', 'region' => $address['area']],
        ]));
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getSettlementDetails')->once()->with('current-city')->andReturn($detailsResponse);
        $api->shouldNotReceive('getSettlementsByDistrict');
        if ($areaId) {
            $this->expectRegions($api, [
                ['id' => $areaId, 'name' => $address['area']],
            ]);
            $api->shouldReceive('getDistrictsByRegion')->once()->with($areaId, ['name' => 'Дніпровський'], $address['area'])->andReturn($response);
        } else {
            $api->shouldReceive('getDistricts')->once()->with(['name' => 'Дніпровський', 'region' => $address['area']])->andReturn($response);
        }
        $this->instance(AddressApi::class, $api);

        $returned = $component->updateRegion($property, $results, '  дН  ', $areaId);
        $suggestions = $property === 'addresses.1' ? $component->districts[1] : $component->{$results};
        $this->assertCount(1, $suggestions);
        $this->assertSame('matching-district', $suggestions[0]->get('id'));
        $this->assertSame([$suggestions[0]->all()], $returned);
        if ($property === 'addresses.1') {
            $this->assertSame($address, $component->addresses[1]);
            $this->assertSame(['id' => 'other-address-result'], $component->districts[0]);
        } else {
            $this->assertSame($address, $component->{$property});
        }
    }

    #[DataProvider('settlementDistrictSearches')]
    public function test_a_query_not_matching_the_current_district_clears_suggestions_without_searching_districts(
        string $property,
        string $results,
        ?string $areaId,
    ): void {
        $component = new class extends Component
        {
            use AddressSearch;
            use ReceptionAddressSearch;

            public array $addresses = [];
        };
        $address = [
            'area' => 'ДНІПРОПЕТРОВСЬКА', 'region' => 'Збережений район',
            'settlement' => 'Дніпро', 'settlementId' => 'current-city',
        ];

        if ($property === 'addresses.1') {
            $component->addresses = [[], $address];
            $component->districts = [['id' => 'other-address-result'], [['id' => 'previous-result']]];
        } else {
            $component->{$property} = $address;
            $component->{$results} = [['id' => 'previous-result']];
        }

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new SettlementDetails([
            'id' => 'current-city', 'name' => 'ДНІПРО', 'region' => $address['area'], 'district' => 'Дніпровський',
        ]));
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getSettlementDetails')->once()->with('current-city')->andReturn($response);
        $api->shouldNotReceive('getDistricts', 'getDistrictsByRegion');
        $this->instance(AddressApi::class, $api);

        $this->assertSame([], $component->updateRegion($property, $results, 'Льв', $areaId));

        if ($property === 'addresses.1') {
            $this->assertSame([], $component->districts[1]);
            $this->assertSame(['id' => 'other-address-result'], $component->districts[0]);
            $this->assertSame($address, $component->addresses[1]);
        } else {
            $this->assertSame([], $component->{$results});
            $this->assertSame($address, $component->{$property});
        }
    }

    public static function settlementDistrictSearches(): iterable
    {
        foreach ([['address', 'districts'], ['receptionAddress', 'receptionDistricts'], ['addresses.1', 'districts.1']] as [$property, $results]) {
            foreach (['1718a2a9-46cb-4f53-a3eb-2b341f7bb034', null] as $areaId) {
                yield [$property, $results, $areaId];
            }
        }
    }

    public function test_a_city_without_a_district_has_no_district_suggestions(): void
    {
        $component = new class extends Component
        {
            use AddressSearch;
        };
        $component->address = ['area' => 'ЛУГАНСЬКА', 'settlement' => 'АЛЧЕВСЬК', 'settlementId' => 'city-id'];
        $address = $component->address;
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->twice()->andReturn(new SettlementDetails([
            'id' => 'city-id', 'name' => 'АЛЧЕВСЬК', 'region' => 'ЛУГАНСЬКА', 'district' => null,
        ]));
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getSettlementDetails')->twice()->with('city-id')->andReturn($response);
        $api->shouldNotReceive('getDistricts', 'getDistrictsByRegion', 'getSettlementsByDistrict');
        $this->instance(AddressApi::class, $api);

        foreach (['Ал', 'Луганський'] as $query) {
            $component->districts = [['id' => 'previous-result']];
            $component->updateRegion('address', 'districts', $query, 'area-id');
            $this->assertSame([], $component->districts);
            $this->assertSame($address, $component->address);
        }
    }

    public function test_a_city_from_another_area_has_no_district_suggestions(): void
    {
        $component = new class extends Component
        {
            use AddressSearch;
        };
        $component->address = ['area' => 'ЛУГАНСЬКА', 'settlement' => 'Дніпро', 'settlementId' => 'city-id'];
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new SettlementDetails([
            'id' => 'city-id', 'name' => 'ДНІПРО', 'region' => 'ДНІПРОПЕТРОВСЬКА', 'district' => 'ДНІПРОВСЬКИЙ',
        ]));
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getSettlementDetails')->once()->with('city-id')->andReturn($response);
        $api->shouldNotReceive('getDistricts', 'getDistrictsByRegion', 'getSettlementsByDistrict');
        $this->instance(AddressApi::class, $api);
        $component->updateRegion('address', 'districts', 'Дн', 'area-id');
        $this->assertSame([], $component->districts);
    }

    public function test_a_settlement_name_without_uuid_uses_the_area_search(): void
    {
        $component = new class extends Component
        {
            use AddressSearch;
        };
        $component->address = ['area' => 'ДНІПРОПЕТРОВСЬКА', 'settlement' => 'Дніпро'];
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Districts([
            ['id' => 'district-id', 'name' => 'ДНІПРОВСЬКИЙ', 'region' => 'ДНІПРОПЕТРОВСЬКА'],
        ]));
        $api = Mockery::mock(AddressApi::class);
        $areaId = '1718a2a9-46cb-4f53-a3eb-2b341f7bb034';
        $this->expectRegions($api, [
            ['id' => $areaId, 'name' => 'ДНІПРОПЕТРОВСЬКА'],
        ]);
        $api->shouldReceive('getDistrictsByRegion')->once()->with($areaId, ['name' => 'Дн'], 'ДНІПРОПЕТРОВСЬКА')->andReturn($response);
        $api->shouldNotReceive('getSettlementDetails', 'getSettlementsByDistrict');
        $this->instance(AddressApi::class, $api);
        $component->updateRegion('address', 'districts', 'Дн', $areaId);
        $this->assertCount(1, $component->districts);
    }

    public function test_failed_settlement_details_do_not_offer_an_unverified_district(): void
    {
        $component = new class extends Component
        {
            use AddressSearch;
        };
        $component->address = [
            'area' => 'ЛУГАНСЬКА', 'region' => 'Ручний район', 'settlement' => 'АЛЧЕВСЬК', 'settlementId' => 'city-id',
        ];
        $address = $component->address;
        $exception = Mockery::mock(EHealthConnectionException::class);
        $exception->shouldReceive('handle')->once()->with('Error when searching for districts');
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getSettlementDetails')->once()->with('city-id')->andThrow($exception);
        $api->shouldNotReceive('getDistricts', 'getDistrictsByRegion', 'getSettlementsByDistrict');
        $this->instance(AddressApi::class, $api);
        $component->updateRegion('address', 'districts', 'Ал', 'area-id');
        $this->assertSame([], $component->districts);
        $this->assertSame($address, $component->address);
    }

    #[DataProvider('districtSearches')]
    public function test_district_search_uses_the_available_area_identifier(
        string $property,
        string $results,
        ?string $area,
        ?string $areaId,
    ): void {
        $component = new class extends Component
        {
            use AddressSearch;
            use ReceptionAddressSearch;

            public array $addresses = [];
        };
        $address = ['area' => $area, 'region' => 'Збережений район'];

        if ($property === 'addresses.1') {
            $component->addresses = [[], $address];
            $component->districts = [['id' => 'other-address-result'], []];
        } else {
            $component->{$property} = $address;
        }

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Districts([
            ['id' => 'district-id', 'name' => 'ЛЬВІВСЬКИЙ', 'region' => $area],
        ]));
        $api = Mockery::mock(AddressApi::class);

        if ($area && $areaId) {
            $this->expectRegions($api, [
                ['id' => $areaId, 'name' => $area],
            ]);
            $api->shouldReceive('getDistrictsByRegion')->once()
                ->with($areaId, ['name' => 'Льв'], $area)->andReturn($response);
            $api->shouldNotReceive('getDistricts');
        } else {
            $query = ['name' => 'Льв'];

            if ($area) {
                $query['region'] = $area;
            }

            $api->shouldReceive('getDistricts')->once()->with($query)->andReturn($response);
            $api->shouldNotReceive('getDistrictsByRegion');
        }

        $this->instance(AddressApi::class, $api);
        $component->updateRegion($property, $results, '  Льв  ', $areaId);
        $suggestions = $property === 'addresses.1' ? $component->districts[1] : $component->{$results};

        $this->assertEquals([new Collection([
            'id' => 'district-id', 'name' => 'ЛЬВІВСЬКИЙ', 'areaId' => null, 'area' => $area,
        ])], $suggestions);

        if ($property === 'addresses.1') {
            $this->assertSame(['id' => 'other-address-result'], $component->districts[0]);
            $this->assertSame($address, $component->addresses[1]);
        } else {
            $this->assertSame($address, $component->{$property});
        }
    }

    protected function expectRegions(Mockery\MockInterface $api, array $records): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Regions($records));
        $api->shouldReceive('getRegions')->once()->with(['page' => 1, 'page_size' => 50])->andReturn($response);
    }

    public static function districtSearches(): iterable
    {
        foreach ([
            'residence' => ['address', 'districts'],
            'reception' => ['receptionAddress', 'receptionDistricts'],
            'indexed' => ['addresses.1', 'districts.1'],
        ] as $context => [$property, $results]) {
            foreach ([
                'saved name without UUID' => ['ЛЬВІВСЬКА', null],
                'saved name with empty UUID' => ['ЛЬВІВСЬКА', ''],
                'selected area with UUID' => ['ЛЬВІВСЬКА', '1718a2a9-46cb-4f53-a3eb-2b341f7bb034'],
                'no area' => [null, null],
            ] as $case => [$area, $areaId]) {
                yield "$context: $case" => [$property, $results, $area, $areaId];
            }
        }
    }
}
