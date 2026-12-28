<?php

declare(strict_types=1);

use App\Models\MedicalEvents\Sql\Composition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('composition_operations')) {
            return;
        }

        DB::table('composition_operations as operations')
            ->join('ehealth_jobs as jobs', 'jobs.id', '=', 'operations.ehealth_job_id')
            ->select(['operations.*', 'jobs.request_data', 'jobs.status'])
            ->lockForUpdate()
            ->eachById($this->moveSubmission(...), column: 'operations.id', alias: 'id');

        Schema::drop('composition_operations');
    }

    public function down(): void
    {
        throw new RuntimeException('Restoring the old submission table would lose job history. Use a forward fix.');
    }

    private function moveSubmission(object $operation): void
    {
        // Queued polls rely on the original job ID. Keep its receipt and submitted form together.
        $request = (object) json_decode($operation->request_data ?? '{}', flags: JSON_THROW_ON_ERROR);
        $request->action = $operation->operation;
        $request->context = [
            'type' => $operation->composition_type,
            'author' => $operation->author_uuid,
            'encounter' => $operation->encounter_uuid,
            'episode' => $operation->episode_uuid,
        ];
        DB::table('ehealth_jobs')->where('id', $operation->ehealth_job_id)->update([
            'request_data' => json_encode($request, JSON_THROW_ON_ERROR),
        ]);

        $timestamps = ['created_at' => $operation->created_at, 'updated_at' => $operation->updated_at];
        $compositionId = $operation->composition_id ?? DB::table('compositions')->insertGetId($timestamps + [
            'person_id' => $operation->person_id,
            'preperson_id' => $operation->preperson_id,
            'status' => 'DRAFT',
        ]);

        DB::table('ehealth_links')->insert($timestamps + [
            'linkable_type' => Composition::class,
            'linkable_id' => $compositionId,
            'ehealth_job_id' => $operation->ehealth_job_id,
            'entity' => 'job',
            'status' => $operation->status,
            'href' => '/composition/job/' . rawurlencode($operation->remote_job_id),
        ]);
    }
};
