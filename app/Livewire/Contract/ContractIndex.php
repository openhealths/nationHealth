<?php

declare(strict_types=1);

namespace App\Livewire\Contract;

use App\Classes\eHealth\EHealth;
use App\Enums\Contract\ContractStatus;
use App\Enums\JobStatus;
use App\Jobs\ContractSync;
use App\Models\Contracts\Contract;
use App\Models\LegalEntity;
use App\Notifications\SyncNotification;
use App\Repositories\Repository;
use App\Traits\BatchLegalEntityQueries;
use App\Traits\FormTrait;
use App\Traits\WatchesEntitySync;
use Auth;
use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Session;
use Livewire\Component;
use Livewire\WithPagination;
use Log;

class ContractIndex extends Component
{
    use BatchLegalEntityQueries;
    use FormTrait;
    use WatchesEntitySync;
    use WithPagination;

    protected const string SYNC_ENTITY = LegalEntity::ENTITY_CONTRACT;
    protected const string SYNC_MODEL = Contract::class;

    public array $typeFilter = [];
    public array $statusFilter = [];
    public array $pendingStatusFilter = [];
    public array $pendingTypeFilter = [];
    public bool $isFiltersApplied = false;
    public string $search = '';
    public int $filterVersion = 0;

    public function applyFilters(): void
    {
        $this->statusFilter = $this->pendingStatusFilter;
        $this->typeFilter = $this->pendingTypeFilter;
        $this->resetPage();
        $this->isFiltersApplied = true;
    }

    public function resetFilters(): void
    {
        $this->reset([
            'search',
            'typeFilter',
            'statusFilter',
            'pendingStatusFilter',
            'pendingTypeFilter',
            'isFiltersApplied',
        ]);
        $this->filterVersion++;
        $this->resetPage();
    }

    public function sync(): void
    {
        $this->authorize('sync', Contract::class);
        $currentLegalEntity = legalEntity();

        if ($this->isSync()) {
            Session::flash('error', 'Синхронізація вже триває.');

            return;
        }

        $user = Auth::user();
        $token = session()->get(config('ehealth.api.oauth.bearer_token'));

        try {
            // Request first page — token is injected automatically inside EHealthRequest
            $response = EHealth::contract()->getMany([
                // Using the correct filter key according to the Apiary documentation
                'contractor_legal_entity_id' => $currentLegalEntity->uuid,
            ]);

            $contractsData = $response->validate();

            foreach ($contractsData as $item) {
                Repository::contract()->saveFromEHealth($item);
            }

            if ($response->isNotLast()) {
                $this->dispatch('flashMessage', ['message' => 'Синхронізацію контрактів розпочато...', 'type' => 'success']);

                $user->notify(new SyncNotification('contract', 'started'));

                $batch = Bus::batch([
                    new ContractSync(
                        legalEntity: $currentLegalEntity,
                        page: 2,
                        standalone: false
                    )
                ])
                    ->withOption('legal_entity_id', $currentLegalEntity->id)
                    ->withOption('token', Crypt::encryptString($token))
                    ->withOption('user', $user)
                    ->then(function (Batch $batch) use ($user) {
                        $user->notify(new SyncNotification('contract', 'completed'));
                    })
                    ->catch(function (Batch $batch, \Throwable $e) use ($user) {
                        Log::error('Contract sync batch failed', ['error' => $e->getMessage()]);
                        $user->notify(new SyncNotification('contract', 'failed'));
                    })
                    ->onQueue('sync')
                    ->name('Contract Hybrid Sync');

                $this->dispatchSyncBatch($batch, self::SYNC_ENTITY);
            } else {
                $this->dispatch('flashMessage', ['message' => 'Синхронізацію контрактів успішно виконано', 'type' => 'success']);

                $currentLegalEntity->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_CONTRACT);
            }

        } catch (\Exception $e) {
            Log::error('Manual contract sync error', ['message' => $e->getMessage()]);
            $this->dispatch('flashMessage', ['message' => 'Error: ' . $e->getMessage(), 'type' => 'error']);
        }
    }

    public function render(): \Illuminate\View\View
    {
        $contracts = Contract::query()
            ->where('legal_entity_id', legalEntity()->id)
            ->when($this->statusFilter, function ($query) {
                $query->whereIn('status', ContractStatus::expandFilterValues($this->statusFilter));
            })
            ->when($this->typeFilter, function ($query) {
                $query->whereIn('type', $this->typeFilter);
            })
            ->when($this->search, function ($query) {
                $query->where('contract_number', 'like', '%' . $this->search . '%');
            })
            ->orderByDesc('start_date')
            ->paginate(config('app.per_page', 15));

        return view('livewire.contract.contract-index', ['contracts' => $contracts]);
    }
}
