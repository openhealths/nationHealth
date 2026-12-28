<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Models\Person\Person;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class CompositionFhirFidelityTest extends TestCase
{
    use DatabaseTransactions;
    use StoresCompositionDocuments;

    public function test_clearing_an_event_code_and_removing_an_event_delete_only_their_owned_concepts(): void
    {
        $person = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '1990-01-01', 'gender' => 'MALE']);
        $document = ['identifier' => ['value' => (string) Str::uuid()], 'status' => 'PRELIMINARY'];
        $event = ['code' => ['coding' => [['system' => 'COMPOSITION_EVENTS', 'code' => 'test']]]];
        $record = $this->storeDocument($document + ['event' => [$event, $event, $event]], $person);
        [$cleared, $kept, $removed] = $record->events()->with('code.coding')->get()->all();

        $this->storeDocument($document + ['event' => [['code' => null], $event]], $person);

        $this->assertNull($cleared->fresh()->codeId);
        $this->assertModelMissing($removed);
        foreach ([$cleared, $removed] as $event) {
            $this->assertModelMissing($event->code);
            $this->assertModelMissing($event->code->coding->sole());
        }
        $this->assertSame($kept->codeId, $kept->fresh()->codeId);
        $this->assertModelExists($kept->code->coding->sole());
    }

    public function test_complete_details_preserve_false_codes_events_and_fractional_utc(): void
    {
        $person = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '1990-01-01', 'gender' => 'MALE']);
        $concept = ['text' => 'Full concept', 'coding' => [
            ['system' => 'one', 'code' => 'a'],
            ['system' => 'two', 'code' => 'b'],
        ]];
        $details = [
            'identifier' => ['value' => (string) Str::uuid()], 'status' => 'PRELIMINARY',
            'date' => '2026-10-24T00:41:12.123456+03:00',
            'type' => $concept, 'category' => $concept,
            'subject' => ['value' => $person->uuid, 'type' => $concept],
            'extension' => [['valueCode' => 'IS_ACCIDENT', 'valueBoolean' => false]],
            'event' => [['code' => $concept, 'period' => ['start' => '2026-10-24T00:41:12.123456+03:00', 'end' => '2026-10-24T01:41:12.123456+03:00']],
                ['code' => $concept, 'period' => ['start' => '2026-10-25T00:00:01Z']]],
        ];
        $composition = $this->storeDocument($details, $person);
        $result = $composition->toDetail();
        $this->assertSame('2026-10-23T21:41:12.123456Z', $result['date']);
        $this->assertSame($details['extension'], $result['extension']);
        $this->assertEquals($concept, $result['type']);
        $this->assertEquals($concept, $result['category']);
        $this->assertEquals($details['subject'], $result['subject']);
        $this->assertEquals($concept, $result['event'][0]['code']);
        $this->assertCount(2, $result['event']);
        $this->assertSame('2026-10-23T21:41:12.123456Z', $result['event'][0]['period']['start']);
        $this->assertSame('2026-10-25T00:00:01Z', $result['event'][1]['period']['start']);
        $periods = $composition->events->pluck('period');
        foreach ($composition->events as $event) {
            $this->assertTrue($event->period->periodable->is($event));
        }
        $details['status'] = 'FINAL';
        $updated = $this->storeDocument(['identifier' => $details['identifier'], 'status' => $details['status']], $person)->toDetail();
        $this->assertSame($result['event'], $updated['event']);
        $this->assertSame($result['extension'], $updated['extension']);
        $concept['coding'] = [$concept['coding'][1]];
        $details['subject']['type'] = $concept;
        $details['extension'] = [];
        $details['event'] = [];
        $updated = $this->storeDocument($details, $person)->toDetail();
        $this->assertEquals($concept, $updated['subject']['type']);
        $this->assertSame([], $updated['extension']);
        $this->assertSame([], $updated['event']);
        $this->assertSame('2026-10-23T21:41:12.123456Z', $updated['date']);
        $composition = $composition->fresh();
        $this->assertSame(0, $composition->events()->count());
        foreach ($periods as $period) {
            $this->assertModelMissing($period);
        }
    }
}
