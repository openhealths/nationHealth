<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('compositions', 'synced_at')) {
            return;
        }

        Schema::table('compositions', static function (Blueprint $table): void {
            $table->renameColumn('ehealth_updated_at', 'synced_at');
        });
        Schema::table('compositions', static function (Blueprint $table): void {
            $table->uuid('uuid')->nullable()->change();
            $table->unsignedInteger('draft_revision')->default(0);
            // The October update uses the current extension enum if it runs for the first time today.
            $table->text('erln_disability_ticket')->nullable()->change(Schema::hasColumn('compositions', 'erln_disability_ticket'));
            $table->timestampTz('ehealth_inserted_at', 6)->nullable()->change();
            $table->timestampTz('synced_at', 6)->nullable()->change();
        });

        Schema::table('composition_integrations', static function (Blueprint $table): void {
            $table->timestampTz('ehealth_updated_at', 6)->nullable()->change();
            $table->string('status_code')->nullable();
            $table->jsonb('details')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("CREATE UNIQUE INDEX composition_job_href_unique ON ehealth_links (href) WHERE entity = 'job' AND href LIKE '/composition/job/%'");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Removing drafts and integration details would lose data. Use a forward fix.');
    }
};
