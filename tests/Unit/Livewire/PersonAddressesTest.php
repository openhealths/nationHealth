<?php

declare(strict_types=1);

namespace Tests\Unit\Livewire;

use App\Livewire\Person\PersonCreate;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class PersonAddressesTest extends TestCase
{
    public function test_removing_the_first_address_keeps_the_other_address_and_its_bindings(): void
    {
        $component = new PersonCreate();
        $boryspil = [
            'country' => 'UA', 'type' => '', 'area' => 'КИЇВСЬКА', 'region' => 'БОРИСПІЛЬСЬКИЙ',
            'settlement' => 'БОРИСПІЛЬ', 'settlementType' => 'CITY', 'settlementId' => 'boryspil-id',
            'streetType' => 'STREET', 'street' => 'Київський Шлях', 'building' => '1', 'zip' => '08300',
        ];
        $component->addresses = [
            ['area' => 'ЛЬВІВСЬКА', 'settlement' => 'ЛЬВІВ', 'settlementId' => 'lviv-id'],
            $boryspil,
        ];
        $component->districts = [['lviv-district'], ['boryspil-district']];
        $component->settlements = [['lviv-city'], ['boryspil-city']];
        $component->streets = [['lviv-street'], ['boryspil-street']];
        $component->exactSettlementMatches = [true, false];

        $component->removeAddress(0);
        $component->dehydrate();

        $this->assertSame([1 => $boryspil], $component->addresses);
        $this->assertSame([1 => ['boryspil-district']], $component->districts);
        $this->assertSame([1 => ['boryspil-city']], $component->settlements);
        $this->assertSame([1 => ['boryspil-street']], $component->streets);
        $this->assertSame([1 => false], $component->exactSettlementMatches);

        $component->addAddress();
        $component->dehydrate();
        $this->assertSame([1, 2], array_keys($component->addresses));
        $this->assertSame($boryspil, $component->addresses[1]);
        $this->assertSame([1 => false, 2 => false], $component->exactSettlementMatches);
        $component->exactSettlementMatches[2] = true;
        $component->removeAddress(2);
        $component->removeAddress(1);
        $this->assertSame([1 => $boryspil], $component->addresses);
        $this->assertSame([1 => false], $component->exactSettlementMatches);
        $component->addAddress();
        $component->dehydrate();
        $this->assertSame([1 => false, 3 => false], $component->exactSettlementMatches);
    }

    public function test_exact_search_flags_are_initialized_for_each_address_without_changing_existing_flags(): void
    {
        $component = new PersonCreate();
        $component->addresses = [0 => ['country' => 'UA'], 2 => ['country' => 'UA'], 4 => ['country' => 'UA']];
        $component->exactSettlementMatches = [2 => true];

        $component->dehydrate();

        $this->assertFalse($component->exactSettlementMatches[0]);
        $this->assertTrue($component->exactSettlementMatches[2]);
        $this->assertFalse($component->exactSettlementMatches[4]);
    }

    public function test_sparse_addresses_are_sent_as_a_list_and_keep_the_correct_settlement_types(): void
    {
        $component = new PersonCreate();
        $component->addresses = [
            1 => ['settlement' => 'БОРИСПІЛЬ', 'settlementType' => 'CITY'],
            3 => ['settlement' => 'ГОРА', 'settlementType' => 'VILLAGE'],
        ];
        $request = new ReflectionMethod($component, 'withoutSettlementTypes')->invoke($component, [
            'person' => ['addresses' => $component->addresses],
        ]);
        $this->assertSame([
            ['settlement' => 'БОРИСПІЛЬ'], ['settlement' => 'ГОРА'],
        ], $request['person']['addresses']);
        $this->assertTrue(array_is_list($request['person']['addresses']));

        $response = new ReflectionMethod($component, 'withSettlementTypes')->invoke($component, $request);
        $this->assertSame('CITY', $response['person']['addresses'][0]['settlement_type']);
        $this->assertSame('VILLAGE', $response['person']['addresses'][1]['settlement_type']);
        $this->assertSame([1, 3], array_keys($component->addresses));
    }
}
