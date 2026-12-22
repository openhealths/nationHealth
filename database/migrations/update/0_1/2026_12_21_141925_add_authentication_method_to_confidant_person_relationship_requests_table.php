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
        Schema::table('confidant_person_relationship_requests', static function (Blueprint $table) {
            if (!Schema::hasColumn('confidant_person_relationship_requests', 'authentication_method')) {
                $table->string('authentication_method')->nullable()->after('documents')
                    ->comment('Method the request is approved with, which neither the listing nor the details carry');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('confidant_person_relationship_requests', static function (Blueprint $table) {
            if (Schema::hasColumn('confidant_person_relationship_requests', 'authentication_method')) {
                $table->dropColumn('authentication_method');
            }
        });
    }
};
