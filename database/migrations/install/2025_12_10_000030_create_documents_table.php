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
        Schema::create('documents', static function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->string('number');
            $table->string('issued_by')->nullable();
            $table->string('issuing_country')
                ->nullable()
                ->comment('Dictionary ISSUING_COUNTRY - country that issued the document');
            $table->date('issued_at')->nullable();
            $table->date('expiration_date')->nullable();
            $table->date('active_to')->nullable();
            $table->string('record_type')
                ->nullable()
                ->comment('Dictionary DOCUMENT_RELATIONSHIP_RECORD_TYPE, set for confidant relationship documents');
            $table->morphs('documentable');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
