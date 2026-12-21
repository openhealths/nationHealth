<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Person\Person;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CompositionFhirMigrationTest extends TestCase
{
    use DatabaseTransactions;
    use StoresCompositionDocuments;

    private const string RELATIONSHIPS = 'migrations/update/0_1/2026_12_25_120002_normalize_composition_relationships.php';

    public function test_upgrade_moves_only_the_first_period_and_preserves_existing_events(): void
    {
        $person = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '1990-01-01', 'gender' => 'MALE']);
        $composition = Composition::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $person->id,
            'status' => 'PRELIMINARY', 'title' => 'Existing conclusion',
        ]);
        $periodId = DB::table('periods')->insertGetId([
            'periodable_type' => Composition::class, 'periodable_id' => $composition->id,
            'start' => '2026-10-25 08:09:10.123456',
        ]);

        $event = $composition->events()->create(['position' => 0]);
        $second = $composition->events()->create(['position' => 1]);
        $secondPeriod = $second->period()->create(['start' => '2026-10-26']);
        $this->restorePreviousRelationships();
        app('migrator')->run([database_path(self::RELATIONSHIPS)]);

        $this->assertSame($periodId, $event->period()->sole()->id);
        $this->assertSame($secondPeriod->id, $second->period()->sole()->id);
        $this->assertSame('2026-10-25T08:09:10.123456Z', $composition->fresh()->toDetail()['event'][0]['period']['start']);
        $updated = $this->storeDocument([
            'identifier' => ['value' => $composition->uuid],
            'status' => $composition->status->value,
            'date' => '2026-10-26T07:32:54.791768Z',
            'extension' => [['valueCode' => 'IS_ACCIDENT', 'valueBoolean' => false]],
            'event' => [],
        ], $person);

        $this->assertSame($composition->id, $updated->id);
        $this->assertSame('Existing conclusion', $updated->title);
        $this->assertSame(false, $updated->fresh()->isAccident);
        $this->assertDatabaseMissing('periods', ['id' => $periodId]);
        $this->assertModelMissing($secondPeriod);
        $this->assertSame('2026-10-26T07:32:54.791768Z', $updated->fresh()->toDetail()['date']);
        foreach ([['compositions', 'date'], ['periods', 'start'], ['periods', 'end']] as [$table, $column]) {
            $precision = DB::table('information_schema.columns')->where('table_schema', 'public')
                ->where('table_name', $table)->where('column_name', $column)->value('datetime_precision');
            $this->assertSame(6, (int) $precision);
        }
    }

    public function test_incomplete_relationship_preserves_source_columns_until_corrected(): void
    {
        $this->restorePreviousRelationships();
        $id = DB::table('compositions')->insertGetId(['status' => 'FINAL', 'relates_to_code' => 'replaces']);

        try {
            app('migrator')->run([database_path(self::RELATIONSHIPS)]);
            $this->fail('A missing target must stop the transfer.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Incomplete relationship', $exception->getMessage());
        }

        $this->assertDatabaseHas('compositions', ['id' => $id, 'relates_to_code' => 'replaces', 'relates_to_target_id' => null]);
        $target = DB::table('identifiers')->insertGetId(['value' => (string) Str::uuid()]);
        DB::table('compositions')->where('id', $id)->update(['relates_to_target_id' => $target]);
        app('migrator')->run([database_path(self::RELATIONSHIPS)]);
        $this->assertDatabaseHas('composition_relations', ['composition_id' => $id, 'identifier_id' => $target, 'code' => 'replaces']);
    }

    public function test_conflicting_first_periods_roll_back_all_transfers_and_allow_retry(): void
    {
        $first = Composition::create(['status' => 'DRAFT']);
        $second = Composition::create(['status' => 'FINAL']);
        $event = $second->events()->create(['position' => 0]);
        $conflict = $event->period()->create(['start' => '2026-10-24']);
        foreach ([$first, $second] as $record) {
            DB::table('periods')->insert([
                'periodable_type' => Composition::class, 'periodable_id' => $record->id,
                'start' => '2026-10-25 00:00:01',
            ]);
        }

        $this->restorePreviousRelationships();
        try {
            app('migrator')->run([database_path(self::RELATIONSHIPS)]);
            $this->fail('Two periods for the first event must stop the transfer.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Multiple periods', $exception->getMessage());
        }
        $this->assertFalse(Schema::hasTable('composition_relations'));
        $this->assertModelExists($conflict);
        $this->assertFalse($first->events()->exists());
        $this->assertSame(2, DB::table('periods')->where('periodable_type', Composition::class)->count());

        $conflict->delete();
        app('migrator')->run([database_path(self::RELATIONSHIPS)]);
        $this->assertSame('25.10.2026', $first->fresh()->eventPeriodStartDate);
        $this->assertSame($event->id, $second->fresh()->eventPeriod->periodable_id);
        $this->assertDatabaseMissing('periods', ['periodable_type' => Composition::class]);
    }

    private function restorePreviousRelationships(): void
    {
        DB::table('migrations')->where('migration', basename(self::RELATIONSHIPS, '.php'))->delete();
        Schema::drop('composition_relations');
        Schema::table('compositions', static function (Blueprint $table): void {
            $table->string('relates_to_code')->nullable();
            $table->foreignId('relates_to_target_id')->nullable()->constrained('identifiers');
        });
    }
}
