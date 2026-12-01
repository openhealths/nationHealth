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
        Schema::table('confidant_persons', static function (Blueprint $table) {
            if (!Schema::hasColumn('confidant_persons', 'verification_status')) {
                $table->string('verification_status')
                    ->nullable()
                    ->after('active_to')
                    ->comment('Dictionary PERSONS_RELATIONSHIP_VERIFICATION_STATUSES');
            }

            if (!Schema::hasColumn('confidant_persons', 'verification_reason')) {
                $table->string('verification_reason')
                    ->nullable()
                    ->after('verification_status')
                    ->comment('Dictionary PERSONS_RELATIONSHIP_VERIFICATION_REASONS');
            }

            if (!Schema::hasColumn('confidant_persons', 'verification_comment')) {
                $table->text('verification_comment')->nullable()->after('verification_reason');
            }
        });

        Schema::table('documents', static function (Blueprint $table) {
            if (!Schema::hasColumn('documents', 'record_type')) {
                $table->string('record_type')
                    ->nullable()
                    ->after('active_to')
                    ->comment('Dictionary DOCUMENT_RELATIONSHIP_RECORD_TYPE, set for confidant relationship documents');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('confidant_persons', static function (Blueprint $table) {
            foreach (['verification_status', 'verification_reason', 'verification_comment'] as $column) {
                if (Schema::hasColumn('confidant_persons', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('documents', static function (Blueprint $table) {
            if (Schema::hasColumn('documents', 'record_type')) {
                $table->dropColumn('record_type');
            }
        });
    }
};
