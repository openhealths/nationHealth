<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Enums\Composition\CompositionStatus;
use App\Livewire\Person\Records\PatientCompositions;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Person\Person;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class CompositionReadRelationsTest extends TestCase
{
    use CompositionTestFixtures;
    use DatabaseTransactions;
    use StoresCompositionDocuments;
    use UsesCompositionDictionaries;

    public function test_details_preserve_false_flags_and_display_identifier_and_episode(): void
    {
        ['person' => $person, 'employee' => $employee, 'legalEntity' => $legalEntity] = $this->compositionFixture();
        $native = $this->native($person, $employee->uuid, $legalEntity->uuid);
        $native['extension'] = [['valueCode' => 'IS_ACCIDENT', 'valueBoolean' => false]];
        $record = $this->storeDocument($native, $person);
        $detail = $record->fresh()->toDetail();
        $this->assertEquals($native['episodeOfCare'], $detail['episodeOfCare']);
        $this->assertSame(false, $detail['extension'][0]['valueBoolean']);
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->call('viewComposition', $record->uuid)->assertSet('showDetailModal', true)
            ->assertSee($record->uuid)->assertSee($native['episodeOfCare']['value'])
            ->assertSee(__('forms.no'))->assertSee(__('compositions.detail.flags.is_accident'));
    }

    public function test_related_record_navigation_exposes_only_the_authorized_patient_context(): void
    {
        ['person' => $person, 'employee' => $employee, 'legalEntity' => $legalEntity] = $this->compositionFixture();
        $foreign = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'FEMALE']);
        $local = $this->storeDocument($this->native($person, $employee->uuid, $legalEntity->uuid), $person);
        $other = $this->storeDocument($this->native($foreign, $employee->uuid, $legalEntity->uuid), $foreign);
        $native = $this->native($person, $employee->uuid, $legalEntity->uuid);
        $native['relatesTo'] = [
            ['code' => 'transforms', 'targetIdentifier' => ['value' => $local->uuid]],
            ['code' => 'appends', 'targetIdentifier' => ['value' => $other->uuid]],
        ];
        $source = $this->storeDocument($native, $person);
        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))->call('viewComposition', $source->uuid)
            ->assertSee('transforms')->assertSee('Продовження висновку')->assertSee($local->episodeOfCareUuid)
            ->assertSee(route('persons.compositions.view', [$legalEntity, $person, $local]))
            ->assertSee(route('persons.compositions', [$legalEntity, $person, 'encounter' => $local->encounterUuid]))
            ->assertDontSee($other->episodeOfCareUuid)->assertDontSee($other->encounterUuid);
    }

    public function test_identification_requires_a_signed_request_for_this_patient_and_preperson(): void
    {
        ['person' => $person] = $this->compositionFixture();
        $preperson = $this->compositionPreperson();
        $merge = \App\Models\MergeRequest::create([
            'uuid' => (string) Str::uuid(), 'master_person_id' => $person->id,
            'merge_person_id' => $preperson->id, 'status' => 'APPROVED',
        ]);
        $record = $this->storeDocument(['identifier' => ['value' => (string) Str::uuid()], 'status' => 'FINAL'], $preperson);
        $this->assertFalse(Composition::forPatientWithSignedMerges($person)->whereKey($record)->exists());
        $merge->update(['status' => 'SIGNED']);
        $this->assertTrue(Composition::forPatientWithSignedMerges($person)->whereKey($record)->exists());
        $foreign = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'FEMALE']);
        $this->assertFalse(Composition::forPatientWithSignedMerges($foreign)->whereKey($record)->exists());
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::connection()->getDatabaseName() !== 'testing') {
            throw new \RuntimeException('Requires isolated PostgreSQL testing database.');
        }
    }

    public function test_local_filters_match_the_same_document_and_reset_without_a_remote_search(): void
    {
        ['person' => $person, 'employee' => $employee, 'legalEntity' => $legalEntity] = $this->compositionFixture();
        $first = $this->native($person, $employee->uuid, $legalEntity->uuid);
        $first['title'] = 'First conclusion';
        $this->storeDocument($first, $person);
        $second = $this->native($person, $employee->uuid, $legalEntity->uuid);
        $second['title'] = 'Second conclusion';
        $second['section']['focus']['value'] = (string) Str::uuid();
        $this->storeDocument($second, $person);
        $this->fakeEHealth([]);

        Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
            ->set('filterEncounterId', $first['encounter']['value'])
            ->assertSee('First conclusion')->assertDontSee('Second conclusion')
            ->set('filterEncounterId', 'incomplete')->assertSee('Second conclusion')
            ->set('filterEpisodeOfCareId', $second['episodeOfCare']['value'])
            ->assertDontSee('First conclusion')->assertSee('Second conclusion')
            ->set('filterSectionFocusUuid', $person->uuid)
            ->assertDontSee('First conclusion')->assertDontSee('Second conclusion')
            ->set('filterEpisodeOfCareId', '')
            ->assertSee('First conclusion')->assertDontSee('Second conclusion')
            ->call('resetFilters')->assertSee('First conclusion')->assertSee('Second conclusion');
        Http::assertNothingSent();
    }

    public function test_registry_and_details_load_all_references_under_strict_lazy_loading(): void
    {
        ['person' => $person, 'employee' => $employee, 'legalEntity' => $legalEntity] = $this->compositionFixture();
        foreach (['First', 'Second'] as $title) {
            $native = $this->native($person, $employee->uuid, $legalEntity->uuid);
            $native['title'] = $title;
            $this->storeDocument($native, $person);
        }
        $wasStrict = Model::preventsLazyLoading();
        Model::preventLazyLoading();
        try {
            $registry = Livewire::test(PatientCompositions::class, compact('legalEntity', 'person'))
                ->assertOk()->assertSee('First')->assertSee('Second');
            $rows = $registry->instance()->paginatedCompositions();
            $this->assertCount(2, $rows);
            DB::enableQueryLog();
            DB::flushQueryLog();
            foreach ($rows as $row) {
                $this->assertTrue($row->hasReadContext);
                $this->assertSame($person->uuid, $row->toDetail()['subject']['value']);
                $this->assertSame($employee->uuid, $row->authorUuid);
            }
            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            Model::preventLazyLoading($wasStrict);
        }
    }

    private function native(Person $patient, string $authorUuid, string $custodianUuid): array
    {
        $identifier = fn(string $type, string $uuid): array => $this->compositionReference($type, $uuid)['identifier'];

        return [
            'identifier' => ['value' => (string) Str::uuid()], 'status' => CompositionStatus::PRELIMINARY->value,
            'title' => 'Existing draft', 'date' => '2026-10-21T09:00:00Z',
            'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => 'TEMP_DISABILITY']]],
            'category' => ['coding' => [['system' => 'COMPOSITION_CATEGORIES', 'code' => 'SICKNESS']]],
            'subject' => $identifier('person', $patient->uuid), 'author' => $identifier('employee', $authorUuid),
            'custodian' => $identifier('legal_entity', $custodianUuid),
            'encounter' => $identifier('encounter', (string) Str::uuid()),
            'episodeOfCare' => $identifier('episode_of_care', (string) Str::uuid()),
            'section' => ['focus' => $identifier('person', $patient->uuid)],
            'relatesTo' => ['code' => 'replaces', 'targetIdentifier' => $identifier('composition', (string) Str::uuid())],
            'event' => [['period' => ['start' => '2026-10-21T00:00:00Z', 'end' => '2026-10-21T23:59:59Z']]],
        ];
    }
}
