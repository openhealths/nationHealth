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
        Schema::table('medication_request_requests', static function (Blueprint $table): void {
            $table->decimal('medication_qty', 24, 10)->nullable()->change();
            if (!Schema::hasColumn('medication_request_requests', 'details_synced_at')) {
                $table->timestamp('details_synced_at')->nullable();
            }
            if (!Schema::hasColumn('medication_request_requests', 'signed_prescription_pending')) {
                $table->boolean('signed_prescription_pending')->default(false);
            }
            if (!Schema::hasIndex('medication_request_requests', ['signed_prescription_pending'])) {
                $table->index('signed_prescription_pending');
            }
            if (!Schema::hasColumn('medication_request_requests', 'authored_on')) {
                $table->string('authored_on', 40)->nullable();
            }
            if (!Schema::hasColumn('medication_request_requests', 'quantity_id')) {
                $table->foreignId('quantity_id')->nullable()->constrained('quantities');
            }
            if (!Schema::hasColumn('medication_request_requests', 'container_quantity_id')) {
                $table->foreignId('container_quantity_id')->nullable()->constrained('quantities');
            }
            if (!Schema::hasColumn('medication_request_requests', 'dispense_valid_from')) {
                $table->date('dispense_valid_from')->nullable();
            }
            if (!Schema::hasColumn('medication_request_requests', 'dispense_valid_to')) {
                $table->date('dispense_valid_to')->nullable();
            }
            if (!Schema::hasColumn('medication_request_requests', 'rejected_at')) {
                $table->timestampTz('rejected_at', 6)->nullable();
            }
            if (!Schema::hasColumn('medication_request_requests', 'rejected_by_uuid')) {
                $table->uuid('rejected_by_uuid')->nullable();
            }
            if (!Schema::hasColumn('medication_request_requests', 'blocked_to')) {
                $table->timestampTz('blocked_to', 6)->nullable();
            }
            if (!Schema::hasColumn('medication_request_requests', 'reject_reason')) {
                $table->text('reject_reason')->nullable();
            }
            if (!Schema::hasColumn('medication_request_requests', 'reject_reason_code')) {
                $table->string('reject_reason_code')->nullable();
            }
            if (!Schema::hasColumn('medication_request_requests', 'block_reason')) {
                $table->text('block_reason')->nullable();
            }
            if (!Schema::hasColumn('medication_request_requests', 'block_reason_code')) {
                $table->string('block_reason_code')->nullable();
            }
        });

        Schema::table('dosage_instructions', static function (Blueprint $table): void {
            if (!Schema::hasColumn('dosage_instructions', 'position')) {
                $table->unsignedInteger('position')->nullable();
            }
            if (!Schema::hasColumn('dosage_instructions', 'additional_instruction')) {
                $table->json('additional_instruction')->nullable();
            }
            if (!Schema::hasColumn('dosage_instructions', 'as_needed_codeable_concept')) {
                $table->json('as_needed_codeable_concept')->nullable();
            }
            if (!Schema::hasColumn('dosage_instructions', 'site')) {
                $table->json('site')->nullable();
            }
            foreach (['route', 'method', 'max_dose_per_period', 'max_dose_per_administration', 'max_dose_per_lifetime'] as $column) {
                $table->text($column)->nullable()->change();
            }
        });

        if (Schema::hasTable('medication_request_references')) {
            return;
        }

        Schema::create('medication_request_references', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('medication_request_id')->constrained('medication_request_requests')->cascadeOnDelete();
            $table->foreignId('identifier_id')->constrained('identifiers');
            $table->string('field');
            $table->unsignedInteger('position');
            $table->unique(['medication_request_id', 'field', 'position'], 'medication_request_reference_position_unique');
            $table->unique('identifier_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException(__('Medication FHIR storage requires a forward fix or restoration of the pre-cutover backup.'));
    }
};
