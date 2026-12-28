<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Enums\Composition\CompositionAction;
use App\Enums\Composition\CompositionExtension;
use App\Enums\JobStatus;
use App\Jobs\ProcessComposition;
use App\Models\EhealthJob;
use App\Models\MedicalEvents\Sql\Composition;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CompositionStorageMigrationTest extends TestCase
{
    use CompositionTestFixtures;
    use RefreshCompositionDatabase;

    public function test_fresh_install_has_typed_clinical_fields_and_separate_technical_records(): void
    {
        $this->assertSame('pgsql', DB::getDriverName());
        $this->assertSame('testing', DB::getDatabaseName());
        $this->assertGreaterThan(0, DB::transactionLevel());

        // Replay only this module inside the test transaction, including Laravel's filename checks.
        foreach (['composition_events', 'composition_integrations', 'composition_relations', 'composition_operations', 'compositions'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('migrations')->where('migration', 'like', '%composition%')->delete();
        $migrator = app('migrator');
        $migrator->run(glob(database_path('migrations/install/*composition*.php')));

        foreach (['extension', 'data', 'async_job_id', 'async_job_status', 'erln_status', 'relates_to_code', 'relates_to_target_id'] as $column) {
            $this->assertFalse(Schema::hasColumn('compositions', $column));
        }
        foreach (CompositionExtension::cases() as $field) {
            $this->assertTrue(Schema::hasColumn('compositions', $field->column()));
        }
        $this->assertFalse(Schema::hasTable('composition_operations'));
        $this->assertTrue(Schema::hasIndex('ehealth_links', 'composition_job_href_unique', 'unique'));
        $this->assertTrue(Schema::hasColumns('compositions', ['draft_revision', 'synced_at']));
        $this->assertFalse(Schema::hasColumn('compositions', 'ehealth_updated_at'));
        $this->assertTrue(Schema::hasColumns('composition_relations', ['composition_id', 'identifier_id', 'code', 'position']));
        $this->assertTrue(Schema::hasColumns('composition_integrations', ['status_code', 'details']));
        $this->assertTrue(Schema::hasColumns('composition_events', ['composition_id', 'code_id', 'position']));
        $installed = $this->compositionSchema();
        $draft = DB::table('compositions')->insertGetId(['status' => 'DRAFT']);

        $updates = glob(database_path('migrations/update/0_1/*composition*.php'));
        $this->assertNotEmpty($migrator->run($updates));
        $this->assertFalse(Schema::hasTable('composition_operations'));
        $this->assertSame($installed, $this->compositionSchema());
        $this->assertDatabaseHas('compositions', ['id' => $draft, 'uuid' => null, 'draft_revision' => 0]);
        $this->assertSame([], $migrator->run($updates));
    }

    public function test_direct_upgrade_preserves_clinical_values_and_job_history(): void
    {
        $installed = $this->compositionSchema();
        $this->restorePreviousStorage();
        $target = DB::table('identifiers')->insertGetId(['value' => (string) Str::uuid()]);
        $id = DB::table('compositions')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'status' => 'FINAL',
            'title' => 'Local conclusion',
            'is_accident' => false,
            'relates_to_code' => 'transforms',
            'relates_to_target_id' => $target,
            'ehealth_inserted_at' => '2026-01-02T00:10:00+02:00',
            'ehealth_updated_at' => '2026-01-01T22:12:00Z',
        ]);
        DB::table('composition_integrations')->insert([
            'composition_id' => $id,
            'component' => 'ERLN',
            'type' => 'CREATE_ERLN_RECORD',
            'record_number' => '001234',
            'ehealth_updated_at' => '2026-01-01T22:15:00Z',
        ]);
        $job = EhealthJob::create([
            'processing_method' => 'ASYNC',
            'status' => 'FAILED',
            'response_data' => ['errors' => ['Integration rejected']],
        ]);
        DB::table('composition_operations')->insert([
            'composition_id' => $id,
            'ehealth_job_id' => $job->id,
            'remote_job_id' => 'failed/retry',
            'operation' => 'ERLN_RETRY',
        ]);

        $paths = $this->pendingUpdates();
        $this->assertSame($paths, app('migrator')->run($paths));
        $this->assertSame([], app('migrator')->run($paths));
        $this->assertFalse(Schema::hasTable('composition_operations'));
        $this->assertSame($installed, $this->compositionSchema());
        $record = Composition::findOrFail($id);
        $this->assertSame('Local conclusion', $record->title);
        $this->assertFalse($record->isAccident);
        $this->assertNull($record->isIntoxicated);
        $this->assertSame(0, $record->draftRevision);
        $this->assertDatabaseHas('composition_relations', ['composition_id' => $id, 'identifier_id' => $target, 'code' => 'transforms', 'position' => 0]);
        $this->assertSame($job->id, $record->latestSubmission->ehealthJobId);
        $this->assertSame('failed/retry', $record->latestSubmission->remoteJobId);
        $this->assertSame(CompositionAction::ERLN_RETRY, $record->latestSubmission->action);
        $this->assertSame('FAILED', $record->latestSubmission->resultStatus);
        $this->assertSame('Integration rejected', $record->latestSubmission->errorMessage);
        $integration = $record->integrations()->sole();
        $this->assertSame('001234', $integration->toDetail()['details']['SL_NUM']);
        $this->assertSame('2026-01-01T22:10:00Z', $record->ehealthInsertedAt->toIso8601ZuluString());
        $this->assertSame('2026-01-01T22:12:00Z', $record->syncedAt->toIso8601ZuluString());
        $this->assertSame('2026-01-01T22:15:00Z', $integration->ehealthUpdatedAt->toIso8601ZuluString());

        $instant = '2026-01-01T23:59:59.999999Z';
        $record->update(['ehealth_inserted_at' => $instant, 'synced_at' => $instant]);
        $integration->update(['ehealth_updated_at' => $instant]);
        $this->assertSame($instant, $record->refresh()->ehealthInsertedAt->toISOString());
        $this->assertSame($instant, $record->syncedAt->toISOString());
        $this->assertSame($instant, $integration->refresh()->ehealthUpdatedAt->toISOString());
    }

    public function test_poll_queued_before_upgrade_completes_the_migrated_draft_without_resubmitting(): void
    {
        ['person' => $person, 'employee' => $employee] = $this->compositionFixture();
        $this->restorePreviousStorage();
        $encounter = (string) Str::uuid();
        $uuid = (string) Str::uuid();
        $job = EhealthJob::create([
            'processing_method' => 'ASYNC',
            'status' => 'PENDING',
            'request_data' => [
                'form' => ['subjectUuid' => $person->uuid, 'sectionFocusUuid' => $person->uuid],
                'selectedEncounter' => ['uuid' => $encounter],
            ],
            'response_data' => ['id' => 'pending-create', 'status' => 'PENDING'],
        ]);
        DB::table('composition_operations')->insert([
            'id' => 999999,
            'person_id' => $person->id,
            'ehealth_job_id' => $job->id,
            'remote_job_id' => 'pending-create',
            'operation' => 'CREATE',
            'composition_type' => 'TEMP_DISABILITY',
            'author_uuid' => $employee->uuid,
            'episode_uuid' => (string) Str::uuid(),
            'encounter_uuid' => $encounter,
            'created_at' => now()->subDay(),
            'updated_at' => now(),
        ]);

        app('migrator')->run($this->pendingUpdates());
        $draft = Composition::forPatient($person)->sole();
        $link = $draft->latestSubmission;
        $this->assertNull($draft->uuid);
        $this->assertSame($job->id, $link->ehealthJobId);
        $this->assertSame($job->response_data, $link->job->response_data);
        $this->assertSame($person->uuid, $link->submissionSnapshot['form']['subjectUuid']);
        $this->assertTrue($link->createdAt->isYesterday());

        $worker = $this->previousPoll($job->id);
        $this->assertInstanceOf(ProcessComposition::class, $worker);
        $worker->withFakeBatch(options: ['token' => Crypt::encryptString('composition-test-token'), 'user' => auth()->user()]);
        $this->fakeEHealth([
            '*/composition/job/pending-create' => Http::response(['status' => 'DONE', 'links' => [['href' => "/composition/$uuid"]]]),
            "*/composition/$uuid/episode/*" => Http::response([
                'identifier' => ['value' => $uuid],
                'status' => 'PRELIMINARY',
                'type' => ['coding' => [['code' => 'TEMP_DISABILITY', 'system' => 'COMPOSITION_TYPES']]],
                'subject' => ['value' => $person->uuid],
                'author' => ['value' => $employee->uuid],
                'encounter' => ['value' => $encounter],
            ]),
        ]);
        $worker->withFakeQueueInteractions()->handle();

        $worker->assertNotReleased();
        $this->assertSame($uuid, $draft->refresh()->uuid);
        $this->assertSame(JobStatus::COMPLETED->value, $job->refresh()->status);
        Http::assertSentCount(2);
        Http::assertNotSent(fn($request) => $request->method() !== 'GET');
    }

    public function test_rollback_stops_before_removing_clinical_data_or_resetting_draft_revisions(): void
    {
        $migrator = app('migrator');
        $paths = $this->pendingUpdates();
        $migrator->run($paths);
        $history = $migrator->getRepository()->getRan();
        $record = DB::table('compositions')->insertGetId(['status' => 'DRAFT', 'draft_revision' => 4]);
        $target = DB::table('identifiers')->insertGetId(['value' => (string) Str::uuid()]);
        DB::table('composition_relations')->insert(['composition_id' => $record, 'identifier_id' => $target, 'code' => 'appends', 'position' => 0]);
        DB::table('composition_integrations')->insert([
            'composition_id' => $record, 'component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD',
            'status_code' => 'RETRY', 'details' => '{"SL_NUM":"456"}',
        ]);

        try {
            $migrator->rollback($paths);
            $this->fail('Rollback must stop before removing clinical fields.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('forward fix', $exception->getMessage());
        }

        $this->assertSame($history, $migrator->getRepository()->getRan());
        $this->assertDatabaseHas('compositions', ['id' => $record, 'draft_revision' => 4]);
        $this->assertDatabaseHas('composition_relations', ['composition_id' => $record, 'identifier_id' => $target, 'code' => 'appends']);
        $this->assertDatabaseHas('composition_integrations', ['composition_id' => $record, 'status_code' => 'RETRY', 'details->SL_NUM' => '456']);
    }

    private function previousPoll(int $jobId): ProcessComposition
    {
        // Minimal queue payload from the previous worker, including its protected Eloquent attributes.
        return unserialize('O:35:"App\Jobs\CompositionAsyncProcessing":6:{'
            . serialize('legalEntity') . 'N;'
            . serialize("\0*\0nextEntity") . 'N;'
            . serialize("\0*\0isFirstLogin") . 'b:0;'
            . serialize("\0*\0page") . 'i:1;'
            . serialize('standalone') . 'b:1;'
            . 's:9:"operation";O:49:"App\Models\MedicalEvents\Sql\CompositionOperation":2:{'
            . serialize("\0*\0table") . serialize('composition_operations')
            . serialize("\0*\0attributes") . serialize(['id' => 999999, 'ehealth_job_id' => $jobId]) . '}}');
    }

    private function restorePreviousStorage(): void
    {
        Schema::drop('composition_relations');
        Schema::table('ehealth_links', static fn(Blueprint $table) => $table->dropIndex('composition_job_href_unique'));
        Schema::table('compositions', static function (Blueprint $table): void {
            $table->dropColumn(['draft_revision', 'erln_disability_ticket']);
            $table->uuid('uuid')->change();
            $table->string('relates_to_code')->nullable();
            $table->foreignId('relates_to_target_id')->nullable()->constrained('identifiers');
            $table->renameColumn('synced_at', 'ehealth_updated_at');
        });
        Schema::table('compositions', static function (Blueprint $table): void {
            $table->timestampTz('ehealth_inserted_at', 0)->nullable()->change();
            $table->timestampTz('ehealth_updated_at', 0)->nullable()->change();
        });
        Schema::table('composition_integrations', static function (Blueprint $table): void {
            $table->dropColumn(['status_code', 'details']);
            $table->timestampTz('ehealth_updated_at', 0)->nullable()->change();
        });
        Schema::create('composition_operations', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('composition_id')->nullable()->constrained('compositions')->nullOnDelete();
            $table->foreignId('ehealth_job_id')->constrained('ehealth_jobs');
            $table->string('remote_job_id')->unique();
            $table->string('operation');
            $table->string('composition_type')->nullable();
            $table->foreignId('person_id')->nullable()->constrained('persons')->nullOnDelete();
            $table->foreignId('preperson_id')->nullable()->constrained('prepersons')->nullOnDelete();
            $table->uuid('encounter_uuid')->nullable();
            $table->uuid('episode_uuid')->nullable();
            $table->uuid('author_uuid')->nullable();
            $table->timestamps();
        });
    }

    private function pendingUpdates(): array
    {
        $paths = glob(database_path('migrations/update/0_1/2026_12_*composition*.php'));
        DB::table('migrations')->whereIn('migration', array_map(static fn($path) => basename($path, '.php'), $paths))->delete();

        return $paths;
    }

    private function compositionSchema(): array
    {
        $schema = [];
        foreach (['compositions', 'composition_events', 'composition_relations', 'composition_integrations', 'ehealth_links'] as $table) {
            $columns = collect(Schema::getColumns($table))->sortBy('name')->values()->all();
            $schema[$table] = [$columns, Schema::getIndexes($table), Schema::getForeignKeys($table)];
        }

        return $schema;
    }
}
