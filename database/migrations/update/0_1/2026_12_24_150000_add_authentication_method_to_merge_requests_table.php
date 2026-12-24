<?php

declare(strict_types=1);

use App\Enums\Person\AuthenticationMethod;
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
        Schema::table('merge_requests', static function (Blueprint $table) {
            if (!Schema::hasColumn('merge_requests', 'authentication_method')) {
                $table->enum('authentication_method', AuthenticationMethod::values())->nullable()->after('status')
                    ->comment("Method chosen for the merge, which the requests list doesn't carry");
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('merge_requests', static function (Blueprint $table) {
            if (Schema::hasColumn('merge_requests', 'authentication_method')) {
                $table->dropColumn('authentication_method');
            }
        });
    }
};
