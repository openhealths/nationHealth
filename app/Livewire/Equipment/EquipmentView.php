<?php

declare(strict_types=1);

namespace App\Livewire\Equipment;

use App\Classes\eHealth\EHealth;
use App\Dto\Equipment\Model as EquipmentData;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\Equipment\Traits\StatusTrait;
use App\Models\Equipment;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Throwable;

class EquipmentView extends EquipmentComponent
{
    use StatusTrait;

    #[Locked]
    public Equipment $equipment;

    /**
     * Full name recorder.
     *
     * @var string
     */
    public string $recorderFullName;

    public function mount(LegalEntity $legalEntity, Equipment $equipment): void
    {
        $this->equipment = $equipment;

        $this->baseMount($legalEntity);
        $this->loadEquipmentToForm($equipment);
        $this->recorderFullName = $equipment->recorder()->with('party')->first()?->fullName ?? '';
    }

    /**
     * Get equipment by ID from eHealth, save it and refresh the displayed form.
     *
     * @return void
     */
    public function sync(): void
    {
        if (Auth::user()->cannot('sync', Equipment::class) || Auth::user()->cannot('view', $this->equipment)) {
            Session::flash('error', __('equipments.policy.sync'));

            return;
        }

        if (empty($this->equipment->uuid)) {
            Session::flash('error', __('equipments.errors.sync_draft'));

            return;
        }

        try {
            $response = EHealth::equipment()->getById($this->equipment->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle("Error when getting {$this->equipment->uuid} equipment");

            return;
        }

        try {
            $data = objectMapper()->map($response->validate(), EquipmentData::class);

            Repository::equipment()->syncOne(legalEntity(), $data, $this->equipment);

            $this->loadEquipmentToForm($this->equipment);

            $this->recorderFullName = $this->equipment
                ->recorder()
                ->with('party')
                ->first()?->fullName ?? '';

            Session::flash('success', __('equipments.success.sync_updated'));
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, "Failed to sync {$this->equipment->uuid} equipment");
        }
    }

    public function render(): View
    {
        return view('livewire.equipment.equipment-view');
    }
}
