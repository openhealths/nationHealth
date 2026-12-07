<?php

declare(strict_types=1);

namespace App\Livewire\Division\HealthcareService;

use App\Dto\HealthcareService\Model as HealthcareServiceData;
use App\Models\Division;
use App\Models\HealthcareService;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Throwable;

class HealthcareServiceCreate extends HealthcareServiceComponent
{
    public function mount(LegalEntity $legalEntity, Division $division): void
    {
        $this->baseMount($legalEntity, $division);

        // The list of services opens this page with the ids of all the divisions chosen in its header, comma separated
        $chosenDivisionIds = request()->query('divisions');
        if (is_string($chosenDivisionIds) && $chosenDivisionIds !== '') {
            $this->form->divisionIds = legalEntity()->divisions()
                ->active()
                ->whereNotNull('uuid')
                ->whereIn(
                    'id',
                    explode(',', $chosenDivisionIds) |> (static fn(array $ids): array => array_map(intval(...), $ids)),
                )
                ->pluck('uuid')
                ->all();
        }
    }

    /**
     * Active divisions of the legal entity to create the service in, by uuid.
     *
     * @return array
     */
    #[Computed]
    public function divisionOptions(): array
    {
        return legalEntity()->divisions()->active()->whereNotNull('uuid')->pluck('name', 'uuid')->all();
    }

    /**
     * Save the healthcare service as a local draft in each chosen division without sending it to eHealth.
     *
     * @return void
     */
    public function createLocally(): void
    {
        if (Auth::user()->cannot('create', HealthcareService::class)) {
            Session::flash('error', __('healthcare-services.policy.create'));

            return;
        }

        try {
            $this->form->doValidation();
        } catch (ValidationException $exception) {
            Session::flash('error', $this->form->notificationMessage($exception->validator->errors()));
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $divisions = $this->chosenDivisions();

        try {
            $healthcareServiceData = objectMapper()->map($this->form, HealthcareServiceData::class);

            // A draft belongs to one division, as the service it becomes, so each chosen division gets its own draft
            DB::transaction(static function () use ($divisions, $healthcareServiceData): void {
                foreach ($divisions as $division) {
                    Repository::healthcareService()->save(
                        $healthcareServiceData,
                        new HealthcareService(['division_id' => $division->id, 'legal_entity_id' => legalEntity()->id]),
                    );
                }
            });

            Session::flash('success', __('healthcare-services.success.draft_created'));
            $this->redirectToIndex($divisions);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store healthcare service');

            return;
        }
    }

    /**
     * Create the healthcare service in eHealth in each chosen division and store the results locally.
     *
     * @return void
     */
    public function create(): void
    {
        if (Auth::user()->cannot('create', HealthcareService::class)) {
            Session::flash('error', __('healthcare-services.policy.create'));

            return;
        }

        if (!$this->validateForm()) {
            return;
        }

        $divisions = $this->chosenDivisions();
        $createdDivisionNames = [];
        $refusedDivisionNames = [];
        $isStored = true;

        foreach ($divisions as $division) {
            $response = $this->createInEHealth($division->uuid);
            if (!$response) {
                $refusedDivisionNames[$division->uuid] = $division->name;

                continue;
            }

            $createdDivisionNames[] = $division->name;

            try {
                $healthcareServiceData = objectMapper()->map($response->validate(), HealthcareServiceData::class);

                Repository::healthcareService()->save(
                    $healthcareServiceData,
                    new HealthcareService(['division_id' => $division->id, 'legal_entity_id' => legalEntity()->id]),
                );
            } catch (Throwable $exception) {
                // The service is created in eHealth already, so it isn't sent again: the synchronization stores it
                $this->handleDatabaseErrors($exception, 'Failed to store healthcare service');
                $isStored = false;
            }
        }

        if (empty($refusedDivisionNames) && $isStored) {
            Session::flash('success', __('healthcare-services.success.created'));
            $this->redirectToIndex($divisions);

            return;
        }

        $this->form->divisionIds = array_keys($refusedDivisionNames);

        if (!empty($createdDivisionNames)) {
            Session::flash('success', __('healthcare-services.success.created_in', [
                'divisions' => implode(', ', $createdDivisionNames),
            ]));
        }

        if (!empty($refusedDivisionNames)) {
            Session::flash('warning', __('healthcare-services.error.not_created_in', [
                'divisions' => implode(', ', $refusedDivisionNames),
            ]));
        }
    }

    /**
     * Divisions chosen in the form.
     *
     * @return Collection
     */
    protected function chosenDivisions(): Collection
    {
        return legalEntity()->divisions()->whereIn('uuid', $this->form->divisionIds)->get(['id', 'uuid', 'name']);
    }

    /**
     * Open the list of services, filtered by the division when the service was created in one.
     *
     * @param  Collection  $divisions
     * @return void
     */
    protected function redirectToIndex(Collection $divisions): void
    {
        $this->redirectRoute(
            'healthcare-services.index',
            $divisions->count() === 1 ? [legalEntity(), 'division' => $divisions->first()->id] : [legalEntity()],
            navigate: true,
        );
    }

    public function render(): View
    {
        return view('livewire.division.healthcare-service.healthcare-service-create');
    }
}
