<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_request_requests', static function (Blueprint $table): void {
            $table->foreignId('employee_id')->nullable()->change();
            $table->decimal('quantity', 24, 10)->nullable()->change();
            $table->timestamp('started_at', 6)->nullable()->change();
            $table->timestamp('ended_at', 6)->nullable()->change();
            foreach ([
                'code_identifier_id' => 'identifiers',
                'program_identifier_id' => 'identifiers',
                'requester_employee_id' => 'identifiers',
                'requester_legal_entity_id' => 'identifiers',
                'subject_identifier_id' => 'identifiers',
                'quantity_id' => 'quantities',
                'remaining_quantity_id' => 'quantities',
                'status_reason_id' => 'codeable_concepts',
            ] as $column => $referenceTable) {
                if (!Schema::hasColumn('service_request_requests', $column)) {
                    $table->foreignId($column)->nullable()->constrained($referenceTable);
                }
            }

            if (!Schema::hasColumn('service_request_requests', 'occurrence_date_time')) {
                $table->timestamp('occurrence_date_time', 6)->nullable();
            }
            if (!Schema::hasColumn('service_request_requests', 'clinical_status')) {
                $table->string('clinical_status')->nullable();
            }
            if (!Schema::hasColumn('service_request_requests', 'program_processing_status')) {
                $table->string('program_processing_status')->nullable();
            }
            if (!Schema::hasIndex('service_request_requests', ['program_processing_status'])) {
                $table->index('program_processing_status');
            }
            if (!Schema::hasColumn('service_request_requests', 'authored_on')) {
                $table->timestampTz('authored_on', 6)->nullable();
            }
            if (!Schema::hasColumn('service_request_requests', 'explanatory_letter')) {
                $table->text('explanatory_letter')->nullable();
            }
            if (!Schema::hasColumn('service_request_requests', 'details_synced_at')) {
                $table->timestamp('details_synced_at')->nullable();
            }
        });

        if (Schema::hasTable('service_request_references')) {
            return;
        }

        Schema::create('service_request_references', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_request_id')->constrained('service_request_requests')->cascadeOnDelete();
            $table->foreignId('identifier_id')->constrained('identifiers');
            $table->string('collection');
            $table->unsignedInteger('position');
            $table->unique(['service_request_id', 'collection', 'position'], 'service_request_reference_position_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException(__('Service Request FHIR recovery requires a forward fix or restoration of the matching pre-cutover backup.'));
    }
};
