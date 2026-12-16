<?php

declare(strict_types=1);

namespace App\Livewire\Party;

use App\Classes\eHealth\EHealth;
use App\Dto\Employee\Model as EmployeeData;
use App\Enums\JobStatus;
use App\Enums\Party\VerificationStatus;
use App\Enums\Status;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Repositories\Repository;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

class PartyVerificationIndex extends Component
{
    use WithPagination;

    /**
     * Employee statuses offered by the employee status filter.
     */
    protected const array EMPLOYEE_STATUS_FILTER_OPTIONS = [
        Status::APPROVED,
        Status::REORGANIZED,
        Status::STOPPED,
        Status::DISMISSED,
        Status::ENTERED_IN_ERROR,
        Status::DEACTIVATED,
    ];

    public LegalEntity $legalEntity;

    public string $verificationStatus = VerificationStatus::VERIFICATION_NEEDED->value;

    public string $divisionId = '';

    public string $employeeStatus = '';

    /**
     * Active divisions of the legal entity that have an eHealth identifier.
     *
     * @var list<array{uuid: string, name: string}>
     */
    public array $divisions = [];

    /**
     * Labels of the party verification status dictionary keyed by dictionary name.
     *
     * @var array<string, array<string, string>>
     */
    public array $dictionaries = [];

    public function mount(LegalEntity $legalEntity): void
    {
        $this->legalEntity = $legalEntity;
        $this->dictionaries = dictionary()->basics()
            ->getMultipleFormatted([VerificationStatus::DICTIONARY], onlyActive: false)
            ->toArray();
        $this->divisions = $legalEntity->divisions()
            ->where('status', Status::ACTIVE)
            ->whereNotNull('uuid')
            ->orderBy('name')
            ->get(['uuid', 'name'])
            ->toArray();
    }

    /**
     * Returns the list to the first page after a filter change.
     *
     * @return void
     */
    public function updated(): void
    {
        $this->resetPage();
    }

    /**
     * Labels of the employee status filter keyed by status value.
     *
     * @return array<string, string>
     */
    public function employeeStatusOptions(): array
    {
        $options = [];

        foreach (self::EMPLOYEE_STATUS_FILTER_OPTIONS as $status) {
            $options[$status->value] = $status->employmentLabel();
        }

        return $options;
    }

    /**
     * Stores one position of the current legal entity and its party from eHealth.
     *
     * @param  string  $employeeUuid
     * @param  string  $partyUuid
     * @return void
     */
    public function syncOne(string $employeeUuid, string $partyUuid): void
    {
        try {
            $employees = EHealth::employee()
                ->getMany(['legal_entity_id' => $this->legalEntity->uuid, 'party_id' => $partyUuid], withIdentity: true)
                ->validate();
            $employees = collect($employees)->where('uuid', $employeeUuid)->values()->all();

            if ($employees === []) {
                Session::flash('error', __('employees.sync.no_employees_found'));

                return;
            }

            $details = EHealth::employee()->getDetails($employeeUuid, groupByEntities: true)->validate();

            DB::transaction(function () use ($employees, $details, $employeeUuid): void {
                Repository::employee()->upsertFromList($employees, $this->legalEntity);

                $employee = Employee::filterByLegalEntityId($this->legalEntity->id)
                    ->where('uuid', $employeeUuid)
                    ->firstOrFail();

                Repository::employee()->updateEmployeeData(
                    $employee,
                    objectMapper()->map($details['employee'], EmployeeData::class)
                );
                Repository::employee()->updateDetails(
                    $employee,
                    $details['party'],
                    $details['documents'],
                    $details['phones'],
                    $details['educations'],
                    $details['specialities'],
                    $details['qualifications'],
                    $details['scienceDegree']
                );

                $employee->legalEntityUuid = $this->legalEntity->uuid;
                $employee->insertedAt ??= now();
                $employee->setSyncStatus(JobStatus::COMPLETED);
            });

            Session::flash('success', __('employees.sync.employee_updated'));
        } catch (EHealthConnectionException) {
            Session::flash('error', __('errors.ehealth.messages.no_connection'));
        } catch (Throwable $exception) {
            Log::error('Single employee sync from the party verification list failed.', [
                'error' => $exception->getMessage(),
                'exception' => $exception::class,
                'legal_entity_id' => $this->legalEntity->id,
                'employee_uuid' => $employeeUuid,
            ]);
            Session::flash('error', __('employees.sync.error'));
        }
    }

    public function render(): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Illuminate\View\View
    {
        return view('livewire.party.party-verification-index', [
            'verifications' => $this->verifications(),
        ]);
    }

    /**
     * Requests one page of party verifications from eHealth with the selected filters.
     *
     * @return LengthAwarePaginator
     */
    protected function verifications(): LengthAwarePaginator
    {
        $perPage = $this->perPage();
        $page = $this->getPage();
        $items = [];
        $total = 0;

        try {
            $response = EHealth::party()->getMany([...$this->verificationFilters(), 'page_size' => $perPage], $page);
            $items = $response->validate();
            $total = (int) ($response->getPaging()['total_entries'] ?? 0);
        } catch (EHealthConnectionException) {
            Session::flash('error', __('errors.ehealth.messages.no_connection'));
        } catch (EHealthResponseException|EHealthValidationException|ValidationException $exception) {
            Log::error('Party verification list request failed.', [
                'error' => $exception->getMessage(),
                'exception' => $exception::class,
                'legal_entity_id' => $this->legalEntity->id,
            ]);
            Session::flash('error', __('party_verification.messages.load_failed'));
        }

        return new LengthAwarePaginator($this->presentVerifications($items), $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
    }

    /**
     * Page size of the list: the application page size limited by the eHealth maximum for this endpoint.
     *
     * @return int
     */
    protected function perPage(): int
    {
        return min((int) config('pagination.per_page'), (int) config('ehealth.api.page_size'));
    }

    /**
     * Builds the query filters of GET /api/parties/verifications from the selected values.
     *
     * @return array{verification_status: string, division_id?: string, status?: string}
     * @throws ValidationException
     */
    protected function verificationFilters(): array
    {
        $filters = Validator::make(
            [
                'verification_status' => $this->verificationStatus,
                'division_id' => $this->divisionId,
                'status' => $this->employeeStatus,
            ],
            [
                'verification_status' => [
                    'required',
                    Rule::in(array_map(
                        static fn (VerificationStatus $status): string => $status->value,
                        VerificationStatus::OVERALL_STATUSES
                    )),
                ],
                'division_id' => ['nullable', Rule::in(array_column($this->divisions, 'uuid'))],
                'status' => ['nullable', Rule::in(array_keys($this->employeeStatusOptions()))],
            ]
        )->validate();

        return array_filter($filters);
    }

    /**
     * Adds local party data to the validated eHealth items.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    protected function presentVerifications(array $items): array
    {
        $parties = Party::query()
            ->whereIn('uuid', array_column($items, 'party_id'))
            ->whereHas('employees', fn ($query) => $query->where('legal_entity_id', $this->legalEntity->id))
            ->get()
            ->keyBy('uuid');

        return collect($items)
            ->map(fn (array $item) => [
                'employee_id' => $item['employee_id'],
                'party_id' => $item['party_id'],
                'party_name' => $parties->get($item['party_id'])?->fullName ?? $item['party_id'],
                'local_id' => $parties->get($item['party_id'])?->id,
                'verification_status' => $item['verification_status'],
                'details' => $item['details'] ?? [],
            ])
            ->all();
    }
}
