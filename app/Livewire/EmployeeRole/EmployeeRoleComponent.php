<?php

declare(strict_types=1);

namespace App\Livewire\EmployeeRole;

use App\Models\HealthcareService;
use App\Repositories\Repository;
use Livewire\Attributes\Computed;
use Livewire\Component;

abstract class EmployeeRoleComponent extends Component
{
    /**
     * Dictionaries the page names values from.
     *
     * @var array
     */
    protected array $dictionaryNames = [];

    /**
     * Whether the healthcare service options offer only active services.
     *
     * @var bool
     */
    protected bool $onlyActiveHealthcareServices = false;

    /**
     * Dictionary labels with deactivated values too: the pages only name the values of the roles, employees and
     * services and offer none of them for selection. Kept out of the component state, so they aren't sent with every
     * request.
     *
     * @return array
     */
    #[Computed]
    public function dictionaryLabels(): array
    {
        return dictionary()->basics()->getMultipleFormatted($this->dictionaryNames, onlyActive: false)->toArray();
    }

    /**
     * Healthcare services of the current legal entity an employee role can belong to. The label names the providing
     * condition too, since one division can have services of the same speciality with different conditions.
     *
     * @return array
     */
    #[Computed]
    public function healthcareServices(): array
    {
        return Repository::healthcareService()
            ->forEmployeeRoles(legalEntity(), onlyActive: $this->onlyActiveHealthcareServices)
            ->map(fn(HealthcareService $healthcareService): array => [
                'uuid' => $healthcareService->uuid,
                'label' => $this->dictionaryLabels['SPECIALITY_TYPE'][$healthcareService->specialityType]
                    . ' - ' . $healthcareService->division->name
                    . ($healthcareService->providingCondition
                        ? ' - ' . $this->dictionaryLabels['PROVIDING_CONDITION'][$healthcareService->providingCondition]
                        : ''),
            ])
            ->toArray();
    }
}
