<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Classes\eHealth\Api\Responses\Collections\CompositionDetails;
use App\Classes\eHealth\Api\Responses\Collections\CompositionGetMany;
use App\Dto\Composition\Model as CompositionData;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Exceptions\MedicalEvents\CompositionGuardException;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CompositionRepositoryTest extends TestCase
{
    use RefreshCompositionDatabase;
    use StoresCompositionDocuments;

    private const string COMPOSITION_ID = '89678f60-4cdc-4fe3-ae83-e8b3ebd35c59';

    private const string SECOND_COMPOSITION_ID = 'cb6fdd5d-6cfb-40f1-a482-0bea34b7ca4a';

    private const string ENCOUNTER_ID = 'e39ee5ae-2644-4f04-8e64-bb359866e907';

    private const string EPISODE_ID = 'c7c41d7e-f0e5-4118-b5be-fedfb5a1e8ed';

    private const string PATIENT_ID = '7075e0e2-6b57-47fd-aff7-324806efa7e5';

    public function test_mapping_details_preserves_explicit_identifiers_and_only_fills_missing_context(): void
    {
        $document = $this->details([
            'section' => ['focus' => ['value' => self::PATIENT_ID, 'type' => ['coding' => [['code' => 'person']]]]],
            'extension' => [['valueCode' => 'IS_ACCIDENT', 'valueBoolean' => false]],
        ]);
        $details = new CompositionDetails($document);
        $data = objectMapper()->map($details, CompositionData::class);

        $this->assertSame(self::PATIENT_ID, $data->subject->value);
        $this->assertSame(self::ENCOUNTER_ID, $data->encounter->value);
        $this->assertSame('employee', $data->author->type->coding[0]->code);
        $this->assertFalse($data->isAccident);
        $this->assertNull($data->episodeOfCare);

        $patient = new Preperson(['uuid' => self::PATIENT_ID]);
        $data = objectMapper()->map($details, new CompositionData($patient, self::EPISODE_ID));
        $this->assertSame('preperson', $data->subject->type->coding[0]->code);
        $this->assertArrayNotHasKey('subject.type.coding', $data->provided);
        $this->assertSame('person', $data->sectionFocus->type->coding[0]->code);
        $this->assertArrayHasKey('section.focus.type.coding', $data->provided);
        $this->assertArrayNotHasKey('episodeOfCare.type.coding', $data->provided);
        $this->assertSame(self::EPISODE_ID, $data->episodeOfCare->value);
        $this->assertSame($document, $details->document);
    }

    public function test_preliminary_lookup_returns_the_document_for_its_subject(): void
    {
        $person = $this->person();
        $record = $this->storeDocument($this->details(), $person, self::EPISODE_ID);

        $found = Repository::composition()->findPreliminaryForCardOrFail($person, $record->uuid, CompositionType::TEMP_DISABILITY);
        $this->assertTrue($record->is($found));
    }

    public static function invalidPreliminaryContexts(): array
    {
        return [
            'different subject' => [self::SECOND_COMPOSITION_ID, self::EPISODE_ID],
            'missing card UUID' => [null, self::EPISODE_ID],
            'missing episode' => [self::PATIENT_ID, null],
        ];
    }

    #[DataProvider('invalidPreliminaryContexts')]
    public function test_preliminary_lookup_requires_a_matching_subject_and_read_context(?string $cardUuid, ?string $episode): void
    {
        $person = $this->person();
        $record = $this->storeDocument($this->details(), $person, $episode);
        $person->uuid = $cardUuid;

        $this->expectException(ModelNotFoundException::class);
        Repository::composition()->findPreliminaryForCardOrFail($person, $record->uuid, CompositionType::TEMP_DISABILITY);
    }

    public function test_uuid_only_refresh_preserves_the_stored_type_only_for_the_same_focus(): void
    {
        $person = $this->person();
        $focus = ['value' => 'bbbbbbbb-0000-4000-8000-000000000002'];
        $type = ['coding' => [['system' => 'eHealth/resources', 'code' => 'preperson']], 'text' => 'Unidentified'];
        $this->storeDocument($this->details(['section' => ['focus' => $focus + ['type' => $type]]]), $person);

        $same = $this->storeDocument($this->details(['section' => ['focus' => $focus]]), $person);
        $this->assertEquals($type, $same->toDetail()['section']['focus']['type']);

        $changed = $this->storeDocument($this->details(), $person);
        $this->assertSame(self::PATIENT_ID, $changed->sectionFocusUuid);
        $this->assertSame('person', $changed->toDetail()['section']['focus']['type']['coding'][0]['code']);
    }

    public function test_identifier_types_preserve_omitted_text_and_coding_for_the_same_resource(): void
    {
        $person = $this->person();
        $author = $this->details()['author'];
        $links = static fn(array $type) => [[
            'code' => 'appends', 'targetIdentifier' => ['value' => self::SECOND_COMPOSITION_ID, 'type' => $type],
        ]];
        $document = $this->details([
            'author' => $author + ['type' => ['text' => 'Doctor A', 'coding' => [['code' => 'employee']]]],
            'relatesTo' => $links(['text' => 'Previous', 'coding' => [['code' => 'composition']]]),
        ]);
        $stored = $this->storeDocument($document, $person);
        $summary = ['identifier' => $document['identifier'], 'status' => 'PRELIMINARY'];
        $details = new CompositionDetails($summary + [
            'author' => $author + ['type' => ['coding' => [['code' => 'specialist']]]],
            'relatesTo' => $links(['coding' => [['code' => 'composition']]]),
        ]);
        $data = objectMapper()->map($details, new CompositionData($person));
        $updated = Repository::composition()->syncOne($person, $data);
        $this->assertSame($stored->authorId, $updated->authorId);
        $this->assertSame('Doctor A', $updated->author->type->sole()->text);
        $this->assertSame('Previous', $updated->relatedIdentifiers->sole()->type->sole()->text);
        $this->assertNull($data->author->type->text);
        $this->assertNull($data->relatesTo[0]->targetIdentifier->type->text);

        $updated = $this->storeDocument($summary + [
            'author' => $author + ['type' => ['text' => null]],
            'relatesTo' => $links(['text' => 'Renamed']),
        ], $person);
        $this->assertNull($updated->author->type->sole()->text);
        $this->assertSame('specialist', $updated->author->type->sole()->coding->sole()->code);
        $this->assertSame('Renamed', $updated->relatedIdentifiers->sole()->type->sole()->text);
    }

    public function test_partial_events_keep_omitted_fields_but_allow_explicit_clears(): void
    {
        $person = $this->person();
        $document = $this->details();
        $document['event'][0]['code'] = ['coding' => [['code' => 'COMPOSITION_VALIDITY_PERIOD']]];
        $event = $this->storeDocument($document, $person)->events->sole()->load(['code', 'period']);
        $summary = ['identifier' => $document['identifier'], 'status' => 'PRELIMINARY'];
        $sync = fn(array $item) => $this->storeDocument($summary + ['event' => [$item]], $person);

        $changed = $sync(['period' => ['start' => '2026-08-02T00:00:01Z']]);
        $this->assertSame('02.08.2026', $changed->eventPeriodStartDate);
        $this->assertSame('10.08.2026', $changed->eventPeriodEndDate);
        $this->assertSame($event->codeId, $changed->events->sole()->codeId);
        $this->assertSame($event->period->id, $changed->eventPeriod->id);
        $renamed = $sync(['code' => ['text' => 'Validity']]);
        $this->assertSame('COMPOSITION_VALIDITY_PERIOD', $renamed->events->sole()->code->coding->sole()->code);
        $this->assertSame('Validity', $sync(['code' => $document['event'][0]['code']])->events->sole()->code->text);
        $this->assertSame('10.08.2026', $sync(['code' => null])->eventPeriodEndDate);
        $this->assertModelMissing($event->code);
        $cleared = $sync(['period' => ['end' => null]]);
        $this->assertSame('02.08.2026', $cleared->eventPeriodStartDate);
        $this->assertSame('', $cleared->eventPeriodEndDate);
        $this->assertNull($sync(['period' => null])->eventPeriod);
    }

    public function test_store_local_mirrors_the_conclusion_with_its_real_identifier(): void
    {
        $person = $this->person();

        $composition = $this->storeDocument(
            $this->details(),
            $person,
            self::EPISODE_ID,
        );

        $this->assertNotNull($composition);
        $this->assertSame(self::COMPOSITION_ID, $composition->uuid);
        $this->assertSame($person->id, $composition->personId);
        $this->assertSame(CompositionType::TEMP_DISABILITY, $composition->type);
        $this->assertSame(CompositionStatus::PRELIMINARY, $composition->status);
        $this->assertSame(self::ENCOUNTER_ID, $composition->encounterUuid);
        $this->assertSame(self::EPISODE_ID, $composition->episodeOfCareUuid);
        $this->assertSame('ТН-0001', $composition->title);
    }

    public function test_mapping_uses_the_last_extension_per_code_and_preserves_the_signing_document(): void
    {
        $document = $this->details(['extension' => [
            ['valueCode' => 'IS_ACCIDENT', 'valueBoolean' => true],
            ['valueCode' => 'IS_INTOXICATED', 'valueBoolean' => 1],
            ['valueCode' => 'IS_FOREIGN_TREATMENT', 'valueBoolean' => '0'],
            ['valueCode' => 'IS_FORCE_RENEW', 'valueBoolean' => '1'],
            ['valueCode' => 'IS_ACCIDENT', 'valueBoolean' => 0],
        ]]);
        $details = new CompositionDetails($document);
        $data = objectMapper()->map($details, CompositionData::class);

        $this->assertFalse($data->isAccident);
        $this->assertTrue($data->isIntoxicated);
        $this->assertFalse($data->isForeignTreatment);
        $this->assertTrue($data->isForceRenew);
        $this->assertSame($document, $details->document);
    }

    public function test_store_local_flattens_extensions_into_their_columns(): void
    {
        $composition = $this->storeDocument($this->details([
            'extension' => [
                ['valueCode' => 'INFORM_WITH', 'valueUuid' => 'aaaaaaaa-0000-4000-8000-000000000001'],
                ['valueCode' => 'IS_ACCIDENT', 'valueBoolean' => true],
                ['valueCode' => 'TREATMENT_VIOLATION', 'valueString' => 'reject_recommendation'],
                ['valueCode' => 'TREATMENT_VIOLATION_DATE', 'valueDate' => '2026-08-15'],
            ],
        ]), $this->person());

        $this->assertSame('aaaaaaaa-0000-4000-8000-000000000001', $composition->informWithUuid);
        $this->assertTrue($composition->isAccident);
        $this->assertSame('reject_recommendation', $composition->treatmentViolation);
        $this->assertSame('2026-08-15', $composition->treatmentViolationDate->format('Y-m-d'));
    }

    public function test_case_verification_accepts_reordered_links_but_rejects_a_changed_secondary_target(): void
    {
        $document = $this->details(['status' => 'FINAL', 'relatesTo' => [
            ['code' => 'appends', 'targetIdentifier' => ['value' => self::SECOND_COMPOSITION_ID]],
            ['code' => 'amends', 'targetIdentifier' => ['value' => '49c195cc-900d-4a43-9058-738b103fed6a']],
        ]]);
        $record = $this->storeDocument($document, $this->person());
        $repository = Repository::composition();

        $document['relatesTo'] = array_reverse($document['relatesTo']);
        $fresh = objectMapper()->map(new CompositionDetails($document), CompositionData::class);
        $this->assertTrue($repository->matchesDisabilityCaseRecord($record, $fresh, true));

        $document['relatesTo'][1]['targetIdentifier']['value'] = '3aa0532f-7511-42d0-bc3a-113a863cb397';
        $changed = objectMapper()->map(new CompositionDetails($document), CompositionData::class);
        $this->assertFalse($repository->matchesDisabilityCaseRecord($record, $changed, true));
    }

    public function test_reordered_partial_links_keep_their_own_types_and_remove_only_detached_targets(): void
    {
        $person = $this->person();
        $first = ['code' => 'replaces', 'targetIdentifier' => ['value' => self::SECOND_COMPOSITION_ID]];
        $second = ['code' => 'replaces', 'targetIdentifier' => ['value' => '49c195cc-900d-4a43-9058-738b103fed6a']];
        $typed = $second;
        $typed['targetIdentifier']['type'] = ['text' => 'Predecessor', 'coding' => [
            ['system' => 'eHealth/resources', 'code' => 'composition'], ['system' => 'other', 'code' => 'original'],
        ]];
        $record = $this->storeDocument($this->details(['relatesTo' => [$first, $typed]]), $person);
        [$removed, $kept] = $record->relatedIdentifiers;
        $removedType = $removed->type->sole();
        $removedCoding = $removedType->coding->sole();
        $summary = ['identifier' => ['value' => $record->uuid], 'status' => 'PRELIMINARY'];
        $first['targetIdentifier']['type'] = ['text' => 'Updated label'];
        $swapped = $this->storeDocument($summary + ['relatesTo' => [$second, $first]], $person);
        $this->assertSame([$kept->id, $removed->id], $swapped->relatedIdentifiers->modelKeys());
        $this->assertEquals($typed, $swapped->toDetail()['relatesTo'][0]);
        $this->assertSame('Updated label', $swapped->relatedIdentifiers[1]->type->sole()->text);
        $this->assertSame($removedCoding->id, $swapped->relatedIdentifiers[1]->type->sole()->coding->sole()->id);

        $reduced = $this->storeDocument($summary + ['relatesTo' => [$second]], $person);
        $this->assertSame($kept->id, $reduced->relatedIdentifiers->sole()->id);
        $this->assertModelMissing($removed);
        $this->assertModelMissing($removedType);
        $this->assertModelMissing($removedCoding);
        $cleared = $this->storeDocument($summary + ['relatesTo' => []], $person);
        $this->assertCount(0, $cleared->relatedIdentifiers);
        $this->assertModelMissing($kept);
    }

    public function test_repeated_typed_links_update_their_own_codings_under_strict_lazy_loading(): void
    {
        $person = $this->person();
        $links = [];
        foreach (['appends', 'amends'] as $code) {
            $links[] = ['code' => $code, 'targetIdentifier' => [
                'value' => (string) Str::uuid(), 'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'composition']]],
            ]];
        }
        $this->storeDocument($this->details(['relatesTo' => $links]), $person);
        $links[1]['targetIdentifier']['type']['text'] = 'Amended conclusion';
        $wasStrict = Model::preventsLazyLoading();
        Model::preventLazyLoading();
        try {
            $updated = $this->storeDocument($this->details(['relatesTo' => $links]), $person);
            $this->assertEquals($links, $updated->toDetail()['relatesTo']);
        } finally {
            Model::preventLazyLoading($wasStrict);
        }
    }

    public function test_a_case_and_a_repeated_page_load_the_clinical_read_context_in_batches(): void
    {
        $person = $this->person();
        $page = [];
        $links = [];
        for ($i = 0; $i < 5; $i++) {
            $uuid = (string) Str::uuid();
            $page[] = $this->details([
                'identifier' => ['value' => $uuid], 'status' => 'FINAL', 'episodeOfCare' => ['value' => self::EPISODE_ID],
                'relatesTo' => $links,
            ]);
            $links = [['code' => 'appends', 'targetIdentifier' => ['value' => $uuid]]];
        }
        $repository = Repository::composition();
        $repository->sync($person, new CompositionGetMany($page));
        $last = $repository->findForContinuation($person, $uuid);
        $wasStrict = Model::preventsLazyLoading();
        Model::preventLazyLoading();
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $chain = $repository->disabilityCase($last);
            $this->assertSame(collect($page)->pluck('identifier.value')->all(), $chain->pluck('uuid')->all());
            $this->assertLessThan(25, count(DB::getQueryLog()));

            DB::flushQueryLog();
            $synced = $repository->sync($person, new CompositionGetMany($page));
            $this->assertLessThan(55, count(DB::getQueryLog()));
            DB::flushQueryLog();
            foreach ($chain as $index => $record) {
                $this->assertTrue($record->hasReadContext);
                $this->assertSame($record->readContext(), $synced[$index]->readContext());
                $this->assertNotNull($record->authorUuid);
                $this->assertSame($person->uuid, $record->sectionFocusUuid);
            }
            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            Model::preventLazyLoading($wasStrict);
        }
    }

    public function test_circular_continuation_links_cannot_supply_a_case_start(): void
    {
        $person = $this->person();
        $this->storeDocument($this->details([
            'status' => 'AMENDED',
            'relatesTo' => [['code' => 'transforms', 'targetIdentifier' => ['value' => self::SECOND_COMPOSITION_ID]]],
        ]), $person);
        $last = $this->storeDocument($this->details([
            'identifier' => ['value' => self::SECOND_COMPOSITION_ID], 'status' => 'FINAL',
            'relatesTo' => [['code' => 'appends', 'targetIdentifier' => ['value' => self::COMPOSITION_ID]]],
        ]), $person);

        $this->expectException(CompositionGuardException::class);
        Repository::composition()->disabilityCase($last);
    }

    public function test_repeated_page_import_preserves_search_order_and_local_identity(): void
    {
        $person = $this->person();
        $page = new CompositionGetMany([
            4 => ['identifier' => ['value' => self::SECOND_COMPOSITION_ID], 'status' => 'FINAL'],
            2 => $this->details(),
        ]);
        $repository = Repository::composition();

        $first = $repository->sync($person, $page);
        $again = $repository->sync($person, $page);

        $this->assertSame([self::SECOND_COMPOSITION_ID, self::COMPOSITION_ID], $first->pluck('uuid')->all());
        $this->assertSame(self::PATIENT_ID, $first->first()->subjectUuid);
        $this->assertSame($first->pluck('id')->all(), $again->pluck('id')->all());
        $this->assertSame(2, Composition::forPatient($person)->count());
    }

    public function test_stale_search_results_cannot_reopen_a_signed_or_closed_record_or_erase_its_details(): void
    {
        $person = $this->person();
        $repository = Repository::composition();
        $signed = $this->storeDocument($this->details(['status' => 'FINAL']), $person);
        $other = ['identifier' => ['value' => self::SECOND_COMPOSITION_ID], 'status' => 'FINAL'];
        $results = $repository->sync($person, new CompositionGetMany([$this->details(['title' => null]), $other]));
        $this->assertSame([self::COMPOSITION_ID, self::SECOND_COMPOSITION_ID], $results->pluck('uuid')->all());
        $this->assertSame(CompositionStatus::FINAL, $signed->refresh()->status);
        $this->assertSame('ТН-0001', $signed->title);

        $this->storeDocument($this->details(['status' => 'ENTERED_IN_ERROR']), $person);
        $repository->sync($person, new CompositionGetMany([$this->details(['status' => 'FINAL'])]));
        $this->assertSame(CompositionStatus::ENTERED_IN_ERROR, $signed->refresh()->status);
    }

    public function test_a_page_cannot_claim_another_patients_uuid_even_when_the_subject_is_omitted(): void
    {
        $person = $this->person();
        $other = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'FEMALE']);
        $original = $this->storeDocument($this->details(), $person);
        $summary = ['identifier' => ['value' => self::SECOND_COMPOSITION_ID], 'status' => 'PRELIMINARY'];
        $foreign = $this->storeDocument($summary, $other);

        try {
            Repository::composition()->sync($person, new CompositionGetMany([
                $this->details(['status' => 'FINAL', 'event' => []]), $summary,
            ]));
            $this->fail('A page claimed a document owned by another patient.');
        } catch (InvalidArgumentException) {
            $this->assertSame($other->id, $foreign->refresh()->personId);
            $this->assertSame(CompositionStatus::PRELIMINARY, $original->refresh()->status);
            $this->assertCount(1, $original->events);
        }
    }

    public function test_foreign_subject_rejects_the_entire_page(): void
    {
        $person = $this->person();
        $original = $this->storeDocument($this->details(), $person);
        $page = new CompositionGetMany([
            ['identifier' => ['value' => self::COMPOSITION_ID], 'status' => 'FINAL', 'event' => []],
            ['identifier' => ['value' => self::SECOND_COMPOSITION_ID], 'status' => 'FINAL', 'subject' => ['value' => self::ENCOUNTER_ID]],
        ]);

        try {
            Repository::composition()->sync($person, $page);
            $this->fail('A page containing another subject must be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertSame(CompositionStatus::PRELIMINARY, $original->fresh()->status);
            $this->assertSame(1, $original->events()->count());
            $this->assertSame(1, Composition::forPatient($person)->count());
        }
    }

    public function test_a_later_narrower_refresh_does_not_erase_stored_details(): void
    {
        $person = $this->person();

        $this->storeDocument($this->details(), $person, self::EPISODE_ID);
        Repository::composition()->sync($person, new CompositionGetMany([[
            'identifier' => ['value' => self::COMPOSITION_ID],
            'status' => 'FINAL',
        ]]));

        $composition = Composition::whereUuid(self::COMPOSITION_ID)->first();

        $this->assertSame(CompositionStatus::FINAL, $composition->status);
        $this->assertSame('ТН-0001', $composition->title, 'Title must survive a narrower refresh.');
        $this->assertSame(self::ENCOUNTER_ID, $composition->encounterUuid);
        $this->assertSame(self::PATIENT_ID, data_get($composition->toDetail(), 'section.focus.value'));
        $this->assertSame($this->details()['event'], $composition->toDetail()['event']);
        $this->assertSame('FINAL', $composition->toDetail()['status']);
    }

    public function test_explicit_null_clears_the_title_without_erasing_omitted_details(): void
    {
        $person = $this->person();
        $original = $this->storeDocument($this->details(), $person, self::EPISODE_ID);
        $updated = $this->storeDocument([
            'identifier' => ['value' => self::COMPOSITION_ID],
            'status' => 'FINAL',
            'title' => null,
        ], $person);

        $this->assertNull($updated->title);
        $this->assertEquals($original->date, $updated->date);
        $this->assertSame(self::ENCOUNTER_ID, $updated->encounterUuid);
    }

    public function test_partial_category_updates_preserve_omitted_values_without_changing_the_incoming_dto(): void
    {
        $person = $this->person();
        $document = $this->details();
        $document['category']['text'] = 'Sickness';
        $category = $this->storeDocument($document, $person)->categoryConcept;
        $coding = $category->coding->sole();
        $summary = ['identifier' => $document['identifier'], 'status' => 'PRELIMINARY'];

        $details = new CompositionDetails($summary + ['category' => ['coding' => []]]);
        $data = objectMapper()->map($details, new CompositionData($person));
        $updated = Repository::composition()->syncOne($person, $data);

        $this->assertSame($category->id, $updated->categoryId);
        $this->assertSame('Sickness', $updated->categoryConcept->text);
        $this->assertModelMissing($coding);
        $this->assertNull($data->category->text);

        $restored = $this->storeDocument($document, $person);
        $restoredCoding = $restored->categoryConcept->coding->sole();
        $cleared = $this->storeDocument($summary + ['category' => ['text' => null]], $person);
        $this->assertNull($cleared->categoryConcept->text);
        $this->assertSame($restoredCoding->id, $cleared->categoryConcept->coding->sole()->id);
    }

    public function test_only_explicit_nulls_remove_owned_concepts_and_identifiers_from_partial_results(): void
    {
        $person = $this->person();
        $record = $this->storeDocument($this->details(), $person);
        $category = $record->categoryConcept;
        $focus = $record->sectionFocus;
        $type = $focus->type->sole();
        $coding = $type->coding->sole();
        $summary = ['identifier' => ['value' => $record->uuid], 'status' => 'FINAL'];
        $repository = Repository::composition();
        $repository->sync($person, new CompositionGetMany([$summary + ['section' => []]]));
        $this->assertSame($focus->id, $record->refresh()->sectionFocusId);
        $this->assertSame($category->id, $record->categoryId);

        $repository->sync($person, new CompositionGetMany([$summary + ['section' => ['focus' => null], 'category' => null]]));
        $this->assertNull($record->refresh()->sectionFocusUuid);
        $this->assertNull($record->category);
        $this->assertSame(self::PATIENT_ID, $record->subjectUuid);
        $this->assertSame(CompositionType::TEMP_DISABILITY, $record->type);
        foreach ([$focus, $category, $type, $coding] as $removed) {
            $this->assertModelMissing($removed);
        }
    }

    public function test_repeated_synchronization_reuses_fhir_records(): void
    {
        $person = $this->person();
        $composition = $this->storeDocument($this->details(), $person, self::EPISODE_ID);
        $identifiers = \App\Models\MedicalEvents\Sql\Identifier::count();
        $concepts = \App\Models\MedicalEvents\Sql\CodeableConcept::count();

        $updated = $this->storeDocument($this->details(), $person, self::EPISODE_ID);

        $this->assertSame($composition->id, $updated->id);
        $this->assertSame($identifiers, \App\Models\MedicalEvents\Sql\Identifier::count());
        $this->assertSame($concepts, \App\Models\MedicalEvents\Sql\CodeableConcept::count());
        $this->assertSame($composition->eventPeriod->id, $updated->events->sole()->period()->sole()->id);
    }

    public function test_registry_authentication_alias_and_ticket_survive_partial_refreshes(): void
    {
        $person = $this->person();
        $alias = ['valueCode' => 'AUTHORIZE_WITH', 'valueUuid' => (string) Str::uuid()];
        $preferred = ['valueCode' => 'INFORM_WITH', 'valueUuid' => (string) Str::uuid()];
        $ticket = ['valueCode' => 'ERLN_DISABILITY_TICKET', 'valueString' => '0001-1234-5678'];
        $this->storeDocument($this->details(['extension' => [$alias, $ticket]]), $person);
        $summary = ['identifier' => ['value' => self::COMPOSITION_ID], 'status' => 'PRELIMINARY'];
        $record = $this->storeDocument($summary, $person);
        $this->assertSame($alias['valueUuid'], $record->informWithUuid);
        $this->assertSame($ticket['valueString'], $record->erlnDisabilityTicket);
        $this->assertContains($ticket, $record->toDetail()['extension']);

        $record = $this->storeDocument($summary + ['extension' => [$preferred, $alias]], $person);
        $this->assertSame($preferred['valueUuid'], $record->informWithUuid);
        $this->assertNull($record->erlnDisabilityTicket);
    }

    public function test_empty_extension_list_replaces_previous_flags(): void
    {
        $person = $this->person();
        $this->storeDocument($this->details(['extension' => [['valueCode' => 'IS_ACCIDENT', 'valueBoolean' => true]]]), $person);
        $updated = $this->storeDocument($this->details(['extension' => []]), $person);

        $this->assertSame([], $updated->toDetail()['extension']);
        $this->assertNull($updated->isAccident);
    }

    public function test_normalized_integrations_replace_the_previous_snapshot_atomically(): void
    {
        $composition = $this->storeDocument($this->details(), $this->person());
        $this->storeIntegrations($composition, [
            ['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'ERROR'],
            ['component' => 'DRACS', 'type' => 'CHECK_DRACS', 'taskStatus' => 'PENDING'],
        ]);
        $this->assertSame('ERROR', $composition->erln?->integrationStatus);
        $this->storeIntegrations($composition, [
            ['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'integrationStatus' => 'SUCCESS',
                'details' => ['SL_NUM' => '1234'], 'updatedAt' => '2026-10-01T10:00:00Z'],
        ]);
        $this->assertCount(1, $composition->integrations);
        $this->assertSame('SUCCESS', $composition->erln?->integrationStatus);
        $this->assertSame('1234', $composition->erln->recordNumber);
        $this->storeIntegrations($composition, []);
        $this->assertNull($composition->erln);
    }

    public function test_a_late_integration_snapshot_cannot_erase_a_newer_result_or_its_number(): void
    {
        $record = $this->storeDocument($this->details(['status' => 'FINAL']), $this->person());
        $stale = $record->fresh('integrations');
        $erln = ['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD'];
        $this->storeIntegrations($record, [$erln + [
            'integrationStatus' => 'SUCCESS', 'updatedAt' => '2026-09-05T13:10:00.000001+03:00', 'details' => ['SL_NUM' => '1234'],
        ]]);
        foreach ([['updatedAt' => '2026-09-05 10:10:00'], []] as $timestamp) {
            $this->storeIntegrations($stale, [
                ['component' => 'DRACS', 'type' => 'CHECK_DRACS', 'updatedAt' => '2026-09-05T10:15:00Z'],
                $erln + ['integrationStatus' => 'ERROR'] + $timestamp,
            ]);
            $this->assertSame('SUCCESS', $stale->erln->integrationStatus);
            $this->assertSame('1234', $record->integrations()->sole()->recordNumber);
        }
        $this->storeIntegrations($record, [$erln + ['integrationStatus' => 'ERROR', 'updatedAt' => '2026-09-05T10:10:00.000002Z']]);
        $this->assertSame('ERROR', $record->erln->integrationStatus);
    }

    public function test_document_and_sync_instants_use_kyiv_time_only_for_display(): void
    {
        $this->travelTo('2026-01-02 00:15:00.123456');
        $composition = $this->storeDocument($this->details([
            'date' => '2026-01-01 22:10:00.987654',
            'event' => [['period' => ['start' => '2026-01-01T22:10:00Z']]],
            'extension' => [['valueCode' => 'TREATMENT_VIOLATION_DATE', 'valueDate' => '2026-01-01']],
        ]), $this->person())->fresh();

        $this->assertSame('02.01.2026', $composition->compositionDateFormatted);
        $this->assertSame('2026-01-01T22:10:00.987654Z', $composition->toDetail()['date']);
        $this->assertSame('2026-01-01T22:15:00.123456Z', $composition->syncedAt->toISOString());
        $this->assertSame('01.01.2026', $composition->eventPeriodStartDate);
        $this->assertSame('2026-01-01', $composition->treatmentViolationDate->toDateString());
    }

    public function test_integration_timestamps_preserve_the_same_instant_across_offsets(): void
    {
        $composition = $this->storeDocument($this->details(), $this->person());
        $item = ['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD'];

        foreach (['2026-09-02T00:10:00+03:00', '2026-09-01T21:10:00Z', '2026-09-01 21:10:00'] as $timestamp) {
            $this->storeIntegrations($composition, [$item + ['updatedAt' => $timestamp]]);
            $integration = $composition->integrations()->sole();

            $this->assertSame('2026-09-01T21:10:00Z', $integration->ehealthUpdatedAt->utc()->toIso8601ZuluString(), $timestamp);
            $this->assertSame('2026-09-02T00:10:00+03:00', $integration->toDetail()['updatedAt'], $timestamp);
        }

        $this->storeIntegrations($composition, [$item + ['updatedAt' => '2026-09-02T00:10:00.987654+03:00']]);
        $integration = $composition->integrations()->sole();
        $this->assertSame('2026-09-01T21:10:00.987654Z', $integration->ehealthUpdatedAt->toISOString());
        $this->assertSame('2026-09-02T00:10:00.987654+03:00', $integration->toDetail()['updatedAt']);

        $this->storeIntegrations($composition, []);
        $this->storeIntegrations($composition, [$item]);
        $this->assertNull($composition->integrations()->sole()->ehealthUpdatedAt);
    }

    public function test_failed_storage_rolls_back_fhir_records(): void
    {
        $person = $this->person();
        $before = \App\Models\MedicalEvents\Sql\Identifier::count();

        try {
            $this->storeDocument($this->details(['date' => 'not-a-date']), $person);
            $this->fail('Invalid date must prevent persistence.');
        } catch (\Carbon\Exceptions\InvalidFormatException) {
            $this->assertSame($before, \App\Models\MedicalEvents\Sql\Identifier::count());
            $this->assertSame(0, Composition::count());
        }
    }

    public function test_a_document_cannot_be_saved_for_another_patient(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->storeDocument($this->details(['subject' => ['value' => self::ENCOUNTER_ID]]), $this->person());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function details(array $overrides = []): array
    {
        return array_merge([
            'identifier' => ['value' => self::COMPOSITION_ID],
            'status' => 'PRELIMINARY',
            'title' => 'ТН-0001',
            'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => 'TEMP_DISABILITY']]],
            'category' => ['coding' => [['system' => 'COMPOSITION_CATEGORIES', 'code' => 'SICKNESS']]],
            'date' => '2026-08-13T10:00:00Z',
            'encounter' => ['value' => self::ENCOUNTER_ID],
            'author' => ['value' => '43cc2161-1c2b-481b-a618-77e35817f850'],
            'custodian' => ['value' => 'bbbbbbbb-0000-4000-8000-000000000001'],
            'subject' => ['value' => self::PATIENT_ID],
            'section' => ['focus' => ['value' => self::PATIENT_ID]],
            'event' => [['period' => ['start' => '2026-08-01T00:00:01Z', 'end' => '2026-08-10T20:59:59Z']]],
        ], $overrides);
    }

    private function person(): Person
    {
        return Person::create([
            'uuid' => self::PATIENT_ID,
            'first_name' => 'Пацієнт',
            'last_name' => 'Якийсь',
            'birth_date' => '2001-02-23',
            'gender' => 'MALE',
        ]);
    }

}
