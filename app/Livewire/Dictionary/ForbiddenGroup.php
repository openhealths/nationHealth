<?php

declare(strict_types=1);

namespace App\Livewire\Dictionary;

use App\Classes\eHealth\EHealth;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\Icd10;
use App\Models\LegalEntity;
use App\Traits\FormTrait;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

class ForbiddenGroup extends Component
{
    use FormTrait;

    /**
     * List of available forbidden groups.
     *
     * @var array
     */
    public array $forbiddenGroups;

    /**
     * UUID of selected forbidden group for getting details.
     *
     * @var string
     */
    public string $selectedForbiddenGroup = '';

    public function mount(LegalEntity $legalEntity): void
    {
        $this->forbiddenGroups = dictionary()->forbiddenGroups()->toArray();
    }

    public function search(): void
    {
        try {
            $this->validate(['selectedForbiddenGroup' => 'required']);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }
    }

    #[Computed]
    public function forbiddenDetails(): array
    {
        if (empty($this->selectedForbiddenGroup)) {
            return [];
        }

        try {
            $details = EHealth::forbiddenGroup()->getDetails($this->selectedForbiddenGroup)->getData();

            // The same code means a different diagnosis in ICD-10 and ICPC-2, while a code of either ICPC-2 system
            // may be described only by the dictionary of the other one
            $icd10Descriptions = Icd10::whereIn(
                'code',
                collect($details['forbidden_group_codes'])->where('system', 'eHealth/ICD10_AM/condition_codes')->pluck('code'),
            )->pluck('description', 'code');
            $icpc2Descriptions = dictionary()->basics()
                ->getMultipleFormatted(['eHealth/ICPC2/condition_codes', 'eHealth/ICPC2/reasons'], onlyActive: false)
                ->collapseWithKeys();

            foreach ($details['forbidden_group_codes'] as &$codeItem) {
                $codeItem['description'] = $codeItem['system'] === 'eHealth/ICD10_AM/condition_codes'
                    ? $icd10Descriptions->get($codeItem['code'], '')
                    : $icpc2Descriptions[$codeItem['code']];
            }

            unset($codeItem);

            // A forbidden entry is either a service or a service group, and it may be inactive in the catalog already
            $catalogEntries = dictionary()->services()->codesAndNames();

            foreach ($details['forbidden_group_services'] as &$serviceItem) {
                $entry = $catalogEntries[$serviceItem['service_id'] ?? $serviceItem['service_group_id']];
                $serviceItem['code'] = $entry['code'];
                $serviceItem['name'] = $entry['name'];
            }

            return $details;

        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when searching for forbidden group details.');

            return [];
        }
    }

    public function resetFilters(): void
    {
        $this->reset(['selectedForbiddenGroup']);
    }

    public function render(): View
    {
        return view('livewire.dictionary.forbidden-group', [
            'forbiddenDetails' => $this->forbiddenDetails,
        ]);
    }
}
