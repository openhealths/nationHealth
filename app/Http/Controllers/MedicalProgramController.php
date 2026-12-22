<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Icd10;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MedicalProgramController extends Controller
{
    /**
     * Get the diagnoses a medical program allows, with their names, listed by code system.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function diagnoses(Request $request): JsonResponse
    {
        $programs = dictionary()->medicalPrograms();

        $validated = $request->validate([
            'program' => ['required', 'uuid', Rule::in($programs->pluck('id')->all())],
        ]);

        $program = $programs->firstWhere('id', $validated['program']);
        $icd10Codes = data_get($program, 'medical_program_settings.conditions_icd10_am_allowed') ?? [];
        $icpc2Codes = data_get($program, 'medical_program_settings.conditions_icpc2_allowed') ?? [];

        $icd10Names = Icd10::whereIn('code', $icd10Codes)->pluck('description', 'code');
        $icpc2Names = dictionary()->basics()
            ->byName('eHealth/ICPC2/condition_codes', false)
            ->asCodeDescription();

        return response()->json([
            // Some codes a program allows are absent from the ICD-10 table, they are listed without a name
            'icd10' => collect($icd10Codes)
                ->sort()
                ->values()
                ->map(static fn(string $code): array => ['code' => $code, 'name' => $icd10Names->get($code, '')]),
            'icpc2' => collect($icpc2Codes)
                ->sort()
                ->values()
                ->map(static fn(string $code): array => ['code' => $code, 'name' => $icpc2Names[$code]]),
        ], options: JSON_UNESCAPED_UNICODE);
    }
}
