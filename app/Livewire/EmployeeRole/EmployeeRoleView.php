<?php

declare(strict_types=1);

namespace App\Livewire\EmployeeRole;

use App\Classes\eHealth\EHealth;
use App\Dto\EmployeeRole\Model as EmployeeRoleData;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\EmployeeRole;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use App\Traits\FormTrait;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Throwable;

class EmployeeRoleView extends EmployeeRoleComponent
{
    use FormTrait;

    /**
     * ID of the employee role being displayed.
     *
     * @var int
     */
    #[Locked]
    public int $employeeRoleId;

    /**
     * eHealth ID of the employee role, kept so that a refresh does not have to read the record to find it.
     *
     * @var string
     */
    #[Locked]
    public string $employeeRoleUuid;

    /**
     * Request-scoped memoized employee role.
     *
     * @var EmployeeRole|null
     */
    private ?EmployeeRole $employeeRoleModel = null;

    protected array $dictionaryNames = ['SPECIALITY_TYPE'];

    /**
     * Remember the employee role being displayed.
     *
     * @param  LegalEntity  $legalEntity
     * @param  EmployeeRole  $employeeRole
     * @return void
     */
    public function mount(LegalEntity $legalEntity, EmployeeRole $employeeRole): void
    {
        $this->employeeRoleId = $employeeRole->id;
        $this->employeeRoleUuid = $employeeRole->uuid;
    }

    /**
     * Refresh the employee role from eHealth, so that the page shows the record as it stands there now.
     *
     * @return void
     */
    public function sync(): void
    {
        if (Auth::user()->cannot('sync', $this->employeeRole())) {
            Session::flash('error', __('employee-roles.policy.sync'));

            return;
        }

        try {
            $response = EHealth::employeeRole()->getById($this->employeeRoleUuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing the employee role');

            return;
        }

        $employeeRole = $this->employeeRole();

        try {
            Repository::employeeRole()->update(
                $employeeRole,
                objectMapper()->map($response->validate(), EmployeeRoleData::class),
            );
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing the employee role');

            return;
        }

        // The loaded role is updated in place and keeps its employee and service, only its last updater can change
        if ($employeeRole->wasChanged('ehealth_updated_by')) {
            $employeeRole->load('updatedByUser.party');
        }

        Session::flash('success', __('employee-roles.success.synced'));
    }

    /**
     * Resolve the employee role being displayed. Loaded again on later requests, where Livewire hydrates without
     * mount().
     *
     * @return EmployeeRole
     */
    protected function employeeRole(): EmployeeRole
    {
        if ($this->employeeRoleModel !== null) {
            return $this->employeeRoleModel;
        }

        $employeeRole = EmployeeRole::with(['employee.party', 'healthcareService.division', 'insertedByUser.party'])
            ->findOrFail($this->employeeRoleId);

        // The one who created the role usually updated it last too, so the loaded user is reused instead of read again
        $employeeRole->ehealthUpdatedBy === $employeeRole->ehealthInsertedBy
            ? $employeeRole->setRelation('updatedByUser', $employeeRole->insertedByUser)
            : $employeeRole->load('updatedByUser.party');

        return $this->employeeRoleModel = $employeeRole;
    }

    public function render(): View
    {
        return view('livewire.employee-role.employee-role-view')->with(['employeeRole' => $this->employeeRole()]);
    }
}
