<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up(): void
    {
        if (!Schema::hasTable('person_markers')) {
            Schema::create('person_markers', static function (Blueprint $table): void {
                $table->comment('Additional markers of an identified patient.');
                $table->id();
                $table->foreignId('person_id')->constrained('persons');
                $table->string('code')->comment('PERSON_MARKER_CODES dictionary');
                $table->string('value');
                $table->string('reason')->nullable();
                $table->timestamp('ehealth_updated_at');
                $table->uuid('ehealth_updated_by');
                $table->timestamps();

                $table->unique(['person_id', 'code']);
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('person_markers');
    }
};
