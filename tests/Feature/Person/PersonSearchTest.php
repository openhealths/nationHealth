<?php

declare(strict_types=1);

namespace Tests\Feature\Person;

use App\Classes\eHealth\Middleware\CheckSessionToken;
use App\Enums\Person\Status;
use App\Http\Middleware\EnsureSingleSession;
use App\Livewire\Person\PersonIndex;
use App\Livewire\Person\PersonPicker;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\LegalEntityType;
use App\Models\Permission;
use App\Models\Person\Person;
use App\Models\Person\PersonRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\TestCase;

class PersonSearchTest extends TestCase
{
    use DatabaseTransactions;
    use MocksBasicDictionaries;

    public function test_only_the_registry_includes_and_filters_registration_requests(): void
    {
        $legalEntity = $this->signInForSearch();
        $person = $this->registeredPerson();
        $request = $this->registrationDraft();
        $api = PersonApiFake::unreachable();
        $this->get(route('persons.index', compact('legalEntity')))->assertOk();

        $index = Livewire::test(PersonIndex::class, compact('legalEntity'))
            ->set('form.firstName', 'Пацієнт')->set('form.lastName', 'Якийсь')->set('form.birthDate', '23.02.2001')
            ->call('searchForPerson')->assertHasNoErrors()
            ->assertSet('patients.0.source', 'local')->assertSet('patients.1.id', $request->id)
            ->assertSee(__('patients.continue_registration'))->assertSee(__('patients.view_record'))
            ->set('activeFilter', Status::DRAFT->value)
            ->assertSee(__('patients.continue_registration'))->assertDontSee(__('patients.view_record'))
            ->set('activeFilter', 'local')
            ->assertDontSee(__('patients.continue_registration'))->assertSee(__('patients.view_record'));

        $index->call('resetFilters')->assertSet('activeFilter', 'all')->assertSet('form.firstName', '')
            ->assertSet('hasSearched', false)->assertSet('patients', []);

        Livewire::test(PersonPicker::class, compact('legalEntity'))
            ->set('form.firstName', 'Пацієнт')->set('form.lastName', 'Якийсь')->set('form.birthDate', '23.02.2001')
            ->call('searchForPerson')->assertCount('patients', 1)->assertSet('patients.0.id', $person->id)
            ->set('form.lastName', '')->call('searchForPerson')->assertHasErrors('form.lastName')
            ->assertSet('patients', [])->assertSet('hasSearched', false)
            ->call('select', (string) $person->id)->assertNotFound();

        $this->assertEmpty($api->receivedRequests);
    }

    public function test_a_local_person_without_a_uuid_does_not_hide_registered_picker_matches(): void
    {
        $legalEntity = $this->signInForSearch();
        $local = $this->registeredPerson();
        $local->update(['uuid' => null]);
        $result = [
            'id' => (string) Str::uuid(), 'birth_date' => '2001-02-23', 'gender' => 'FEMALE',
            'birth_country' => 'UA', 'birth_settlement' => 'Київ',
            'names' => [['language' => 'uk', 'first_name' => 'Пацієнт', 'last_name' => 'Якийсь']],
        ];
        $api = PersonApiFake::respond(200, ['data' => [$result], 'meta' => [], 'paging' => []]);
        Livewire::test(PersonPicker::class, compact('legalEntity'))
            ->set('form.firstName', 'Пацієнт')->set('form.lastName', 'Якийсь')->set('form.birthDate', '23.02.2001')
            ->call('searchForPerson')->assertHasNoErrors()->assertCount('patients', 1)
            ->assertSet('patients.0.source', 'ehealth')->assertSet('patients.0.id', $result['id']);

        $this->assertCount(1, $api->receivedRequests);
        $this->assertFalse(Person::whereUuid($result['id'])->exists());
    }

    public function test_a_matching_request_still_allows_remote_search_and_selection_fills_missing_data(): void
    {
        $legalEntity = $this->signInForSearch();
        $person = $this->registeredPerson();
        $person->update(['tax_id' => '1234567890']);
        $person->names()->update(['last_name' => null]);
        $this->registrationDraft();
        $result = [
            'id' => $person->uuid, 'birth_date' => '2001-02-23', 'birth_country' => 'UA',
            'birth_settlement' => 'Київ', 'gender' => 'FEMALE', 'tax_id' => $person->taxId,
            'names' => [['language' => 'uk', 'first_name' => 'Пацієнт', 'last_name' => 'Якийсь', 'second_name' => 'Іванович']],
        ];
        $other = $result;
        $other['id'] = (string) Str::uuid();
        $other['names'][0]['second_name'] = 'Петрович';
        $api = PersonApiFake::respond(200, ['data' => [$result, $other], 'meta' => [], 'paging' => []]);

        $index = Livewire::test(PersonIndex::class, compact('legalEntity'))
            ->set('form.firstName', 'Пацієнт')->set('form.lastName', 'Якийсь')->set('form.birthDate', '23.02.2001')
            ->set('form.secondName', 'Іванович')->call('searchForPerson')->assertHasNoErrors()
            ->assertCount('patients', 2)->assertSet('patients.0.source', 'request')
            ->assertSet('patients.1.source', 'ehealth')->assertSet('patients.1.id', $person->uuid);

        $this->assertNull($person->names()->sole()->lastName);
        $index->call('redirectTo', $person->uuid, 'persons.personal-data')
            ->assertRedirect(route('persons.personal-data', compact('legalEntity', 'person')));
        $this->assertSame('Якийсь', $person->names()->sole()->lastName);
        $this->assertFalse(Person::whereUuid($other['id'])->exists());
        $this->assertCount(1, $api->receivedRequests);
    }

    public function test_local_import_rules_apply_only_to_the_selected_new_patient(): void
    {
        $legalEntity = $this->signInForSearch();
        $this->registeredPerson()->update(['tax_id' => '1234567890']);
        $result = [
            'birth_date' => '1980-04-02', 'birth_country' => 'UA', 'birth_settlement' => 'Київ', 'gender' => 'FEMALE',
            'names' => [['language' => 'uk', 'first_name' => 'Олена', 'last_name' => 'Кравчук']],
        ];
        $duplicate = [...$result, 'id' => (string) Str::uuid(), 'tax_id' => '1234567890'];
        $foreign = [...$result, 'id' => (string) Str::uuid(), 'phones' => [['type' => 'MOBILE', 'number' => '+48123456789']]];
        $valid = [...$result, 'id' => (string) Str::uuid(), 'phones' => [['type' => 'MOBILE', 'number' => '+380501234567']]];
        PersonApiFake::respond(200, ['data' => [$duplicate, $foreign, $valid], 'meta' => [], 'paging' => []]);

        $picker = Livewire::test(PersonPicker::class, compact('legalEntity'))
            ->set('form.firstName', 'Олена')->set('form.lastName', 'Кравчук')->set('form.birthDate', '02.04.1980')
            ->call('searchForPerson')->assertHasNoErrors()->assertCount('patients', 3);

        foreach ([$duplicate, $foreign] as $invalid) {
            $picker->call('select', $invalid['id'])->assertNotDispatched('person-selected');
            $this->assertFalse(Person::whereUuid($invalid['id'])->exists());
        }

        $picker->call('select', $valid['id']);
        $person = Person::whereUuid($valid['id'])->sole();
        $picker->assertDispatched('person-selected', id: $person->id);
        $this->assertSame('+380501234567', $person->phones()->sole()->number);
    }

    private function signInForSearch(): LegalEntity
    {
        $this->withoutVite();
        $this->withoutMiddleware([EnsureSingleSession::class, CheckSessionToken::class]);
        $this->mockBasicDictionaries(['LANGUAGE' => ['uk' => 'Українська']]);
        config(['ehealth.api.domain' => 'https://ehealth.test']);

        $type = LegalEntityType::firstOrCreate(['name' => LegalEntity::TYPE_PRIMARY_CARE]);
        $entity = LegalEntity::factory()->synced()->create(['legal_entity_type_id' => $type->id]);
        $employee = Employee::factory()->create(['legal_entity_id' => $entity->id, 'division_id' => null]);
        $user = User::factory()->create(['party_id' => $employee->partyId]);
        $user->employees()->attach($employee);
        $this->instance('legalEntity', $entity);
        setPermissionsTeamId($entity->id);
        $this->actingAs($user, 'ehealth');
        $permission = Permission::findOrCreate('person:read', 'ehealth');
        $permission->legalEntityTypes()->syncWithoutDetaching([$type->id]);
        $user->givePermissionToParent($permission);
        $this->withSession([
            'ehealth_legal_entity_uuid' => $entity->uuid,
            config('ehealth.api.oauth.bearer_token') => 'person-search-test-token',
        ]);

        return $entity;
    }

    private function registeredPerson(): Person
    {
        $person = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '2001-02-23', 'gender' => 'FEMALE']);
        $person->names()->create(['language' => 'uk', 'first_name' => 'Пацієнт', 'last_name' => 'Якийсь']);

        return $person;
    }

    private function registrationDraft(): PersonRequest
    {
        $request = PersonRequest::create([
            'status' => Status::DRAFT, 'birth_date' => '2001-02-23', 'gender' => 'FEMALE',
            'birth_country' => 'UA', 'birth_settlement' => 'Київ', 'secret' => 'test', 'emergency_contact' => [],
        ]);
        $request->names()->create([
            'language' => 'uk', 'first_name' => 'Пацієнт', 'last_name' => 'Якийсь', 'second_name' => 'Іванович',
        ]);

        return $request;
    }
}
