<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('approvals', 'authentication_method_id')) {
            Schema::table('approvals', static function (Blueprint $table) {
                // A method removed from the patient during synchronization leaves the approvals made earlier in place
                $table->dropForeign(['authentication_method_id']);
                $table->foreign('authentication_method_id')
                    ->references('id')
                    ->on('authentication_methods')
                    ->nullOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('approvals', 'authentication_method_id')) {
            Schema::table('approvals', static function (Blueprint $table) {
                $table->dropForeign(['authentication_method_id']);
                $table->foreign('authentication_method_id')
                    ->references('id')
                    ->on('authentication_methods');
            });
        }
    }
};
