<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('care_plans', static function (Blueprint $table): void {
            $table->foreignId('author_id')->nullable()->change();
            $table->date('period_start')->nullable()->change();

            foreach ([
                'managing_organization_id' => 'identifiers',
                'author_reference_id' => 'identifiers',
                'terms_of_service_concept_id' => 'codeable_concepts',
                'subject_reference_id' => 'identifiers',
                'status_reason_id' => 'codeable_concepts',
                'based_on_id' => 'identifiers',
                'part_of_id' => 'identifiers',
            ] as $column => $referenceTable) {
                if (!Schema::hasColumn('care_plans', $column)) {
                    $table->foreignId($column)->nullable()->constrained($referenceTable);
                }
            }

            if (!Schema::hasColumn('care_plans', 'intent')) {
                $table->string('intent')->nullable();
            }
            if (!Schema::hasColumn('care_plans', 'details_synced_at')) {
                $table->timestamp('details_synced_at')->nullable();
            }
            if (!Schema::hasIndex('care_plans', 'care_plans_entity_person_uuid_unique', 'unique')) {
                $table->unique(['legal_entity_id', 'person_id', 'uuid'], 'care_plans_entity_person_uuid_unique');
            }
        });

        Schema::table('care_plan_activities', static function (Blueprint $table): void {
            $table->foreignId('author_id')->nullable()->change();

            foreach ([
                'care_plan_reference_id' => 'identifiers',
                'location_identifier_id' => 'identifiers',
                'performer_identifier_id' => 'identifiers',
                'program_identifier_id' => 'identifiers',
                'status_reason_concept_id' => 'codeable_concepts',
                'remaining_quantity_id' => 'quantities',
            ] as $column => $referenceTable) {
                if (!Schema::hasColumn('care_plan_activities', $column)) {
                    $table->foreignId($column)->nullable()->constrained($referenceTable);
                }
            }

            if (!Schema::hasColumn('care_plan_activities', 'remaining_quantity_type')) {
                $table->string('remaining_quantity_type')->nullable();
            }
            if (!Schema::hasColumn('care_plan_activities', 'scheduled_timing')) {
                $table->json('scheduled_timing')->nullable();
            }
            if (!Schema::hasColumn('care_plan_activities', 'scheduled_string')) {
                $table->text('scheduled_string')->nullable();
            }
            if (!Schema::hasColumn('care_plan_activities', 'details_synced_at')) {
                $table->timestamp('details_synced_at')->nullable();
            }
            if (!Schema::hasIndex('care_plan_activities', 'care_plan_activities_plan_uuid_unique', 'unique')) {
                $table->unique(['care_plan_id', 'uuid'], 'care_plan_activities_plan_uuid_unique');
            }
        });

        foreach (['care_plan_contributors' => ['care_plan_id', 'care_plans', 'identifier_id', 'identifiers'],
            'care_plan_activity_authors' => ['activity_id', 'care_plan_activities', 'identifier_id', 'identifiers'],
            'care_plan_activity_reason_codes' => ['activity_id', 'care_plan_activities', 'concept_id', 'codeable_concepts'],
            'care_plan_activity_goal_concepts' => ['activity_id', 'care_plan_activities', 'concept_id', 'codeable_concepts'],
            'care_plan_activity_outcome_concepts' => ['activity_id', 'care_plan_activities', 'concept_id', 'codeable_concepts']] as $name => [$ownerColumn, $ownerTable, $valueColumn, $valueTable]) {
            if (Schema::hasTable($name)) {
                continue;
            }

            Schema::create($name, static function (Blueprint $table) use ($ownerColumn, $ownerTable, $valueColumn, $valueTable): void {
                $table->id();
                $table->foreignId($ownerColumn)->constrained($ownerTable)->cascadeOnDelete();
                $table->foreignId($valueColumn)->constrained($valueTable);
                $table->unsignedInteger('position');
                $table->unique([$ownerColumn, $valueColumn]);
            });
        }
    }

    /** Recovery uses the pre-cutover backup; narrowing shared primitive columns would lose data. */
    public function down(): void
    {
        throw new RuntimeException(__('Care Plan FHIR storage requires a forward fix or restoration of the pre-cutover backup.'));
    }
};
