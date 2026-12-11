<?php

declare(strict_types=1);

namespace Tests\Feature\Party;

use App\Classes\eHealth\Api\Party as PartyApi;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\JobStatus;
use App\Enums\Party\VerificationDirection;
use App\Enums\Party\VerificationStatus;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Jobs\PartyVerificationDetailsUpsert;
use App\Jobs\PartyVerificationSync;
use App\Livewire\Party\PartyVerificationIndex;
use App\Livewire\Party\PartyVerify;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Models\User;
use App\Models\Relations\PartyVerificationDetail;
use App\Dto\Party\Verification as VerificationData;
use App\Repositories\Repository;
use App\Services\Party\PartyVerificationBulkAccess;
use GuzzleHttp\Psr7\Response;
use ReflectionMethod;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PartyVerificationTest extends TestCase
{
    use DatabaseTransactions;

    protected function migrateDatabases(): void
    {
        $this->artisan('migrate:fresh', [
            '--path' => [
                database_path('migrations'),
                database_path('migrations/install'),
                database_path('migrations/update/0_1'),
            ],
            '--realpath' => true,
        ]);
    }

    private function grantPartyVerificationPermissions(User $user, LegalEntity $legalEntity): void
    {
        if (config('permission.teams')) {
            setPermissionsTeamId($legalEntity->id);
        }

        $user->givePermissionToParent(
            Permission::findOrCreate('party_verification:details', 'web'),
            Permission::findOrCreate('party_verification:write', 'web'),
        );
    }

    /**
     * Verification of one party with every registry, as eHealth returns it; registries not given are verified.
     *
     * @param  string  $verificationStatus
     * @param  array  $details
     * @return array
     */
    private function verification(string $verificationStatus, array $details = []): array
    {
        $defaults = collect(VerificationDirection::values())
            ->mapWithKeys(static fn (string $source): array => [
                $source => ['verification_status' => 'VERIFIED', 'verification_reason' => 'AUTO'],
            ])
            ->all();

        return [
            'verification_status' => $verificationStatus,
            'details' => array_replace_recursive($defaults, $details),
        ];
    }

    /**
     * eHealth response validated by the given Party client validator.
     *
     * @param  array  $data
     * @param  string  $validator
     * @param  bool  $isLast
     * @return EHealthResponse
     */
    private function verificationResponse(array $data, string $validator = 'validateDetails', bool $isLast = true): EHealthResponse
    {
        $body = [
            'data' => $data,
            'paging' => ['page_number' => 1, 'total_pages' => $isLast ? 1 : 2],
        ];

        return new EHealthResponse(
            new Response(200, [], json_encode($body)),
            new ReflectionMethod(PartyApi::class, $validator)->getClosure(new PartyApi())
        );
    }

    /**
     * @return array{legalEntity: LegalEntity, party: Party, user: User, employee: Employee}
     */
    private function createVerificationFixture(string $verificationStatus = 'NOT_VERIFIED'): array
    {
        $typeId = \Illuminate\Support\Facades\DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? \Illuminate\Support\Facades\DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        $legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);

        $party = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'John',
            'last_name' => 'Doe',
            'tax_id' => '1234567890',
            'birth_date' => '1990-01-01',
            'gender' => 'MALE',
            'verification_status' => $verificationStatus,
        ]);

        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'email' => 'hr@example.com',
            'password' => Hash::make('password'),
            'party_id' => $party->id,
        ]);

        $employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => 'John Doe',
            'employee_type' => \App\Enums\User\Role::HR->value,
            'status' => \App\Enums\Status::APPROVED->value,
            'legal_entity_id' => $legalEntity->id,
            'is_active' => true,
            'position' => 'HR Manager',
            'start_date' => now()->format('Y-m-d'),
            'user_id' => $user->id,
            'party_id' => $party->id,
        ]);
        $user->employees()->attach($employee->id);

        $this->grantPartyVerificationPermissions($user, $legalEntity);
        $this->actingAs($user);
        $this->instance('legalEntity', $legalEntity);
        $this->withSession([
            config('ehealth.api.oauth.token_scopes') => [
                'party_verification:details',
                'party_verification:write',
            ],
            config('ehealth.api.oauth.bearer_token') => 'test-token',
        ]);

        return compact('legalEntity', 'party', 'user', 'employee');
    }

    public function test_verification_index_renders_local_data_without_api_calls(): void
    {
        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture('NOT_VERIFIED');

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $mockPartyApi->shouldNotReceive('getDetails');
        $this->instance(PartyApi::class, $mockPartyApi);

        Livewire::test(PartyVerificationIndex::class, ['legalEntity' => $legalEntity])
            ->assertSee($party->fullName)
            ->assertSeeHtml('NOT_VERIFIED')
            ->set('dracsDeathStatus', 'NOT_VERIFIED')
            ->assertHasNoErrors();
    }

    public function test_verification_index_sync_via_bulk_list_when_read_scope_present(): void
    {
        Bus::fake();

        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture('VERIFICATION_NEEDED');

        $tokenKey = config('ehealth.api.oauth.bearer_token');
        $scopesKey = config('ehealth.api.oauth.token_scopes');

        $this->withSession([
            $tokenKey => 'test-token',
            $scopesKey => ['party_verification:details', 'party_verification:write', PartyVerificationSync::SCOPE_REQUIRED],
        ]);

        $listItem = ['party_id' => $party->uuid, 'employee_id' => (string) Str::uuid(), ...$this->verification('VERIFIED')];

        $mockResponse = $this->verificationResponse([$listItem], 'validateMany');

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $mockPartyApi->shouldReceive('getMany')
            ->once()
            ->with([], 1)
            ->andReturn($mockResponse);
        $this->instance(PartyApi::class, $mockPartyApi);

        Livewire::test(PartyVerificationIndex::class, ['legalEntity' => $legalEntity])
            ->call('sync')
            ->assertHasNoErrors()
            ->assertDispatched('flashMessage', function (string $eventName, array $params): bool {
                $payload = isset($params['message']) ? $params : ($params[0] ?? []);

                return ($payload['message'] ?? null) === __('party_verification.messages.sync_success')
                    && ($payload['type'] ?? null) === 'success';
            });

        Bus::assertNothingBatched();
        $this->assertSame('VERIFIED', $party->fresh()->verification_status);
        $this->assertSame(count(VerificationDirection::values()), $party->verificationDetails()->count());
    }

    public function test_verification_index_sync_queues_bulk_remaining_pages_when_read_scope_present(): void
    {
        Bus::fake();

        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture('VERIFICATION_NEEDED');

        $tokenKey = config('ehealth.api.oauth.bearer_token');
        $scopesKey = config('ehealth.api.oauth.token_scopes');

        $this->withSession([
            $tokenKey => 'test-token',
            $scopesKey => [PartyVerificationSync::SCOPE_REQUIRED],
        ]);

        $listItem = [
            'party_id' => $party->uuid,
            'employee_id' => (string) Str::uuid(),
            ...$this->verification('NOT_VERIFIED', [
                'dracs_death' => ['verification_status' => 'NOT_VERIFIED', 'verification_reason' => 'ONLINE_TRIGGERED'],
            ]),
        ];

        $mockResponse = $this->verificationResponse([$listItem], 'validateMany', false);

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $mockPartyApi->shouldReceive('getMany')
            ->once()
            ->andReturn($mockResponse);
        $this->instance(PartyApi::class, $mockPartyApi);

        Livewire::test(PartyVerificationIndex::class, ['legalEntity' => $legalEntity])
            ->call('sync')
            ->assertHasNoErrors()
            ->assertDispatched('flashMessage', function (string $eventName, array $params): bool {
                $payload = isset($params['message']) ? $params : ($params[0] ?? []);

                return ($payload['message'] ?? null) === __('party_verification.messages.sync_page_done')
                    && ($payload['type'] ?? null) === 'success';
            });

        Bus::assertBatched(function ($batch) {
            return $batch->name === 'Party Verification Status Sync'
                && count($batch->jobs) === 1
                && $batch->jobs[0] instanceof PartyVerificationSync
                && ($batch->options['sync_entity'] ?? null) === LegalEntity::ENTITY_PARTY_VERIFICATION;
        });
    }

    public function test_verification_index_sync_via_details_when_only_details_scope_present(): void
    {
        Bus::fake();
        config(['ehealth.party_verification.details_sync_page_size' => 1]);

        ['legalEntity' => $legalEntity, 'party' => $party, 'user' => $user] = $this->createVerificationFixture('NOT_VERIFIED');

        $secondParty = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Jane',
            'last_name' => 'Roe',
            'tax_id' => '0987654321',
            'birth_date' => '1991-02-02',
            'gender' => 'FEMALE',
            'verification_status' => 'NOT_VERIFIED',
        ]);

        Employee::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => 'Jane Roe',
            'employee_type' => \App\Enums\User\Role::DOCTOR->value,
            'status' => \App\Enums\Status::APPROVED->value,
            'legal_entity_id' => $legalEntity->id,
            'is_active' => true,
            'position' => 'Doctor',
            'start_date' => now()->format('Y-m-d'),
            'user_id' => $user->id,
            'party_id' => $secondParty->id,
        ]);

        $tokenKey = config('ehealth.api.oauth.bearer_token');
        $scopesKey = config('ehealth.api.oauth.token_scopes');

        $this->withSession([
            $tokenKey => 'test-token',
            $scopesKey => ['party_verification:details', 'party_verification:write'],
        ]);

        $mockResponse = $this->verificationResponse($this->verification('VERIFIED'));

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $mockPartyApi->shouldReceive('getDetails')
            ->once()
            ->andReturn($mockResponse);
        $this->instance(PartyApi::class, $mockPartyApi);

        Livewire::test(PartyVerificationIndex::class, ['legalEntity' => $legalEntity])
            ->call('sync')
            ->assertHasNoErrors();

        Bus::assertBatched(function ($batch) {
            return $batch->name === 'Party Verification Details Sync'
                && count($batch->jobs) === 1
                && $batch->jobs[0] instanceof PartyVerificationDetailsUpsert
                && ($batch->options['sync_entity'] ?? null) === LegalEntity::ENTITY_PARTY_VERIFICATION;
        });
    }

    public function test_verification_index_sync_requires_details_or_read_scope(): void
    {
        Bus::fake();

        ['legalEntity' => $legalEntity] = $this->createVerificationFixture('VERIFICATION_NEEDED');

        $this->withSession([
            config('ehealth.api.oauth.bearer_token') => 'test-token',
            config('ehealth.api.oauth.token_scopes') => ['employee:read'],
        ]);

        Livewire::test(PartyVerificationIndex::class, ['legalEntity' => $legalEntity])
            ->call('sync')
            ->assertHasNoErrors();

        Bus::assertNothingBatched();
    }

    public function test_party_verify_allows_updating_status(): void
    {
        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture('NOT_VERIFIED');

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $this->instance(PartyApi::class, $mockPartyApi);

        $detailResponse = [
            'verification_status' => 'NOT_VERIFIED',
            'details' => [
                'drfo' => [
                    'verification_status' => 'VERIFIED',
                    'verification_reason' => 'RULES_PASSED',
                    'result' => 100,
                ],
                'dracs_death' => [
                    'verification_status' => 'NOT_VERIFIED',
                    'verification_reason' => 'RULES_TRIGGERED',
                    'verification_comment' => 'Triggered',
                ],
                'mvs_passport' => [
                    'verification_status' => 'VERIFIED',
                ],
            ],
        ];

        $mockResponse = $this->verificationResponse(
            $this->verification($detailResponse['verification_status'], $detailResponse['details'])
        );

        $mockPartyApi->shouldReceive('getDetails')
            ->with($party->uuid)
            ->andReturn($mockResponse);

        $updateResponse = $this->verificationResponse($this->verification('VERIFIED'));
        $mockPartyApi->shouldReceive('update')
            ->with($party->uuid, [
                'dracs_death' => [
                    'verification_status' => 'VERIFIED',
                    'verification_reason' => 'MANUAL_DECEASED',
                    'verification_comment' => 'Employee death confirmed',
                ],
            ])
            ->once()
            ->andReturn($updateResponse);

        Livewire::test(PartyVerify::class, ['legalEntity' => $legalEntity, 'party' => $party])
            ->assertSet('canUpdateVerification', true)
            ->call('checkAndOpenModal')
            ->assertSet('showUpdateModal', true)
            ->assertSet('reason', '')
            ->set('reason', 'MANUAL_DECEASED')
            ->set('comment', 'Employee death confirmed')
            ->call('updateStatus')
            ->assertHasNoErrors()
            ->assertDispatched('flashMessage', function (string $eventName, array $params): bool {
                $payload = isset($params['message']) ? $params : ($params[0] ?? []);

                return ($payload['message'] ?? null) === __('party_verification.messages.update_success')
                    && ($payload['type'] ?? null) === 'success';
            });
    }

    public function test_party_verify_sync_one_fetches_details_and_stores_them(): void
    {
        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture('NOT_VERIFIED');

        $detailResponse = [
            'verification_status' => 'VERIFIED',
            'details' => [
                'drfo' => ['verification_status' => 'VERIFIED'],
                'dracs_death' => ['verification_status' => 'VERIFIED'],
                'dms_passport' => ['verification_status' => 'VERIFIED'],
            ],
        ];

        $mockResponse = $this->verificationResponse(
            $this->verification($detailResponse['verification_status'], $detailResponse['details'])
        );

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $mockPartyApi->shouldReceive('getDetails')
            ->with($party->uuid)
            ->times(2)
            ->andReturn($mockResponse);
        $this->instance(PartyApi::class, $mockPartyApi);

        Livewire::test(PartyVerify::class, ['legalEntity' => $legalEntity, 'party' => $party])
            ->call('syncOne')
            ->assertHasNoErrors()
            ->assertSet('verificationDetails.verification_status', 'VERIFIED')
            ->assertDispatched('flashMessage', function (string $eventName, array $params): bool {
                $payload = isset($params['message']) ? $params : ($params[0] ?? []);

                return ($payload['message'] ?? null) === __('party_verification.messages.sync_one_success')
                    && ($payload['type'] ?? null) === 'success';
            });

        $this->assertSame('VERIFIED', $party->fresh()->verification_status);
        $this->assertSame(count(VerificationDirection::values()), $party->verificationDetails()->count());
    }

    public function test_party_verify_normalizes_narrative_reason_codes_to_live_schema(): void
    {
        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture('NOT_VERIFIED');

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $this->instance(PartyApi::class, $mockPartyApi);

        $detailResponse = [
            'verification_status' => 'NOT_VERIFIED',
            'details' => [
                'dracs_death' => [
                    'verification_status' => 'NOT_VERIFIED',
                    'verification_reason' => 'RULES_TRIGGERED',
                ],
            ],
        ];

        $mockResponse = $this->verificationResponse(
            $this->verification($detailResponse['verification_status'], $detailResponse['details'])
        );

        $mockPartyApi->shouldReceive('getDetails')
            ->with($party->uuid)
            ->andReturn($mockResponse);

        $updateResponse = $this->verificationResponse($this->verification('VERIFIED'));
        $mockPartyApi->shouldReceive('update')
            ->with($party->uuid, [
                'dracs_death' => [
                    'verification_status' => 'VERIFIED',
                    'verification_reason' => 'MANUAL_DECEASED',
                    'verification_comment' => 'Confirmed via legacy spelling',
                ],
            ])
            ->once()
            ->andReturn($updateResponse);

        Livewire::test(PartyVerify::class, ['legalEntity' => $legalEntity, 'party' => $party])
            ->call('checkAndOpenModal')
            ->set('reason', 'MANUAL_CONFIRMED')
            ->assertSet('reason', 'MANUAL_DECEASED')
            ->set('comment', 'Confirmed via legacy spelling')
            ->call('updateStatus')
            ->assertHasNoErrors();
    }

    public function test_party_verify_rejects_reason_outside_api_enum(): void
    {
        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture('NOT_VERIFIED');

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $this->instance(PartyApi::class, $mockPartyApi);

        $detailResponse = [
            'verification_status' => 'NOT_VERIFIED',
            'details' => [
                'dracs_death' => [
                    'verification_status' => 'NOT_VERIFIED',
                ],
            ],
        ];

        $mockResponse = $this->verificationResponse(
            $this->verification($detailResponse['verification_status'], $detailResponse['details'])
        );

        $mockPartyApi->shouldReceive('getDetails')
            ->with($party->uuid)
            ->andReturn($mockResponse);

        $mockPartyApi->shouldNotReceive('update');

        Livewire::test(PartyVerify::class, ['legalEntity' => $legalEntity, 'party' => $party])
            ->call('checkAndOpenModal')
            ->set('reason', 'AUTO_ONLINE')
            ->set('comment', 'Should fail local validation')
            ->call('updateStatus')
            ->assertHasErrors(['reason']);
    }

    public function test_party_verify_shows_dms_passport_warning_when_not_verified(): void
    {
        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture();

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $this->instance(PartyApi::class, $mockPartyApi);

        $detailResponse = [
            'verification_status' => 'NOT_VERIFIED',
            'details' => [
                'drfo' => [
                    'verification_status' => 'VERIFIED',
                ],
                'dracs_death' => [
                    'verification_status' => 'VERIFIED',
                ],
                'dms_passport' => [
                    'verification_status' => 'NOT_VERIFIED',
                    'verification_reason' => 'AUTO_NOT_VALID',
                ],
            ],
        ];

        $mockResponse = $this->verificationResponse(
            $this->verification($detailResponse['verification_status'], $detailResponse['details'])
        );

        $mockPartyApi->shouldReceive('getDetails')
            ->with($party->uuid)
            ->andReturn($mockResponse);

        Livewire::test(PartyVerify::class, ['legalEntity' => $legalEntity, 'party' => $party])
            ->assertSee(__('party_verification.warning.header'), false)
            ->assertSee(__('party_verification.warning.dms_passport'), false)
            ->assertSee(__('party_verification.warning.footer'), false)
            ->assertDontSee(__('party_verification.warning.drfo'), false)
            ->assertDontSee(__('party_verification.warning.dracs_death'), false);
    }

    public function test_party_verify_allows_empty_comment(): void
    {
        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture('NOT_VERIFIED');

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $this->instance(PartyApi::class, $mockPartyApi);

        $detailResponse = [
            'verification_status' => 'NOT_VERIFIED',
            'details' => [
                'dracs_death' => [
                    'verification_status' => 'NOT_VERIFIED',
                    'verification_reason' => 'RULES_TRIGGERED',
                ],
            ],
        ];

        $mockResponse = $this->verificationResponse(
            $this->verification($detailResponse['verification_status'], $detailResponse['details'])
        );
        $mockPartyApi->shouldReceive('getDetails')->with($party->uuid)->andReturn($mockResponse);

        $updateResponse = $this->verificationResponse($this->verification('VERIFIED'));
        $mockPartyApi->shouldReceive('update')
            ->with($party->uuid, [
                'dracs_death' => [
                    'verification_status' => 'VERIFIED',
                    'verification_reason' => 'MANUAL_DECEASED',
                ],
            ])
            ->once()
            ->andReturn($updateResponse);

        Livewire::test(PartyVerify::class, ['legalEntity' => $legalEntity, 'party' => $party])
            ->call('checkAndOpenModal')
            ->set('reason', 'MANUAL_DECEASED')
            ->set('comment', '')
            ->call('updateStatus')
            ->assertHasNoErrors();
    }

    public function test_party_verification_list_is_validated_by_the_contract_before_mapping(): void
    {
        $partyUuid = (string) Str::uuid();
        $item = [
            'party_id' => $partyUuid,
            'employee_id' => (string) Str::uuid(),
            ...$this->verification('NOT_VERIFIED', ['unknown_direction' => ['verification_status' => 'VERIFIED']]),
        ];

        $verifications = $this->verificationResponse([$item], 'validateMany')->validate();
        $data = objectMapper()->map($verifications->first(), VerificationData::class);

        $this->assertSame($partyUuid, $data->partyUuid);
        $this->assertSame('NOT_VERIFIED', $data->verificationStatus);
        $this->assertSame(VerificationDirection::values(), array_map(static fn ($detail): string => $detail->source, $data->details));

        unset($item['details']['dms_passport']['verification_reason']);

        $this->expectException(EHealthValidationException::class);

        $this->verificationResponse([$item], 'validateMany')->validate();
    }

    public function test_party_verification_sync_replaces_the_stored_result_of_each_registry(): void
    {
        ['party' => $party] = $this->createVerificationFixture('VERIFIED');

        foreach (['VERIFICATION_NEEDED', 'NOT_VERIFIED'] as $deathStatus) {
            $verifications = $this->verificationResponse([[
                'party_id' => $party->uuid,
                'employee_id' => (string) Str::uuid(),
                ...$this->verification('NOT_VERIFIED', [
                    'dracs_death' => [
                        'verification_status' => $deathStatus,
                        'verification_reason' => 'ONLINE_TRIGGERED',
                        'verification_comment' => 'Death record',
                    ],
                    'drfo' => ['result' => 12],
                ]),
            ]], 'validateMany')->validate();

            Repository::party()->syncVerifications($verifications->toBase()->map(
                static fn ($details): VerificationData => objectMapper()->map($details, VerificationData::class)
            ));
        }

        $stored = $party->verificationDetails()->get()->keyBy(static fn (PartyVerificationDetail $detail): string => $detail->source->value);

        $this->assertSame('NOT_VERIFIED', $party->fresh()->verification_status);
        $this->assertCount(count(VerificationDirection::values()), $stored);
        $this->assertSame(VerificationStatus::NOT_VERIFIED, $stored['dracs_death']->verificationStatus);
        $this->assertSame('ONLINE_TRIGGERED', $stored['dracs_death']->verificationReason);
        $this->assertSame('Death record', $stored['dracs_death']->verificationComment);
        $this->assertSame('12', (string) $stored['drfo']->result);
    }

    public function test_verification_index_shows_a_column_for_every_verification_direction(): void
    {
        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture('VERIFIED');

        foreach (VerificationDirection::cases() as $direction) {
            PartyVerificationDetail::create([
                'party_id' => $party->id,
                'source' => $direction,
                'verification_status' => $direction === VerificationDirection::DRACS_NAME_CHANGE
                    ? VerificationStatus::VERIFICATION_NEEDED
                    : VerificationStatus::VERIFIED,
                'verification_reason' => 'AUTO',
            ]);
        }

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $mockPartyApi->shouldNotReceive('getDetails');
        $this->instance(PartyApi::class, $mockPartyApi);

        $component = Livewire::test(PartyVerificationIndex::class, ['legalEntity' => $legalEntity])
            ->assertSee($party->fullName)
            ->assertSeeHtml('VERIFICATION_NEEDED');

        foreach (VerificationDirection::cases() as $direction) {
            $component->assertSee($direction->label());
        }
    }

    public function test_party_verify_keeps_every_verification_direction_and_recommends_only_for_not_verified(): void
    {
        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture('NOT_VERIFIED');

        $detailResponse = [
            'verification_status' => 'NOT_VERIFIED',
            'details' => [
                'drfo' => ['verification_status' => 'VERIFIED'],
                'dracs_death' => ['verification_status' => 'VERIFIED'],
                'mvs_passport' => ['verification_status' => 'NOT_VERIFIED', 'verification_reason' => 'RULES_TRIGGERED'],
                'dms_passport' => ['verification_status' => 'VERIFIED'],
                'dracs_name_change' => ['verification_status' => 'VERIFICATION_NEEDED'],
                'unknown_direction' => ['verification_status' => 'VERIFIED'],
            ],
        ];

        $mockResponse = $this->verificationResponse(
            $this->verification($detailResponse['verification_status'], $detailResponse['details'])
        );

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $mockPartyApi->shouldReceive('getDetails')->with($party->uuid)->andReturn($mockResponse);
        $this->instance(PartyApi::class, $mockPartyApi);

        $component = Livewire::test(PartyVerify::class, ['legalEntity' => $legalEntity, 'party' => $party]);

        $this->assertSame(VerificationDirection::values(), array_keys($component->get('verificationDetails')['details']));

        foreach (VerificationDirection::cases() as $direction) {
            $component->assertSee($direction->label());
        }

        $component->assertSee(__('party_verification.recommendations.mvs_passport'));
        $component->assertSee($component->get('dictionaries')[VerificationStatus::REASONS_DICTIONARY]['RULES_TRIGGERED'] ?? __('party_verification.reasons.RULES_TRIGGERED'));
        $component->assertDontSee(__('party_verification.recommendations.dracs_name_change'));
    }

    public function test_verification_index_without_synchronized_directions_does_not_copy_the_overall_status(): void
    {
        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture('NOT_VERIFIED');

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $mockPartyApi->shouldNotReceive('getDetails');
        $this->instance(PartyApi::class, $mockPartyApi);

        $component = Livewire::test(PartyVerificationIndex::class, ['legalEntity' => $legalEntity]);
        $notVerifiedLabel = $component->get('dictionaries')[VerificationStatus::DICTIONARY]['NOT_VERIFIED']
            ?? __('party_verification.statuses.NOT_VERIFIED');

        $component
            ->assertSee($party->fullName)
            ->assertSee(__('party_verification.messages.directions_not_synced'))
            ->assertSeeTextInOrder([
                __('party_verification.status'),
                $notVerifiedLabel,
                VerificationDirection::DRACS_NAME_CHANGE->label(),
                '-',
            ])
            ->set('dracsDeathStatus', 'NOT_VERIFIED')
            ->assertDontSee($party->fullName);
    }

    public function test_party_verify_stores_the_death_status_returned_by_the_update(): void
    {
        ['legalEntity' => $legalEntity, 'party' => $party] = $this->createVerificationFixture('NOT_VERIFIED');

        $deathStatus = static fn (string $status): array => [
            'dracs_death' => ['verification_status' => $status, 'verification_reason' => 'ONLINE_TRIGGERED'],
        ];

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $mockPartyApi->shouldReceive('getDetails')
            ->with($party->uuid)
            ->andReturn($this->verificationResponse($this->verification('NOT_VERIFIED', $deathStatus('NOT_VERIFIED'))));
        $mockPartyApi->shouldReceive('update')
            ->once()
            ->andReturn($this->verificationResponse($this->verification('VERIFIED', $deathStatus('VERIFIED'))));
        $this->instance(PartyApi::class, $mockPartyApi);

        $component = Livewire::test(PartyVerify::class, ['legalEntity' => $legalEntity, 'party' => $party]);

        $storedDeathStatus = static fn (): VerificationStatus => $party->verificationDetails()
            ->where('source', VerificationDirection::DRACS_DEATH->value)
            ->sole()
            ->verificationStatus;

        $this->assertSame(VerificationStatus::NOT_VERIFIED, $storedDeathStatus());

        $component->call('checkAndOpenModal')
            ->set('reason', 'MANUAL_NO_DEATH_RECORD')
            ->call('updateStatus')
            ->assertHasNoErrors();

        $this->assertSame(VerificationStatus::VERIFIED, $storedDeathStatus());
        $this->assertSame('VERIFIED', $party->fresh()->verification_status);
    }

    public function test_verification_index_marks_the_sync_failed_when_the_list_response_is_invalid(): void
    {
        ['legalEntity' => $legalEntity] = $this->createVerificationFixture('VERIFICATION_NEEDED');

        $this->withSession([
            config('ehealth.api.oauth.bearer_token') => 'test-token',
            config('ehealth.api.oauth.token_scopes') => [PartyVerificationSync::SCOPE_REQUIRED],
        ]);

        $mockResponse = Mockery::mock(EHealthResponse::class);
        $mockResponse->shouldReceive('validate')->andThrow(new EHealthValidationException(['errors' => ['data' => ['The data field must be present.']]]));

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $mockPartyApi->shouldReceive('getMany')->once()->andReturn($mockResponse);
        $this->instance(PartyApi::class, $mockPartyApi);

        Livewire::test(PartyVerificationIndex::class, ['legalEntity' => $legalEntity])
            ->call('sync')
            ->assertHasNoErrors()
            ->assertDispatched('flashMessage', function (string $eventName, array $params): bool {
                $payload = isset($params['message']) ? $params : ($params[0] ?? []);

                return ($payload['message'] ?? null) === __('party_verification.messages.sync_failed')
                    && ($payload['type'] ?? null) === 'error';
            });

        $this->assertSame(JobStatus::FAILED->value, $legalEntity->fresh()->getEntityStatus(LegalEntity::ENTITY_PARTY_VERIFICATION));
        $this->assertFalse(PartyVerificationBulkAccess::wasSyncedRecently($legalEntity));
    }

    public function test_party_verification_list_validation_rejects_the_page_with_an_invalid_item(): void
    {
        $response = $this->verificationResponse([
            ['party_id' => (string) Str::uuid(), 'employee_id' => (string) Str::uuid(), ...$this->verification('VERIFIED')],
            ['employee_id' => (string) Str::uuid(), ...$this->verification('UNKNOWN_STATUS')],
        ], 'validateMany');

        $this->expectException(EHealthValidationException::class);

        $response->validate();
    }

    public function test_party_verification_list_validation_rejects_a_response_without_data(): void
    {
        $response = new EHealthResponse(
            new Response(200, [], json_encode(['meta' => ['code' => 200]])),
            (new ReflectionMethod(PartyApi::class, 'validateMany'))->getClosure(new PartyApi())
        );

        $this->expectException(EHealthValidationException::class);

        $response->validate();
    }

    public function test_party_verification_list_validation_accepts_an_empty_page(): void
    {
        $this->assertTrue($this->verificationResponse([], 'validateMany')->validate()->isEmpty());
    }

    public function test_party_verification_list_item_without_party_id_is_stored_for_the_party_of_its_employee(): void
    {
        ['legalEntity' => $legalEntity, 'party' => $party, 'employee' => $employee] = $this->createVerificationFixture('VERIFIED');

        $mockPartyApi = Mockery::mock(PartyApi::class);
        $mockPartyApi->shouldReceive('getMany')->once()->with([], 1)->andReturn($this->verificationResponse([
            ['employee_id' => $employee->uuid, ...$this->verification('NOT_VERIFIED')],
            ['employee_id' => (string) Str::uuid(), 'party_id' => (string) Str::uuid(), ...$this->verification('VERIFIED')],
        ], 'validateMany'));
        $this->instance(PartyApi::class, $mockPartyApi);

        $this->withSession([
            config('ehealth.api.oauth.bearer_token') => 'test-token',
            config('ehealth.api.oauth.token_scopes') => [PartyVerificationSync::SCOPE_REQUIRED],
        ]);

        Livewire::test(PartyVerificationIndex::class, ['legalEntity' => $legalEntity])
            ->call('sync')
            ->assertHasNoErrors();

        $this->assertSame('NOT_VERIFIED', $party->fresh()->verification_status);
        $this->assertCount(count(VerificationDirection::values()), $party->verificationDetails()->get());
    }
}
