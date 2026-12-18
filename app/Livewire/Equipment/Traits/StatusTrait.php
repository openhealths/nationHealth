<?php

declare(strict_types=1);

namespace App\Livewire\Equipment\Traits;

use App\Classes\eHealth\EHealth;
use App\Dto\Equipment\EhealthChangeAvailabilityStatus;
use App\Dto\Equipment\EhealthChangeStatus;
use App\Dto\Equipment\Model as EquipmentData;
use App\Enums\Equipment\AvailabilityStatus;
use App\Enums\Equipment\Status;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\Equipment;
use App\Repositories\Repository;
use App\Rules\InDictionary;
use App\Traits\FormTrait;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

trait StatusTrait
{
    use FormTrait;

    public string $status;
    public string $errorReason;
    public string $availabilityStatus;

    /**
     * Child equipment registered with the parent whose status or availability status is being changed.
     *
     * @var array
     */
    public array $childEquipments = [];

    public function updateStatus(string $uuid): void
    {
        $equipment = Equipment::whereUuid($uuid)->firstOrFail();
        if (Auth::user()->cannot('updateStatus', $equipment)) {
            Session::flash('error', __('equipments.policy.update'));

            return;
        }

        try {
            $this->validate($this->rulesForChangingStatus($equipment));
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $requestData = objectMapper()->map($this, EhealthChangeStatus::class)->toArray();

        try {
            $response = EHealth::equipment()->changeStatus($equipment->uuid, $requestData);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when updating status of equipment');

            return;
        }

        try {
            $data = objectMapper()->map($response->validate(), EquipmentData::class);

            Repository::equipment()->updateStatus($data, $equipment);

            Session::flash('success', __('equipments.success.status_updated'));
            $this->dispatch('close-update-status-modal');
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store equipment');

            return;
        }
    }

    /**
     * Load the name and inventory number of child equipment registered with the given parent equipment for display to
     * the user. Local drafts are left out, as they are not registered yet.
     *
     * @param  string  $uuid
     * @return void
     */
    public function loadChildEquipments(string $uuid): void
    {
        $equipment = Equipment::whereUuid($uuid)->firstOrFail();

        if (Auth::user()->cannot('view', $equipment)) {
            $this->childEquipments = [];
            Session::flash('error', __('equipments.policy.view_any'));

            return;
        }

        $this->childEquipments = $equipment->children()
            ->whereNotNull('uuid')
            ->with('names:equipment_id,name')
            ->get(['id', 'inventory_number'])
            ->map(static fn(Equipment $child): array => [
                'name' => $child->names->first()?->name,
                'inventoryNumber' => $child->inventoryNumber,
            ])
            ->all();
    }

    public function updateAvailabilityStatus(string $uuid): void
    {
        $equipment = Equipment::whereUuid($uuid)->firstOrFail();
        if (Auth::user()->cannot('updateAvailabilityStatus', $equipment)) {
            Session::flash('error', __('equipments.policy.update_availability_status'));

            return;
        }

        try {
            $this->validate($this->rulesForChangingAvailabilityStatus($equipment));
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $requestData = objectMapper()->map($this, EhealthChangeAvailabilityStatus::class)->toArray();

        try {
            $response = EHealth::equipment()->changeAvailabilityStatus($uuid, $requestData);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when updating availability status of equipment');

            return;
        }

        try {
            $data = objectMapper()->map($response->validate(), EquipmentData::class);

            Repository::equipment()->updateStatus($data, $equipment);

            Session::flash('success', __('equipments.success.availability_status_updated'));
            $this->dispatch('close-update-availability-status-modal');
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store equipment');

            return;
        }
    }

    protected function rulesForChangingStatus(Equipment $equipment): array
    {
        return [
            'status' => [
                'required',
                'string',
                Rule::in(Status::INACTIVE, Status::ENTERED_IN_ERROR),
                // Only active equipment can become inactive
                function ($attribute, $value, $fail) use ($equipment) {
                    if ($value === Status::INACTIVE->value && $equipment->status !== Status::ACTIVE) {
                        $fail(__('equipments.validation.invalid_status_transition'));
                    }
                },
                // If status changes to inactive then availability_status on device must be any but available
                function ($attribute, $value, $fail) use ($equipment) {
                    if ($value === Status::INACTIVE->value && $equipment->availabilityStatus === AvailabilityStatus::AVAILABLE) {
                        $fail(__('validation.attributes.statusIncorrect'));
                    }
                },
            ],
            'errorReason' => [
                'nullable',
                'required_if:status,' . Status::ENTERED_IN_ERROR->value,
                'string',
                new InDictionary('equipment_status_reasons'),
            ],
        ];
    }

    protected function rulesForChangingAvailabilityStatus(Equipment $equipment): array
    {
        return [
            'availabilityStatus' => [
                'required',
                'string',
                new InDictionary('equipment_availability_statuses'),
                function ($attribute, $value, $fail) use ($equipment) {
                    if ($value === $equipment->availabilityStatus->value) {
                        $fail(__('equipments.validation.availability_status_unchanged'));
                    }
                },
            ],
        ];
    }
}
