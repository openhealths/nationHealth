<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Classes\eHealth\Api\Address as AddressApi;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Districts;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Regions;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Traits\Addresses\AddressSearch;
use App\Traits\Addresses\ReceptionAddressSearch;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddressDistrictAreaValidationTest extends TestCase
{
    protected const string AREA_ID = '1718a2a9-46cb-4f53-a3eb-2b341f7bb034';

    protected const string OTHER_AREA_ID = '616f1acc-7a4e-4d03-9a03-5ab3e372578f';

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
    }

    #[DataProvider('addressContexts')]
    public function test_unconfirmed_area_uses_name_search(string $property, string $results): void
    {
        foreach ([
            [],
            [['id' => self::OTHER_AREA_ID, 'name' => 'КИЇВСЬКА']],
            [['id' => self::AREA_ID, 'name' => 'ЛУГАНСЬКА']],
            [['id' => self::AREA_ID, 'name' => 'КИЇВСЬКА ОБЛАСТЬ']],
            [['id' => self::AREA_ID]],
        ] as $records) {
            Cache::flush();
            $component = $this->addressComponent($property);
            $address = data_get($component, $property);
            $api = Mockery::mock(AddressApi::class);
            $this->expectRegions($api, $records);
            $api->shouldNotReceive('getDistrictsByRegion');
            $this->expectNameSearch($api);
            $this->instance(AddressApi::class, $api);

            $returned = $component->updateRegion($property, $results, 'Буч', self::AREA_ID);

            $this->assertCount(1, $returned);
            $this->assertSame(self::OTHER_AREA_ID, $returned[0]['areaId']);
            $this->assertSame('КИЇВСЬКА', $returned[0]['area']);
            $this->assertSame($address, data_get($component, $property));
            $this->assertSame($returned, array_map(fn($option): array => $option->all(), data_get($component, $results)));
            if ($property === 'addresses.1') {
                $this->assertSame(['id' => 'other-address-result'], $component->districts[0]);
            }
        }
    }

    #[DataProvider('addressContexts')]
    public function test_confirmed_area_uses_registry_names_for_scoped_results(string $property, string $results): void
    {
        $component = $this->addressComponent($property);
        data_set($component, $property . '.area', ' київська ');
        $districtsResponse = Mockery::mock(EHealthResponse::class);
        $districtsResponse->shouldReceive('validate')->once()->andReturn(new Districts([
            ['id' => 'district-id', 'district' => 'БУЧАНСЬКИЙ'],
        ], self::AREA_ID, 'КИЇВСЬКА'));
        $api = Mockery::mock(AddressApi::class);
        $this->expectRegions($api, [
            ['id' => self::AREA_ID, 'region' => 'КИЇВСЬКА'],
        ]);
        $api->shouldReceive('getDistrictsByRegion')->once()
            ->with(self::AREA_ID, ['name' => 'Буч'], 'КИЇВСЬКА')->andReturn($districtsResponse);
        $api->shouldNotReceive('getDistricts');
        $this->instance(AddressApi::class, $api);

        $returned = $component->updateRegion($property, $results, 'Буч', strtoupper(self::AREA_ID));

        $this->assertCount(1, $returned);
        $this->assertSame(self::AREA_ID, $returned[0]['areaId']);
        $this->assertSame('КИЇВСЬКА', $returned[0]['area']);
        $this->assertSame(' київська ', data_get($component, $property . '.area'));
    }

    #[DataProvider('addressContexts')]
    public function test_verification_failure_leaves_name_search_available_and_can_be_retried(string $property, string $results): void
    {
        foreach ([EHealthConnectionException::class, EHealthValidationException::class] as $exceptionClass) {
            Cache::flush();
            $component = $this->addressComponent($property);
            $exception = Mockery::mock($exceptionClass);
            $exception->shouldReceive('handle')->once()->with('Error when verifying district search area');
            $districtsResponse = Mockery::mock(EHealthResponse::class);
            $districtsResponse->shouldReceive('validate')->once()->andReturn(new Districts());
            $api = Mockery::mock(AddressApi::class);
            $api->shouldReceive('getRegions')->once()->with(['page' => 1, 'page_size' => 50])->andThrow($exception);
            $this->expectRegions($api, [
                ['id' => self::AREA_ID, 'name' => 'КИЇВСЬКА'],
            ]);
            $api->shouldReceive('getDistrictsByRegion')->once()
                ->with(self::AREA_ID, ['name' => 'Буч'], 'КИЇВСЬКА')->andReturn($districtsResponse);
            $this->expectNameSearch($api);
            $this->instance(AddressApi::class, $api);

            $this->assertCount(1, $component->updateRegion($property, $results, 'Буч', self::AREA_ID));
            $this->assertSame([], $component->updateRegion($property, $results, 'Буч', self::AREA_ID));
        }
    }

    public function test_an_invalid_area_uuid_skips_verification_and_uses_name_search(): void
    {
        $component = $this->addressComponent('address');
        $api = Mockery::mock(AddressApi::class);
        $api->shouldNotReceive('getRegions', 'getDistrictsByRegion');
        $this->expectNameSearch($api);
        $this->instance(AddressApi::class, $api);

        $this->assertCount(1, $component->updateRegion('address', 'districts', 'Буч', 'invalid-area-id'));
    }

    public function test_an_area_uuid_without_a_name_uses_general_district_search(): void
    {
        $component = $this->addressComponent('address');
        $component->address['area'] = ' ';
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Districts());
        $api = Mockery::mock(AddressApi::class);
        $api->shouldNotReceive('getRegions', 'getDistrictsByRegion');
        $api->shouldReceive('getDistricts')->once()->with(['name' => 'Буч'])->andReturn($response);
        $this->instance(AddressApi::class, $api);

        $this->assertSame([], $component->updateRegion('address', 'districts', 'Буч', self::AREA_ID));
    }

    public static function addressContexts(): iterable
    {
        yield 'residence' => ['address', 'districts'];
        yield 'reception' => ['receptionAddress', 'receptionDistricts'];
        yield 'indexed' => ['addresses.1', 'districts.1'];
    }

    protected function addressComponent(string $property): Component
    {
        $component = new class extends Component
        {
            use AddressSearch;
            use ReceptionAddressSearch;

            public array $addresses = [];
        };
        data_set($component, $property, ['area' => 'КИЇВСЬКА', 'region' => 'Збережений район']);
        if ($property === 'addresses.1') {
            $component->districts = [['id' => 'other-address-result'], []];
        }

        return $component;
    }

    protected function expectRegions(Mockery\MockInterface $api, array $records): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Regions($records));
        $api->shouldReceive('getRegions')->once()->with(['page' => 1, 'page_size' => 50])->andReturn($response);
    }

    protected function expectNameSearch(Mockery\MockInterface $api): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Districts([
            ['id' => 'district-id', 'name' => 'БУЧАНСЬКИЙ', 'region_id' => self::OTHER_AREA_ID, 'region' => 'КИЇВСЬКА'],
        ]));
        $api->shouldReceive('getDistricts')->once()->with(['name' => 'Буч', 'region' => 'КИЇВСЬКА'])->andReturn($response);
    }
}
