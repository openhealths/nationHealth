<?php

declare(strict_types=1);

namespace App\Traits;

use App\Classes\eHealth\EHealth;
use App\Enums\Person\ServiceRequestStatus;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Employee\Employee;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Throwable;

trait SearchesElectronicReferrals
{
    #[Locked]
    public array $electronicReferralSearchResults = [];

    /**
     * Search electronic referrals in eHealth.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchElectronicReferrals(string $search): ?array
    {
        if (Auth::user()->cannot('search', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.search'));

            return [];
        }

        if ($this->personId === null || !isset($this->patientUuid) || $this->patientUuid === '') {
            return [];
        }

        try {
            $serviceRequests = $this->searchActiveByRequisition($this->patientUuid, $search);
        } catch (EHealthResponseException $exception) {
            if ($exception->response->status() === 403) {
                Session::flash('error', __('service-requests.not_found'));

                return [];
            }

            Session::flash('error', __('errors.ehealth.messages.electronic_referral_search_failed'));

            return [];
        } catch (Throwable) {
            Session::flash('error', __('errors.ehealth.messages.electronic_referral_search_failed'));

            return [];
        }

        $services = dictionary()->services()->flattened();
        $hasProcedureCategories = array_key_exists('eHealth/procedure_categories', $this->dictionaries);
        $hasDiagnosticReportCategories = array_key_exists('eHealth/diagnostic_report_categories', $this->dictionaries);
        $procedureCategories = array_keys($this->dictionaries['eHealth/procedure_categories'] ?? []);
        $diagnosticReportCategories = array_keys($this->dictionaries['eHealth/diagnostic_report_categories'] ?? []);
        $fallbackCategory = $hasProcedureCategories && !$hasDiagnosticReportCategories ? __('procedures.electronic_referral') : __('encounters.electronic_referral');

        $referrals = collect($serviceRequests)
            ->map(static function (array $referral) use ($services, $hasProcedureCategories, $hasDiagnosticReportCategories, $procedureCategories, $diagnosticReportCategories, $fallbackCategory): array {
                $serviceId = data_get($referral, 'code.identifier.value') ?? data_get($referral, 'code.coding.0.code');
                $service = $services->firstWhere('id', $serviceId);
                $category = data_get($referral, 'category.coding.0.code') ?? data_get($referral, 'category.0.coding.0.code');
                $remainingQuantity = data_get($referral, 'remaining_quantity.value');

                $result = [
                    'id' => $referral['id'] ?? '',
                    'requisition' => $referral['requisition'] ?? '',
                    'category' => $category ? __('care-plan.referral_category.'.$category) : $fallbackCategory,
                    'service' => $service,
                    'isExhausted' => $remainingQuantity !== null && (float) $remainingQuantity <= 0,
                ];

                if ($hasProcedureCategories) {
                    $result['isProcedureAllowed'] = $service !== null && in_array($service['category'] ?? null, $procedureCategories, true);
                }

                if ($hasDiagnosticReportCategories) {
                    $result['isDiagnosticReportAllowed'] = $service !== null && in_array($service['category'] ?? null, $diagnosticReportCategories, true);
                }

                return $result;
            })
            ->filter(static fn (array $referral): bool => $referral['id'] !== '' && $referral['requisition'] !== '')
            ->values()
            ->toArray();

        foreach ($referrals as $referral) {
            $this->electronicReferralSearchResults[$referral['id']] = $referral;
        }

        return $referrals;
    }

    protected function getSearchedElectronicReferral(string $uuid): ?array
    {
        if (!isset($this->electronicReferralSearchResults[$uuid])) {
            return null;
        }

        $existing = MedicalEventsRepository::serviceRequest()->findByUuid($uuid);
        if ($existing !== null) {
            if ((int) $existing->personId !== $this->personId) {
                throw new InvalidArgumentException('A Service Request UUID already belongs to another patient.');
            }

            return null;
        }

        // Search results contain display labels, not the complete clinical resource.
        try {
            $referral = EHealth::serviceRequest()
                ->getById($this->patientUuid, $uuid, preserveApiKeys: true)
                ->validate();
        } catch (EHealthResponseException $exception) {
            if ($exception->response->status() !== 403) {
                throw $exception;
            }

            $requisition = $this->electronicReferralSearchResults[$uuid]['requisition'];
            $referral = collect($this->searchActiveByFullNumber($this->patientUuid, $requisition))->firstWhere('id', $uuid) ?? [];
        }
        if (array_is_list($referral) && count($referral) === 1) {
            $referral = $referral[0];
        }
        Validator::make($referral, [
            'id' => ['required', 'in:'.$uuid],
            'subject.identifier.value' => ['sometimes', 'required', 'in:'.$this->patientUuid],
        ])->validate();

        return $referral;
    }

    /**
     * Search active Service Requests by requisition.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function searchActiveByRequisition(string $patientId, string $search): array
    {
        $search = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $search) ?? '');

        if ($search === '') {
            return [];
        }

        $serviceRequests = [];
        $page = 1;

        try {
            do {
                $response = EHealth::serviceRequest()->getBySearchParams($patientId, [
                    'status' => 'active',
                    'page' => $page,
                ]);

                $serviceRequests = [...$serviceRequests, ...$response->validate()];
                $page++;
            } while ($response->isNotLast());
        } catch (EHealthResponseException $exception) {
            if ($exception->response->status() !== 403 || strlen($search) !== 16) {
                throw $exception;
            }

            $serviceRequests = $this->searchActiveByFullNumber($patientId, $search);
        }

        return collect($serviceRequests)
            ->filter(static function (array $serviceRequest) use ($search): bool {
                $requisition = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($serviceRequest['requisition'] ?? '')) ?? '');

                return $requisition !== '' && str_contains($requisition, $search);
            })
            ->values()
            ->toArray();
    }

    /**
     * Find active Service Requests of the patient by the full requisition, without access to the patient data.
     *
     * @param  string  $patientId
     * @param  string  $requisition
     * @return array<int, array<string, mixed>>
     * @throws EHealthConnectionException|EHealthResponseException|EHealthValidationException|ValidationException
     */
    protected function searchActiveByFullNumber(string $patientId, string $requisition): array
    {
        $serviceRequests = EHealth::serviceRequest()->searchForServiceRequestsByParams([
            'requisition' => implode('-', str_split(str_replace('-', '', $requisition), 4)),
            'status' => ServiceRequestStatus::ACTIVE->value,
        ])->validate();

        return collect($serviceRequests)
            ->filter(static fn (array $serviceRequest): bool => data_get($serviceRequest, 'subject.identifier.value') === $patientId)
            ->values()
            ->toArray();
    }

    protected function storeElectronicReferralIfMissing(string $uuid, Employee $employee): void
    {
        if ($this->personId === null) {
            return;
        }

        $referral = $this->getSearchedElectronicReferral($uuid);

        if ($referral === null) {
            return;
        }

        MedicalEventsRepository::serviceRequest()->storeExternalIfMissing($referral, $employee, $this->personId);
    }

    protected function storeElectronicReferralsIfMissing(array $referrals): void
    {
        if ($this->personId === null || $referrals === []) {
            return;
        }

        MedicalEventsRepository::serviceRequest()->storeExternalManyIfMissing($referrals, $this->personId);
    }
}
