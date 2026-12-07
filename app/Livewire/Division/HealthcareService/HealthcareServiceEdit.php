<?php

declare(strict_types=1);

namespace App\Livewire\Division\HealthcareService;

use App\Dto\HealthcareService\Form as FormData;
use App\Dto\HealthcareService\Model as HealthcareServiceData;
use App\Models\Division;
use App\Models\HealthcareService;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Throwable;

class HealthcareServiceEdit extends HealthcareServiceComponent
{
    public function mount(LegalEntity $legalEntity, Division $division, HealthcareService $healthcareService): void
    {
        $this->baseMount($legalEntity, $division);

        $this->healthcareServiceId = $healthcareService->id;
        $healthcareService->loadMissing(['category.coding', 'type.coding']);

        $this->form->fill(objectMapper()->map($healthcareService, FormData::class));
    }

    /**
     * Create the draft in eHealth and replace it with the stored result.
     *
     * @return void
     */
    public function create(): void
    {
        if (Auth::user()->cannot('edit', $this->healthcareService)) {
            Session::flash('error', __('healthcare-services.policy.edit'));

            return;
        }

        $divisionUuid = $this->healthcareService->division->uuid;

        // The draft is sent to its own division, so the checks of the division run for it, whatever the form holds
        $this->form->divisionIds = [$divisionUuid];

        if (!$this->validateForm()) {
            return;
        }

        $response = $this->createInEHealth($divisionUuid);
        if (!$response) {
            return;
        }

        try {
            $healthcareServiceData = objectMapper()->map($response->validate(), HealthcareServiceData::class);

            Repository::healthcareService()->save($healthcareServiceData, $this->healthcareService);

            Session::flash('success', __('healthcare-services.success.created'));
            $this->redirectRoute('healthcare-services.index', [legalEntity(), 'division' => $this->divisionId], navigate: true);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store healthcare service');

            return;
        }
    }

    public function render(): View
    {
        return view('livewire.division.healthcare-service.healthcare-service-edit');
    }
}
