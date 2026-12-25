<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class PostgresSequences
{
    /**
     * Advance sequences that fell behind after an import with explicit IDs.
     * A dry run reports stale sequences without updating them.
     *
     * @return array{changes: array<string, int>, cached: array<string, int>} Maximum IDs by table and skipped cache sizes by sequence.
     */
    public function sync(bool $dryRun = false): array
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return ['changes' => [], 'cached' => []];
        }

        // Find non-cycling sequences in the current schema that increment an id column by one.
        // format('%I.%I', ...) and pg_get_serial_sequence quote identifiers for use in subsequent queries.
        $tables = DB::select(<<<'SQL'
            SELECT format('%I.%I', table_schema, table_name) AS name, seqcache,
                   pg_get_serial_sequence(format('%I.%I', table_schema, table_name), column_name) AS sequence
            FROM information_schema.columns
            JOIN pg_sequence ON seqrelid = pg_get_serial_sequence(
                format('%I.%I', table_schema, table_name), column_name
            )::regclass
            WHERE table_schema = current_schema() AND column_name = 'id'
              AND seqincrement = 1 AND NOT seqcycle
            ORDER BY name
            SQL, [], false);

        $changes = [];
        $cached = [];

        foreach ($tables as $table) {
            // last_value includes reserved IDs, and setval cannot clear other sessions' caches.
            if ($table->seqcache > 1) {
                $cached[$table->sequence] = $table->seqcache;

                continue;
            }

            // Skip empty tables and up-to-date sequences without blocking writes.
            $max = $this->staleMax($table->name, $table->sequence);
            if ($max === null) {
                continue;
            }

            if (!$dryRun) {
                $max = DB::transaction(function () use ($table) {
                    // Concurrent inserts may have advanced the sequence while we waited for the lock.
                    // Recheck under the lock because setval can also move a sequence backward.
                    DB::statement("LOCK TABLE {$table->name} IN SHARE ROW EXCLUSIVE MODE");
                    $max = $this->staleMax($table->name, $table->sequence);
                    if ($max !== null) {
                        // Passing true marks MAX(id) as already used, so nextval() returns MAX(id) + 1.
                        DB::statement('SELECT setval(?::regclass, ?, true)', [$table->sequence, $max]);
                    }

                    return $max;
                });
            }

            if ($max !== null) {
                $changes[$table->name] = $max;
            }
        }

        return ['changes' => $changes, 'cached' => $cached];
    }

    /**
     * Check whether the next sequence value would be at or below the table's maximum ID.
     *
     * @param string $table Schema-qualified table name formatted by PostgreSQL.
     * @param string $sequence Sequence name returned by pg_get_serial_sequence().
     * @return int|null Maximum ID if the sequence is stale, or null if the table is empty or the sequence is current.
     */
    protected function staleMax(string $table, string $sequence): ?int
    {
        // When is_called is false, nextval() returns last_value itself.
        // If last_value equals MAX(id), that would reuse an existing ID.
        return DB::selectOne(
            "SELECT highest.id FROM (SELECT max(id) AS id FROM {$table}) highest, {$sequence}
             WHERE highest.id > last_value OR (highest.id = last_value AND NOT is_called)",
            [],
            false,
        )?->id;
    }
}
