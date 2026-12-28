<?php

declare(strict_types=1);

use App\Models\MedicalEvents\Sql\Composition;
use App\Models\MedicalEvents\Sql\CompositionEvent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('compositions', 'relates_to_target_id')) {
            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE compositions, composition_events, periods IN SHARE ROW EXCLUSIVE MODE');
        }

        $this->moveRelationships();
        $this->moveFirstEventPeriods();

        Schema::table('compositions', static function (Blueprint $table): void {
            $table->dropConstrainedForeignId('relates_to_target_id');
            $table->dropColumn('relates_to_code');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restoring a single relationship would lose clinical data. Use a forward fix.');
    }

    private function moveRelationships(): void
    {
        $incomplete = DB::table('compositions')
            ->whereNotNull('relates_to_code')->whereNull('relates_to_target_id')
            ->orWhereNotNull('relates_to_target_id')->whereRaw("trim(coalesce(relates_to_code, '')) = ''")
            ->value('id');
        if ($incomplete !== null) {
            throw new RuntimeException("Incomplete relationship on Composition {$incomplete}.");
        }

        (require __DIR__ . '/../../install/2026_08_07_210752_create_composition_storage_tables.php')->up();
        DB::table('composition_relations')->insertUsing(
            ['composition_id', 'identifier_id', 'code', 'position'],
            DB::table('compositions')->whereNotNull('relates_to_target_id')
                ->select(['id', 'relates_to_target_id', 'relates_to_code', DB::raw('0')]),
        );
    }

    private function moveFirstEventPeriods(): void
    {
        // Only the first event stored its period on the Composition itself.
        $periods = DB::table('periods')->where('periodable_type', Composition::class);
        DB::table('composition_events')->insertOrIgnoreUsing(
            ['composition_id', 'position'],
            (clone $periods)->select(['periodable_id', DB::raw('0')]),
        );

        $firstEvents = DB::table('composition_events')->where('position', 0)->select('id');
        $periods->update([
            'periodable_id' => (clone $firstEvents)->whereColumn('composition_id', 'periods.periodable_id'),
            'periodable_type' => CompositionEvent::class,
        ]);

        $conflict = DB::table('periods')->where('periodable_type', CompositionEvent::class)
            ->whereIn('periodable_id', $firstEvents)
            ->groupBy('periodable_id')->havingRaw('count(*) > 1')->value('periodable_id');
        if ($conflict !== null) {
            throw new RuntimeException("Multiple periods for Composition event {$conflict}.");
        }
    }
};
