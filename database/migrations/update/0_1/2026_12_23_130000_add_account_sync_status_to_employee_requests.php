<?php

declare(strict_types=1);

use App\Enums\JobStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Existing approved requests need a first account check after the upgrade.
     * Add each missing index independently of the column.
     *
     * @return void
     */
    public function up(): void
    {
        if (!Schema::hasColumn('employee_requests', 'account_sync_status')) {
            Schema::table('employee_requests', static function (Blueprint $table): void {
                $table->enum('account_sync_status', [JobStatus::COMPLETED->value, JobStatus::SUSPENDED->value])->nullable();
            });
        }

        $accountSyncColumns = ['legal_entity_id', 'employee_id', 'account_sync_status'];

        if (!Schema::hasIndex('employee_requests', $accountSyncColumns)) {
            Schema::table('employee_requests', static function (Blueprint $table) use ($accountSyncColumns): void {
                $table->index($accountSyncColumns, 'employee_requests_account_sync_idx');
            });
        }

        if (!Schema::hasIndex('employees', ['legal_entity_id', 'party_id'])) {
            Schema::table('employees', static function (Blueprint $table): void {
                $table->index(['legal_entity_id', 'party_id']);
            });
        }
    }

    /**
     * Preserve account sync statuses and both indexes when rolling back the update.
     *
     * @return void
     */
    public function down(): void
    {
        // The install migrations also create these objects. Dropping the column would erase saved statuses.
        // On older databases, rollback also keeps the column and indexes added by this update.
        // They are compatible with the previous application code, and keeping them preserves the sync data.
    }
};
