<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Classes\eHealth\Api\Address as AddressApi;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Districts;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Settlements;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Traits\Addresses\AddressSearch;
use App\Traits\Addresses\ReceptionAddressSearch;
use Livewire\Component;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddressSettlementDistrictValidationTest extends TestCase
{
    protected const string DISTRICT_ID = 'b9c32aa4-deb8-4823-aa63-b8e4c9740413';

    protected const string OTHER_DISTRICT_ID = 'd9797e73-a70d-4351-9e6a-18edfcd8a77f';

    #[DataProvider('addressContexts')]
    public function test_unconfirmed_district_uses_name_search_and_keeps_the_returned_geography(string $property, string $results): void
    {
        foreach ([
            [],
            [['id' => self::OTHER_DISTRICT_ID, 'name' => 'Бучанський', 'region' => 'КИЇВСЬКА']],
            [['id' => self::DISTRICT_ID, 'name' => 'ІНШИЙ РАЙОН', 'region' => 'КИЇВСЬКА']],
            [['id' => self::DISTRICT_ID, 'name' => 'Бучанський', 'region' => 'ІНША ОБЛАСТЬ']],
            [['id' => self::DISTRICT_ID, 'name' => 'Бучанський']],
            [['id' => self::DISTRICT_ID, 'region' => 'КИЇВСЬКА']],
        ] as $records) {
            $component = $this->addressComponent($property);
            $address = data_get($component, $property);
            $response = Mockery::mock(EHealthResponse::class);
            $response->shouldReceive('validate')->once()->andReturn(new Districts($records));
            $api = Mockery::mock(AddressApi::class);
            $api->shouldReceive('getDistricts')->once()
                ->with(['name' => 'Бучанський', 'region' => 'КИЇВСЬКА'])->andReturn($response);
            $api->shouldNotReceive('getSettlementsByDistrict');
            $this->expectNameSearch($api);
            $this->instance(AddressApi::class, $api);

            $returned = $component->updateSettlement($property, $results, 'Ірп', self::DISTRICT_ID);

            $this->assertCount(1, $returned);
            $this->assertSame(self::OTHER_DISTRICT_ID, $returned[0]['districtId']);
            $this->assertSame('Бучанський', $returned[0]['region']);
            $this->assertSame('КИЇВСЬКА', $returned[0]['area']);
            $this->assertSame($address, data_get($component, $property));
            $this->assertSame($returned, array_map(fn($option): array => $option->all(), data_get($component, $results)));
        }
    }

    #[DataProvider('addressContexts')]
    public function test_confirmed_district_uses_registry_names_for_scoped_results(string $property, string $results): void
    {
        $component = $this->addressComponent($property);
        data_set($component, $property . '.area', ' київська ');
        data_set($component, $property . '.region', ' бучанський ');
        $districtResponse = Mockery::mock(EHealthResponse::class);
        $districtResponse->shouldReceive('validate')->once()->andReturn(new Districts([
            ['id' => self::DISTRICT_ID, 'district' => 'БУЧАНСЬКИЙ', 'region' => 'КИЇВСЬКА'],
        ]));
        $settlementResponse = Mockery::mock(EHealthResponse::class);
        $settlementResponse->shouldReceive('validate')->once()->andReturn(new Settlements([
            ['id' => 'settlement-id', 'settlement_name' => 'ІРПІНЬ'],
        ]));
        $api = Mockery::mock(AddressApi::class);
        $api->shouldReceive('getDistricts')->once()
            ->with(['name' => 'бучанський', 'region' => 'київська'])->andReturn($districtResponse);
        $api->shouldReceive('getSettlementsByDistrict')->once()
            ->with(self::DISTRICT_ID, ['name' => 'Ірп'])->andReturn($settlementResponse);
        $api->shouldNotReceive('getSettlements');
        $this->instance(AddressApi::class, $api);

        $returned = $component->updateSettlement($property, $results, 'Ірп', strtoupper(self::DISTRICT_ID));

        $this->assertCount(1, $returned);
        $this->assertSame(self::DISTRICT_ID, $returned[0]['districtId']);
        $this->assertSame('БУЧАНСЬКИЙ', $returned[0]['region']);
        $this->assertSame('КИЇВСЬКА', $returned[0]['area']);
    }

    #[DataProvider('addressContexts')]
    public function test_district_verification_failure_leaves_name_search_available(string $property, string $results): void
    {
        foreach ([EHealthConnectionException::class, EHealthValidationException::class] as $exceptionClass) {
            $component = $this->addressComponent($property);
            $exception = Mockery::mock($exceptionClass);
            $exception->shouldReceive('handle')->once()->with('Error when verifying settlement search district');
            $api = Mockery::mock(AddressApi::class);
            $api->shouldReceive('getDistricts')->once()
                ->with(['name' => 'Бучанський', 'region' => 'КИЇВСЬКА'])->andThrow($exception);
            $api->shouldNotReceive('getSettlementsByDistrict');
            $this->expectNameSearch($api);
            $this->instance(AddressApi::class, $api);

            $returned = $component->updateSettlement($property, $results, 'Ірп', self::DISTRICT_ID);

            $this->assertCount(1, $returned);
            $this->assertSame(self::OTHER_DISTRICT_ID, $returned[0]['districtId']);
        }
    }

    public function test_an_invalid_district_uuid_uses_name_search_without_a_verification_request(): void
    {
        $component = $this->addressComponent('address');
        $api = Mockery::mock(AddressApi::class);
        $api->shouldNotReceive('getDistricts', 'getSettlementsByDistrict');
        $this->expectNameSearch($api);
        $this->instance(AddressApi::class, $api);

        $returned = $component->updateSettlement('address', 'settlements', 'Ірп', 'invalid-district-id');

        $this->assertCount(1, $returned);
        $this->assertSame(self::OTHER_DISTRICT_ID, $returned[0]['districtId']);
    }

    public function test_a_manual_district_ignores_a_supplied_uuid_and_searches_by_area_only(): void
    {
        $component = $this->addressComponent('address');
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Settlements());
        $api = Mockery::mock(AddressApi::class);
        $api->shouldNotReceive('getDistricts', 'getSettlementsByDistrict');
        $api->shouldReceive('getSettlements')->once()
            ->with(['name' => 'Ірп', 'region' => 'КИЇВСЬКА'])->andReturn($response);
        $this->instance(AddressApi::class, $api);

        $this->assertSame([], $component->updateSettlement('address', 'settlements', 'Ірп', self::DISTRICT_ID, true));
    }

    public static function addressContexts(): iterable
    {
        yield 'residence' => ['address', 'settlements'];
        yield 'reception' => ['receptionAddress', 'receptionSettlements'];
        yield 'indexed' => ['addresses.1', 'settlements.1'];
    }

    protected function addressComponent(string $property): Component
    {
        $component = new class extends Component
        {
            use AddressSearch;
            use ReceptionAddressSearch;

            public array $addresses = [];
        };
        data_set($component, $property, ['area' => 'КИЇВСЬКА', 'region' => 'Бучанський']);

        return $component;
    }

    protected function expectNameSearch(Mockery\MockInterface $api): void
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(new Settlements([
            [
                'id' => 'settlement-id', 'name' => 'ІРПІНЬ', 'district_id' => self::OTHER_DISTRICT_ID,
                'district' => 'Бучанський', 'region' => 'КИЇВСЬКА',
            ],
        ]));
        $api->shouldReceive('getSettlements')->once()
            ->with(['name' => 'Ірп', 'region' => 'КИЇВСЬКА', 'district' => 'Бучанський'])->andReturn($response);
    }
}
