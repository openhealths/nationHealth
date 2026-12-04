<?php

declare(strict_types=1);

namespace Tests\Feature\HealthcareService;

use App\Enums\HealthcareService\Status;
use App\Enums\User\Role;
use App\Livewire\Division\HealthcareService\HealthcareServiceIndex;
use App\Models\Division;
use App\Models\HealthcareService;
use App\Models\LegalEntity;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Http\Client\Request;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\Concerns\RefreshInstalledDatabase;
use Tests\TestCase;

/**
 * The list of healthcare services: the stored ones, and the ones a search finds in eHealth by the filters.
 *
 * Only eHealth is faked. The tests go in through the page and check the request sent to eHealth and the services
 * the page gets from its answer.
 */
class HealthcareServiceListTest extends TestCase
{
    use MocksBasicDictionaries;
    use PreparesHealthcareServiceTests;
    use RefreshInstalledDatabase;
    use WithFaker;

    /**
     * Each filter goes to eHealth as its parameter, the division by its uuid.
     *
     * @return void
     */
    public function test_search_sends_the_filters_as_ehealth_parameters(): void
    {
        config(['pagination.per_page' => 2]);
        $legalEntity = LegalEntity::factory()->create();
        $division = Division::factory()->for($legalEntity)->create();
        $eHealth = HealthcareServiceApiFake::respond(200, $this->ehealthListResponse([]));

        $this->listPage($legalEntity)
            ->set('filterDivision', $division->id)
            ->set('filterSpecialityType', 'FAMILY_DOCTOR')
            ->set('filterProvidingCondition', 'OUTPATIENT')
            ->set('filterCategory', 'PHARMACY_DRUGS')
            ->set('filterType', 'SALE')
            ->set('filterStatus', Status::INACTIVE->value)
            ->call('search');

        $this->assertCount(1, $eHealth->receivedRequests);
        $this->assertSame([
            'category' => 'PHARMACY_DRUGS',
            'division_id' => $division->uuid,
            'page' => '1',
            'page_size' => '2',
            'providing_condition' => 'OUTPATIENT',
            'speciality_type' => 'FAMILY_DOCTOR',
            'status' => 'INACTIVE',
            'type' => 'SALE',
        ], $this->queryParameters($eHealth->receivedRequests[0]));
    }

    /**
     * A search shows the services eHealth returns with the values from eHealth and stores nothing. A draft isn't in
     * eHealth, so a search doesn't show it.
     *
     * @return void
     */
    public function test_search_shows_services_from_ehealth_without_storing_them(): void
    {
        $legalEntity = LegalEntity::factory()->create();
        $division = Division::factory()->for($legalEntity)->create();
        $storedService = HealthcareService::factory()->for($division)->create();
        HealthcareService::factory()->for($division)->draft()->create();
        $notStoredUuid = $this->faker->uuid();
        HealthcareServiceApiFake::respond(200, $this->ehealthListResponse([
            $this->ehealthHealthcareService($legalEntity, $division, [
                'id' => $storedService->uuid,
                'status' => Status::INACTIVE->value,
                'is_active' => false,
            ]),
            $this->ehealthHealthcareService($legalEntity, $division, ['id' => $notStoredUuid]),
        ]));

        $services = $this->listPage($legalEntity)
            ->call('search')
            ->viewData('healthcareServices');

        $this->assertSame([$storedService->uuid, $notStoredUuid], $services->pluck('uuid')->all());
        $this->assertSame([Status::INACTIVE->value, Status::ACTIVE->value], $services->pluck('status')->all());

        $storedService->refresh();
        $this->assertSame(Status::ACTIVE, $storedService->status);
        $this->assertDatabaseCount('healthcare_services', 2);
    }

    /**
     * A found service that is stored offers the actions on its stored record.
     *
     * @return void
     */
    public function test_found_service_that_is_stored_offers_its_actions(): void
    {
        $legalEntity = LegalEntity::factory()->create();
        $division = Division::factory()->for($legalEntity)->create();
        $storedService = HealthcareService::factory()->for($division)->create();
        HealthcareServiceApiFake::respond(200, $this->ehealthListResponse([
            $this->ehealthHealthcareService($legalEntity, $division, ['id' => $storedService->uuid]),
        ]));

        $this->listPage($legalEntity)
            ->call('search')
            ->assertSeeHtml(route('healthcare-services.show', [$legalEntity, $division, $storedService->id]));
    }

    /**
     * Opening a found service that isn't stored gets it from eHealth, stores it in its division and opens its page.
     *
     * @return void
     */
    public function test_opening_a_found_service_stores_it_and_opens_its_page(): void
    {
        $legalEntity = LegalEntity::factory()->create();
        $division = Division::factory()->for($legalEntity)->create();
        $uuid = $this->faker->uuid();
        $eHealth = HealthcareServiceApiFake::respond(200, [
            'data' => $this->ehealthHealthcareService($legalEntity, $division, ['id' => $uuid]),
        ]);

        $listPage = $this->listPage($legalEntity)->call('syncByUuid', $uuid, 'show');

        $this->assertCount(1, $eHealth->receivedRequests);
        $this->assertStringEndsWith("/api/healthcare_services/$uuid", $eHealth->receivedRequests[0]->url());

        $storedService = HealthcareService::whereUuid($uuid)->sole();
        $this->assertSame($division->id, $storedService->divisionId);
        $listPage->assertRedirect(route('healthcare-services.show', [$legalEntity, $division, $storedService->id]));
    }

    /**
     * A status change of a found service that isn't stored stores it first and goes on with the id of the stored
     * record, which the confirmation is opened with, without leaving the list.
     *
     * @return void
     */
    public function test_status_change_of_a_found_service_gets_the_id_of_its_stored_record(): void
    {
        $legalEntity = LegalEntity::factory()->create();
        $division = Division::factory()->for($legalEntity)->create();
        $uuid = $this->faker->uuid();
        HealthcareServiceApiFake::respond(200, [
            'data' => $this->ehealthHealthcareService($legalEntity, $division, ['id' => $uuid]),
        ]);

        $listPage = $this->listPage($legalEntity)->call('syncByUuid', $uuid);

        $listPage->assertReturned(HealthcareService::whereUuid($uuid)->sole()->id)
            ->assertNoRedirect();
    }

    /**
     * The next page is requested from eHealth, and a search without filters sends only the page.
     *
     * @return void
     */
    public function test_next_page_is_requested_from_ehealth(): void
    {
        config(['pagination.per_page' => 2]);
        $legalEntity = LegalEntity::factory()->create();
        $division = Division::factory()->for($legalEntity)->create();
        $eHealth = HealthcareServiceApiFake::respond(200, $this->ehealthListResponse(
            [$this->ehealthHealthcareService($legalEntity, $division)],
            totalEntries: 3,
        ));

        $this->listPage($legalEntity)
            ->call('search')
            ->call('nextPage');

        $this->assertCount(2, $eHealth->receivedRequests);
        $this->assertSame(['page' => '2', 'page_size' => '2'], $this->queryParameters($eHealth->receivedRequests[1]));
    }

    /**
     * Resetting the filters ends the search: the page shows the stored services again, drafts included, without
     * another request to eHealth.
     *
     * @return void
     */
    public function test_reset_returns_to_stored_services(): void
    {
        $legalEntity = LegalEntity::factory()->create();
        $division = Division::factory()->for($legalEntity)->create();
        $storedService = HealthcareService::factory()->for($division)->create();
        $draft = HealthcareService::factory()->for($division)->draft()->create();
        $eHealth = HealthcareServiceApiFake::respond(200, $this->ehealthListResponse([
            $this->ehealthHealthcareService($legalEntity, $division, ['id' => $storedService->uuid]),
        ]));

        $services = $this->listPage($legalEntity)
            ->call('search')
            ->call('resetFilters')
            ->viewData('healthcareServices');

        $this->assertCount(1, $eHealth->receivedRequests);
        $this->assertSame([$storedService->id, $draft->id], $services->pluck('id')->sort()->values()->all());
    }

    /**
     * A response that doesn't match the eHealth contract shows an error and no services, not the stored ones.
     *
     * @return void
     */
    public function test_invalid_ehealth_response_shows_an_error_instead_of_services(): void
    {
        $legalEntity = LegalEntity::factory()->create();
        $division = Division::factory()->for($legalEntity)->create();
        HealthcareService::factory()->for($division)->create();
        $serviceWithoutStatus = $this->ehealthHealthcareService($legalEntity, $division);
        unset($serviceWithoutStatus['status']);
        HealthcareServiceApiFake::respond(200, $this->ehealthListResponse([$serviceWithoutStatus]));

        $listPage = $this->listPage($legalEntity);
        $this->travel(1)->seconds();

        $listPage->call('search')
            ->assertSee(__('healthcare-services.error.search_failed'));

        $this->assertTrue($listPage->viewData('healthcareServices')->isEmpty());
    }

    /**
     * Cache the dictionaries the page uses.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->mockBasicDictionaries();
    }

    /**
     * The list page opened by the owner of the legal entity.
     *
     * @param  LegalEntity  $legalEntity
     * @return Testable
     */
    protected function listPage(LegalEntity $legalEntity): Testable
    {
        return Livewire::actingAs($this->userWithRole($legalEntity, Role::OWNER))
            ->test(HealthcareServiceIndex::class, ['legalEntity' => $legalEntity]);
    }

    /**
     * Response of the eHealth list of healthcare services with the given services on its first page.
     *
     * @param  array  $healthcareServices
     * @param  int|null  $totalEntries  Number of services on all pages, the services given by default
     * @return array
     */
    protected function ehealthListResponse(array $healthcareServices, ?int $totalEntries = null): array
    {
        return [
            'data' => $healthcareServices,
            'paging' => [
                'page_number' => 1,
                'page_size' => 50,
                'total_entries' => $totalEntries ?? count($healthcareServices),
                'total_pages' => 1,
            ],
        ];
    }

    /**
     * Query parameters of the request, sorted by name.
     *
     * @param  Request  $request
     * @return array
     */
    protected function queryParameters(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        ksort($query);

        return $query;
    }
}
