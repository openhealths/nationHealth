<?php

declare(strict_types=1);

use App\Core\ExtendedMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends ExtendedMigration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up(): void
    {
        $addedColumns = [];

        Schema::table('device_dispenses', static function (Blueprint $table) use (&$addedColumns) {
            if (!Schema::hasColumn('device_dispenses', 'primary_source')) {
                $table->boolean('primary_source')->nullable();
                $addedColumns[] = 'primary_source';
            }

            if (!Schema::hasColumn('device_dispenses', 'report_origin_id')) {
                $table->foreignId('report_origin_id')->nullable()->constrained('codeable_concepts');
                $addedColumns[] = 'report_origin_id';
            }

            if (!Schema::hasColumn('device_dispenses', 'external_performer')) {
                $table->string('external_performer')->nullable();
                $addedColumns[] = 'external_performer';
            }

            if (!Schema::hasColumn('device_dispenses', 'external_provider')) {
                $table->json('external_provider')->nullable();
                $addedColumns[] = 'external_provider';
            }

            if (!Schema::hasColumn('device_dispenses', 'payment_id')) {
                $table->string('payment_id')->nullable();
                $addedColumns[] = 'payment_id';
            }

            if (!Schema::hasColumn('device_dispenses', 'payment_amount')) {
                $table->decimal('payment_amount', 12, 2)->nullable();
                $addedColumns[] = 'payment_amount';
            }

            if (!Schema::hasColumn('device_dispenses', 'ehealth_inserted_by')) {
                $table->uuid('ehealth_inserted_by')->nullable();
                $addedColumns[] = 'ehealth_inserted_by';
            }

            if (!Schema::hasColumn('device_dispenses', 'ehealth_updated_by')) {
                $table->uuid('ehealth_updated_by')->nullable();
                $addedColumns[] = 'ehealth_updated_by';
            }

            if (!Schema::hasColumn('device_dispenses', 'subject_id')) {
                $table->foreignId('subject_id')->nullable()->constrained('identifiers');
                $addedColumns[] = 'subject_id';
            }
        });

        $this->backup($addedColumns);
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down(): void
    {
        $addedColumns = $this->restore();

        if ($addedColumns === null) {
            throw new RuntimeException('Device dispense migration backup is missing.');
        }

        if (empty($addedColumns)) {
            return;
        }

        Schema::table('device_dispenses', static function (Blueprint $table) use ($addedColumns) {
            foreach ($addedColumns as $column) {
                if (!Schema::hasColumn('device_dispenses', $column)) {
                    continue;
                }

                if (in_array($column, ['subject_id', 'report_origin_id'], true)) {
                    $table->dropConstrainedForeignId($column);
                } else {
                    $table->dropColumn($column);
                }
            }
        });
    }
};