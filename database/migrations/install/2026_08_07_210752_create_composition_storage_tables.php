<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('composition_relations')) {
            Schema::create('composition_relations', static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('composition_id')->constrained()->cascadeOnDelete();
                $table->foreignId('identifier_id')->unique()->constrained();
                $table->string('code');
                $table->unsignedInteger('position');
                $table->unique(['composition_id', 'position']);
            });
        }
        if (!Schema::hasTable('composition_integrations')) {
            Schema::create('composition_integrations', static function (Blueprint $table): void {
                $table->id();
                $table->foreignId('composition_id')->index()->constrained('compositions')->cascadeOnDelete();
                $table->string('component');
                $table->string('type');
                $table->string('integration_status')->nullable();
                $table->string('task_status')->nullable();
                $table->string('record_number')->nullable();
                $table->text('status_message')->nullable();
                $table->timestampTz('ehealth_updated_at', 6)->nullable();
                $table->timestamps();
                $table->string('status_code')->nullable();
                $table->jsonb('details')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('composition_integrations');
        Schema::dropIfExists('composition_relations');
    }
};
