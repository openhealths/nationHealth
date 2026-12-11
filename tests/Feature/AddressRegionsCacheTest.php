<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Classes\eHealth\Api\Address as AddressApi;
use App\Classes\eHealth\Api\Responses\Collections\Addresses\Regions;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Services\Dictionary\Collections\BasicDictionaryCollection;
use App\Services\Dictionary\DictionaryManager;
use App\Traits\Addresses\AddressSearch;
use App\View\Components\Forms\AddressesReception;
use App\View\Components\Forms\AddressesSearch;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Component;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class AddressRegionsCacheTest extends TestCase
{
    protected const string AREA_ID = '1718a2a9-46cb-4f53-a3eb-2b341f7bb034';

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array', 'ehealth.api.domain' => 'https://addresses.test']);
        $this->mock(DictionaryManager::class)->shouldReceive('basics')->andReturn(new BasicDictionaryCollection());
    }

    #[DataProvider('loadingOrders')]
    public function test_forms_and_uuid_checks_share_the_directory_across_api_instances(bool $formFirst): void
    {
        $regionRequests = 0;
        $districtRequests = 0;
        $this->fakeAddressApi(function (Request $request) use (&$regionRequests, &$districtRequests) {
            if (str_contains($request->url(), '/regions?')) {
                $regionRequests++;

                return Http::response(['data' => [['id' => self::AREA_ID, 'name' => 'КИЇВСЬКА']]]);
            }

            if (str_contains($request->url(), '/regions/' . self::AREA_ID . '/districts?')) {
                $districtRequests++;

                return Http::response(['data' => [['id' => 'district-id', 'district' => 'БУЧАНСЬКИЙ']]]);
            }

            return null;
        });

        if ($formFirst) {
            $this->assertFormRegions('КИЇВСЬКА');
        }

        foreach (['Буч', 'Бучан'] as $query) {
            $component = new class extends Component
            {
                use AddressSearch;
            };
            $component->address = ['area' => 'КИЇВСЬКА'];

            $results = $component->updateRegion('address', 'districts', $query, self::AREA_ID);

            $this->assertCount(1, $results);
            $this->assertSame(self::AREA_ID, $results[0]['areaId']);
            $this->assertSame('КИЇВСЬКА', $results[0]['area']);
        }

        $this->assertFormRegions('КИЇВСЬКА');
        $this->assertSame(1, $regionRequests);
        $this->assertSame(2, $districtRequests);
    }

    public static function loadingOrders(): array
    {
        return ['form first' => [true], 'UUID check first' => [false]];
    }

    public function test_forms_reload_the_directory_after_24_hours(): void
    {
        $requests = 0;
        $this->fakeAddressApi(function () use (&$requests) {
            $requests++;

            return Http::response(['data' => [[
                'id' => self::AREA_ID, 'name' => $requests === 1 ? 'КИЇВСЬКА' : 'ЛЬВІВСЬКА',
            ]]]);
        });

        $this->assertFormRegions('КИЇВСЬКА');
        $this->travel(23)->hours();
        $this->assertFormRegions('КИЇВСЬКА');
        $this->assertSame(1, $requests);

        $this->travel(2)->hours();
        $this->assertFormRegions('ЛЬВІВСЬКА');
        $this->assertSame(2, $requests);
    }

    public function test_different_ehealth_domains_have_separate_directories(): void
    {
        $requests = 0;
        $this->fakeAddressApi(function (Request $request) use (&$requests) {
            $requests++;

            return Http::response(['data' => [[
                'id' => self::AREA_ID,
                'name' => str_contains($request->url(), 'other-addresses.test') ? 'ЛЬВІВСЬКА' : 'КИЇВСЬКА',
            ]]]);
        });

        $this->assertFormRegions('КИЇВСЬКА');
        config(['ehealth.api.domain' => 'https://other-addresses.test']);
        $this->assertFormRegions('ЛЬВІВСЬКА');
        config(['ehealth.api.domain' => 'https://addresses.test']);
        $this->assertFormRegions('КИЇВСЬКА');
        $this->assertSame(2, $requests);
    }

    public function test_the_directory_loads_50_records_in_one_request(): void
    {
        $requests = [];
        $this->fakeAddressApi(function (Request $request) use (&$requests) {
            $requests[] = [(int) $request['page'], (int) $request['page_size']];

            return Http::response([
                'data' => array_map(
                    static fn (int $index): array => ['id' => "area-$index", 'region' => "Область $index"],
                    range(1, 50),
                ),
                'paging' => ['page_number' => 1, 'total_pages' => 1],
            ]);
        });

        $regions = $this->cachedRegions();
        $this->assertCount(50, $regions);
        $this->assertSame('area-50', $regions[49]->get('id'));
        $regions[0]->put('region', 'Змінена назва');

        $cachedRegions = $this->cachedRegions();
        $this->assertCount(50, $cachedRegions);
        $this->assertSame('Область 1', $cachedRegions[0]->get('region'));
        $this->assertSame([[1, 50]], $requests);
    }

    #[DataProvider('failedRequests')]
    public function test_failed_requests_are_not_cached_and_loading_can_be_retried(string $failure): void
    {
        $requests = 0;
        $this->fakeAddressApi(function () use (&$requests, $failure) {
            $requests++;

            if ($requests === 1) {
                if ($failure === 'connection') {
                    throw new ConnectionException('Address registry unavailable');
                }

                return Http::response(['data' => [['name' => 'Missing UUID']]]);
            }

            return Http::response(['data' => [['id' => self::AREA_ID, 'name' => 'КИЇВСЬКА']]]);
        });

        try {
            $this->cachedRegions();
            $this->fail('A failed directory request must throw before caching any records.');
        } catch (EHealthException|EHealthConnectionException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }

        $this->assertFormRegions('КИЇВСЬКА');
        $this->assertSame(2, $requests);
    }

    public static function failedRequests(): array
    {
        return ['connection failure' => ['connection'], 'validation failure' => ['validation']];
    }

    protected function fakeAddressApi(Closure $response): void
    {
        $this->app->bind(AddressApi::class, static fn(): AddressApi => new AddressApi()->preventStrayRequests()->stub($response));
    }

    protected function cachedRegions(): Regions
    {
        return new ReflectionMethod(AddressesSearch::class, 'getCachedRegions')->invoke(null);
    }

    protected function assertFormRegions(string $name): void
    {
        $expected = [['id' => self::AREA_ID, 'name' => $name]];
        $this->assertSame($expected, new AddressesSearch([], [], [], [], '')->regions);
        $this->assertSame($expected, new AddressesReception([], [], [], [], '')->regions);
    }
}
