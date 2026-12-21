<?php

declare(strict_types=1);

namespace Tests\Feature\Party;

use App\Classes\eHealth\Api\Employee as EmployeeApi;
use App\Classes\eHealth\Api\Party as PartyApi;
use App\Enums\User\Role;
use App\Livewire\Party\PartyVerificationIndex;
use App\Livewire\Party\PartyVerify;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Policies\PartyPolicy;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * Verification list and details of parties that are known to eHealth and have no local record.
 * Only the eHealth HTTP responses are faked.
 */
class PartyWithoutLocalRecordTest extends TestCase
{
    use DatabaseTransactions;

    protected LegalEntity $legalEntity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->legalEntity = LegalEntity::factory()->create();
        $this->actingAs($this->userWithRole($this->legalEntity, Role::HR));
        $this->withSession([config('ehealth.api.oauth.bearer_token') => 'test-token']);
    }

    public function test_list_with_local_parties_does_not_request_employees(): void
    {
        $party = $this->localParty($this->legalEntity);
        $this->fakeEHealth([$party->uuid], fn () => $this->fail('Employees were requested'));

        $this->listPage()
            ->assertSee($party->fullName)
            ->assertSee(route('party.verification.show', [$this->legalEntity->id, $party->id]));

        $this->assertCount(0, $this->employeeRequests());
    }

    public function test_single_missing_party_takes_one_request_by_its_id_and_is_not_stored(): void
    {
        $local = $this->localParty($this->legalEntity);
        $uuid = (string) Str::uuid();
        $this->fakeEHealth([$local->uuid, $uuid], fn () => $this->employeesResponse([$uuid => 'Відсутня'], 1, 1));
        $before = Party::count();

        $this->listPage()
            ->assertSee($local->fullName)
            ->assertSee('Відсутня Особа Тестівна')
            ->assertSee(route('party.verification.show-by-uuid', [$this->legalEntity->id, $uuid]));

        $this->assertCount(1, $this->employeeRequests());
        $this->assertSame($uuid, $this->employeeRequests()->first()['party_id']);
        $this->assertSame($this->legalEntity->uuid, $this->employeeRequests()->first()['legal_entity_id']);
        $this->assertSame($before, Party::count());
        $this->assertFalse(Party::whereUuid($uuid)->exists());
    }

    public function test_two_positions_of_one_missing_party_take_one_request_by_its_id(): void
    {
        $uuid = (string) Str::uuid();
        $this->fakeEHealth([$uuid, $uuid], fn () => $this->employeesResponse([$uuid => 'Відсутня'], 1, 1));

        $this->listPage()->assertSee('Відсутня Особа Тестівна');

        $this->assertCount(1, $this->employeeRequests());
        $this->assertSame($uuid, $this->employeeRequests()->first()['party_id']);
    }

    public function test_several_missing_parties_take_one_list_request(): void
    {
        [$first, $second] = [(string) Str::uuid(), (string) Str::uuid()];
        $this->fakeEHealth([$first, $second], fn () => $this->employeesResponse([$first => 'Перша', $second => 'Друга'], 1, 1));

        $this->listPage()->assertSee('Перша Особа Тестівна')->assertSee('Друга Особа Тестівна');

        $this->assertCount(1, $this->employeeRequests());
        $this->assertArrayNotHasKey('party_id', $this->employeeRequests()->first());
    }

    public function test_missing_parties_of_a_large_legal_entity_take_one_request(): void
    {
        [$first, $second] = [(string) Str::uuid(), (string) Str::uuid()];
        $this->fakeEHealth([$first, $second], fn () => $this->employeesResponse([$first => 'Перша'], 1, 4));

        $this->listPage()
            ->assertSee('Перша Особа Тестівна')
            ->assertSee($second)
            ->assertSee(route('party.verification.show-by-uuid', [$this->legalEntity->id, $second]));

        $this->assertCount(1, $this->employeeRequests());
    }

    public function test_list_stays_available_when_the_names_request_fails(): void
    {
        $failures = [
            'server error' => fn () => Http::response(['error' => ['message' => 'down']], 500),
            'forbidden' => fn () => Http::response(['error' => ['message' => 'forbidden']], 403),
            'rate limit' => fn () => Http::response(['error' => ['message' => 'too many requests']], 429),
            'validation' => fn () => Http::response(['error' => ['invalid' => []]], 422),
            'no connection' => fn () => throw new ConnectionException('timeout'),
            'malformed' => fn () => Http::response(['data' => [['id' => 'not-a-uuid']], 'paging' => ['page_number' => 1, 'total_pages' => 1]]),
        ];

        foreach ($failures as $name => $failure) {
            $local = $this->localParty($this->legalEntity);
            $uuid = (string) Str::uuid();
            $this->fakeEHealth([$local->uuid, $uuid], $failure);

            $html = $this->listPage()->assertOk()->html();

            $this->assertStringContainsString($local->fullName, $html, $name);
            $this->assertStringContainsString($uuid, $html, $name);
            $this->assertStringContainsString(route('party.verification.show-by-uuid', [$this->legalEntity->id, $uuid]), $html, $name);
        }
    }

    public function test_party_stored_only_in_another_legal_entity_opens_by_uuid(): void
    {
        $party = $this->localParty(LegalEntity::factory()->create());
        $this->fakeEHealth([$party->uuid], fn () => $this->employeesResponse([$party->uuid => 'Сумісник'], 1, 1));

        $this->listPage()
            ->assertSee('Сумісник Особа Тестівна')
            ->assertSee(route('party.verification.show-by-uuid', [$this->legalEntity->id, $party->uuid]))
            ->assertDontSee(route('party.verification.show', [$this->legalEntity->id, $party->id]));
    }

    public function test_details_open_by_uuid(): void
    {
        $uuid = (string) Str::uuid();
        $this->fakeEHealth([], fn () => $this->employeesResponse([$uuid => 'Відсутня'], 1, 1));

        $this->detailsPage($uuid)->assertOk()->assertSee('Відсутня Особа Тестівна')->assertSet('partyUuid', $uuid);

        $this->assertSame($uuid, $this->employeeRequests()->first()['party_id']);
        $this->assertSame($this->legalEntity->uuid, $this->employeeRequests()->first()['legal_entity_id']);
        $this->assertFalse(Party::whereUuid($uuid)->exists());
    }

    public function test_details_of_a_party_without_positions_in_the_legal_entity_are_not_found(): void
    {
        $this->fakeEHealth([], fn () => $this->employeesResponse([], 1, 1));
        $this->withoutExceptionHandling();
        $this->expectException(NotFoundHttpException::class);

        $this->detailsPage((string) Str::uuid());
    }

    public function test_details_return_to_the_list_when_ehealth_fails(): void
    {
        $this->fakeEHealth([], fn () => Http::response(['error' => ['message' => 'down']], 500));

        $this->detailsPage((string) Str::uuid())
            ->assertRedirect(route('party.verification.index', ['legalEntity' => $this->legalEntity->id]));

        $this->assertSame(__('party_verification.messages.load_failed'), session('error'));
        Http::assertSentCount(1);
    }

    public function test_death_status_is_updated_without_a_local_record(): void
    {
        $uuid = (string) Str::uuid();
        $this->fakeEHealth([], fn () => $this->employeesResponse([$uuid => 'Відсутня'], 1, 1), 'NOT_VERIFIED');
        $before = Party::count();

        $this->detailsPage($uuid)
            ->call('checkAndOpenModal')
            ->assertSet('showUpdateModal', true)
            ->set('reason', 'MANUAL_NO_DEATH_RECORD')
            ->call('updateStatus')
            ->assertHasNoErrors()
            ->assertSet('showUpdateModal', false);

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'PATCH'
            && str_contains($request->url(), $uuid)
            && $request->data() === ['dracs_death' => ['verification_status' => 'VERIFIED', 'verification_reason' => 'MANUAL_NO_DEATH_RECORD']]);
        $this->assertSame($before, Party::count());
    }

    public function test_update_is_not_sent_when_the_position_is_no_longer_confirmed(): void
    {
        $answers = [
            'no positions' => fn () => $this->employeesResponse([], 1, 1),
            'server error' => fn () => Http::response(['error' => ['message' => 'down']], 500),
        ];

        foreach ($answers as $name => $answer) {
            $uuid = (string) Str::uuid();
            $isOpened = false;
            $this->fakeEHealth([], function () use ($uuid, $answer, &$isOpened) {
                return $isOpened ? $answer() : $this->employeesResponse([$uuid => 'Відсутня'], 1, 1);
            }, 'NOT_VERIFIED');
            $page = $this->detailsPage($uuid)->set('reason', 'MANUAL_NO_DEATH_RECORD');
            $isOpened = true;

            $page->call('updateStatus');

            $this->assertCount(2, $this->employeeRequests(), $name);
            Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PATCH');
        }
    }

    public function test_update_opened_by_uuid_changes_the_stored_status(): void
    {
        $party = $this->localParty($this->legalEntity);
        $other = $this->localParty($this->legalEntity);
        $this->fakeEHealth([], fn () => $this->employeesResponse([$party->uuid => 'Відсутня'], 1, 1), 'NOT_VERIFIED');

        $this->detailsPage($party->uuid)
            ->set('reason', 'MANUAL_NO_DEATH_RECORD')
            ->call('updateStatus')
            ->assertHasNoErrors();

        $this->assertSame('NOT_VERIFIED', $party->fresh()->verificationStatus);
        $this->assertNull($other->fresh()->verificationStatus);
    }

    public function test_details_page_stays_available_when_the_verification_details_request_fails(): void
    {
        $failures = [
            'server error' => fn () => Http::response(['error' => ['message' => 'down']], 500),
            'no connection' => fn () => throw new ConnectionException('timeout'),
            'malformed' => fn () => Http::response(['data' => ['details' => 'not-an-array']]),
        ];

        foreach ($failures as $name => $failure) {
            $uuid = (string) Str::uuid();
            $this->fakeEHealth([], fn () => $this->employeesResponse([$uuid => 'Відсутня'], 1, 1), party: $failure);

            $this->detailsPage($uuid)
                ->assertOk()
                ->assertSee('Відсутня Особа Тестівна')
                ->assertSet('verificationDetails', [])
                ->assertSee(__('forms.verification_details_not_loaded'));
        }
    }

    public function test_update_reports_a_lost_connection(): void
    {
        $uuid = (string) Str::uuid();
        $details = ['verification_status' => 'NOT_VERIFIED', 'details' => array_fill_keys(['drfo', 'dracs_death', 'mvs_passport', 'dms_passport', 'dracs_name_change'], ['verification_status' => 'NOT_VERIFIED'])];
        $this->fakeEHealth([], fn () => $this->employeesResponse([$uuid => 'Відсутня'], 1, 1), party: fn (Request $request) => $request->method() === 'PATCH'
            ? throw new ConnectionException('timeout')
            : Http::response(['data' => $details]));

        $this->detailsPage($uuid)
            ->set('reason', 'MANUAL_NO_DEATH_RECORD')
            ->call('updateStatus')
            ->assertDispatched('flashMessage', fn (string $event, array $params): bool => ($params[0]['message'] ?? $params['message'] ?? null) === __('messages.connection_exception'))
            ->assertDispatched('status-updated-close-modal');
    }

    public function test_party_uuid_can_not_be_replaced_from_the_browser(): void
    {
        $uuid = (string) Str::uuid();
        $this->fakeEHealth([], fn () => $this->employeesResponse([$uuid => 'Відсутня'], 1, 1));
        $page = $this->detailsPage($uuid);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $page->set('partyUuid', (string) Str::uuid());
    }

    public function test_update_without_a_local_party_keeps_the_role_check(): void
    {
        $policy = new PartyPolicy();

        $this->assertTrue($policy->updateVerification($this->userWithRole($this->legalEntity, Role::HR), null)->allowed());
        $this->assertSame(404, $policy->updateVerification($this->userWithRole($this->legalEntity, Role::DOCTOR), null)->status());
        $this->assertSame(404, $policy->viewAnyVerification($this->userWithRole($this->legalEntity, Role::DOCTOR))->status());
    }

    protected function listPage(): Testable
    {
        return Livewire::test(PartyVerificationIndex::class, ['legalEntity' => $this->legalEntity]);
    }

    protected function detailsPage(string $uuid): Testable
    {
        return Livewire::test(PartyVerify::class, ['legalEntity' => $this->legalEntity, 'partyUuid' => $uuid]);
    }

    protected function localParty(LegalEntity $legalEntity): Party
    {
        $party = Party::factory()->create(['last_name' => 'Локальна' . Str::random(6), 'first_name' => 'Особа']);
        Employee::factory()->for($party)->for(Division::factory()->for($legalEntity))->create();

        return $party;
    }

    /**
     * Fakes the verification list and details and passes the employee list query to the given callback.
     *
     * @param  list<string>  $partyUuids
     * @param  Closure  $employees
     * @param  string  $deathStatus
     * @param  Closure|null  $party  Response to the party verification details and update requests.
     * @return void
     */
    protected function fakeEHealth(array $partyUuids, Closure $employees, string $deathStatus = 'VERIFICATION_NEEDED', ?Closure $party = null): void
    {
        Http::swap(new HttpFactory());
        $directions = ['drfo', 'dracs_death', 'mvs_passport', 'dms_passport', 'dracs_name_change'];
        $details = [
            'verification_status' => $deathStatus,
            'details' => array_fill_keys($directions, ['verification_status' => $deathStatus]),
        ];

        Http::fake(function (Request $request) use ($partyUuids, $employees, $details, $party) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return match (true) {
                $path === '/api/parties/verifications' => Http::response([
                    'data' => array_map(static fn (string $uuid): array => [
                        'employee_id' => (string) Str::uuid(),
                        'party_id' => $uuid,
                        ...$details,
                    ], $partyUuids),
                    'paging' => ['page_number' => 1, 'total_pages' => 1, 'total_entries' => count($partyUuids)],
                ]),
                $path === '/api/employees' => $employees($query),
                default => $party ? $party($request) : Http::response(['data' => $details]),
            };
        });

        $factory = Http::getFacadeRoot();
        $stubs = (fn () => $this->stubCallbacks)->call($factory);

        foreach ([EmployeeApi::class, PartyApi::class] as $client) {
            $this->app->bind($client, static fn () => (new $client($factory))->stub($stubs));
        }
    }

    /**
     * @param  array<string, string>  $lastNames  Last names keyed by party uuid.
     */
    protected function employeesResponse(array $lastNames, int $page, int $totalPages)
    {
        return Http::response([
            'data' => array_map(static fn (string $uuid, string $lastName): array => [
                'id' => (string) Str::uuid(),
                'status' => 'APPROVED',
                'position' => 'P1',
                'employee_type' => 'DOCTOR',
                'start_date' => '2024-01-01T00:00:00Z',
                'party' => ['id' => $uuid, 'first_name' => 'Особа', 'last_name' => $lastName, 'second_name' => 'Тестівна', 'no_tax_id' => false],
            ], array_keys($lastNames), $lastNames),
            'paging' => ['page_number' => $page, 'page_size' => 300, 'total_pages' => $totalPages, 'total_entries' => count($lastNames)],
        ]);
    }

    /**
     * @return Collection<int, array<string, string>> Query parameters of the sent employee list requests.
     */
    protected function employeeRequests(): Collection
    {
        return Http::recorded(static fn (Request $request): bool => parse_url($request->url(), PHP_URL_PATH) === '/api/employees')
            ->map(static function (array $pair): array {
                parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

                return $query;
            })
            ->values();
    }
}
