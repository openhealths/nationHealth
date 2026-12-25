<?php

declare(strict_types=1);

namespace App\Livewire\Preperson;

use App\Classes\eHealth\EHealth;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\Preperson\Forms\PrepersonForm as Form;
use App\Livewire\Preperson\Traits\UpdatesPreperson;
use App\Models\Preperson;
use App\Traits\LogsExceptions;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

class PrepersonIndex extends Component
{
    use LogsExceptions;
    use UpdatesPreperson;
    use WithPagination;

    public Form $form;

    #[Url(as: 'id', except: '')]
    public string $searchId = '';

    #[Url(as: 'name', except: '')]
    public string $searchName = '';

    #[Url(as: 'birth_date', except: '')]
    public string $searchBirthDate = '';

    /**
     * Validated search filters, used whenever the list is loaded.
     *
     * @var array
     */
    #[Locked]
    public array $appliedFilters = [];

    #[Locked]
    public ?int $certificatePrepersonId = null;

    /**
     * Local database ID of the registered preperson currently open in the edit modal.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $editingId = null;

    /**
     * Whether the list shows the preperson searched by ID in eHealth instead of the local ones.
     *
     * @var bool
     */
    #[Locked]
    public bool $isEHealthSearch = false;

    public function mount(): void
    {
        if (filled($this->searchId) || filled($this->searchName) || filled($this->searchBirthDate)) {
            $this->applySearchFilters();
        }
    }

    /**
     * The preperson whose information certificate is currently open, if any.
     *
     * @return Preperson|null
     */
    #[Computed]
    public function certificatePreperson(): ?Preperson
    {
        return $this->certificatePrepersonId !== null
            ? Preperson::find($this->certificatePrepersonId)
            : null;
    }

    /**
     * Select the preperson whose information certificate should be displayed.
     *
     * @param  Preperson  $preperson
     * @return void
     */
    public function selectCertificate(Preperson $preperson): void
    {
        // Drafts are not registered in eHealth, so they have no ID for the certificate
        if (Auth::user()->cannot('view', $preperson)) {
            Session::flash('error', __('preperson.policy.view'));

            return;
        }

        $this->certificatePrepersonId = $preperson->id;
    }

    /**
     * Load a registered preperson into the form so it can be edited in the modal.
     *
     * @param  Preperson  $preperson
     * @return void
     */
    public function startEdit(Preperson $preperson): void
    {
        if (Auth::user()->cannot('update', $preperson)) {
            Session::flash('error', __('preperson.policy.update'));

            return;
        }

        $this->editingId = $preperson->id;

        $this->form->fillFromPreperson($preperson);
    }

    /**
     * Delete a locally stored preperson draft.
     *
     * @param  Preperson  $preperson
     * @return void
     */
    public function deleteDraft(Preperson $preperson): void
    {
        if (Auth::user()->cannot('delete', $preperson)) {
            Session::flash('error', __('preperson.policy.delete'));

            return;
        }

        $preperson->delete();

        Session::flash('success', __('preperson.messages.draft_deleted'));
    }

    /**
     * Prepersons matching the applied search filters, paginated.
     *
     * @return LengthAwarePaginator
     */
    #[Computed]
    public function prepersons(): LengthAwarePaginator
    {
        return $this->isEHealthSearch
            ? $this->searchPrepersonFromEHealth()
            : $this->paginateLocalPrepersons();
    }

    /**
     * Apply the search filters, resetting pagination to the first page.
     * When an ID is given, the preperson is searched in eHealth instead of the local ones.
     *
     * @return void
     */
    public function search(): void
    {
        $this->resetPage();
        $this->applySearchFilters();
    }

    /**
     * Clear all search filters and reset pagination.
     *
     * @return void
     */
    public function resetFilters(): void
    {
        $this->reset(['searchId', 'searchName', 'searchBirthDate', 'isEHealthSearch', 'appliedFilters']);
        $this->resetPage();
    }

    /**
     * Validate the search filters and keep them for every page of the list.
     *
     * @return void
     */
    protected function applySearchFilters(): void
    {
        $this->searchId = trim($this->searchId);
        $this->isEHealthSearch = false;

        try {
            $this->validate(
                [
                    'searchId' => ['uuid'],
                    'searchBirthDate' => ['nullable', 'date_format:' . config('app.date_format')],
                ],
                attributes: [
                    'searchId' => __('preperson.patient_id'),
                    'searchBirthDate' => __('forms.birth_date'),
                ],
            );
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());

            throw $exception;
        }

        $this->appliedFilters = [
            'id' => $this->searchId,
            'name' => trim($this->searchName),
            'birth_date' => convertToYmd($this->searchBirthDate),
        ];
        $this->isEHealthSearch = filled($this->searchId);
    }

    /**
     * Paginate the prepersons of the current legal entity stored locally.
     *
     * @return LengthAwarePaginator
     */
    protected function paginateLocalPrepersons(): LengthAwarePaginator
    {
        $query = Preperson::with('createdByEmployee')->forLegalEntity(legalEntity()->id);

        if (!empty($this->appliedFilters['name'])) {
            $term = '%' . $this->appliedFilters['name'] . '%';

            $query->where(static function (Builder $subQuery) use ($term): void {
                $subQuery->whereLike('first_name', $term)
                    ->orWhereLike('last_name', $term)
                    ->orWhereLike('second_name', $term);
            });
        }

        if (!empty($this->appliedFilters['birth_date'])) {
            $query->whereDate('birth_date', $this->appliedFilters['birth_date']);
        }

        return $query->latest()->paginate(config('pagination.per_page'));
    }

    /**
     * Fetch the preperson searched by ID from eHealth, regardless of the legal entity it was created in.
     * Its local copy is refreshed with the response, since the row actions work with the local record.
     *
     * @return LengthAwarePaginator
     */
    protected function searchPrepersonFromEHealth(): LengthAwarePaginator
    {
        $prepersons = [];

        try {
            $validated = EHealth::preperson()->getById($this->appliedFilters['id'])->validate();
            $prepersons[] = Preperson::updateOrCreate(['uuid' => $validated['uuid']], $validated);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when getting a preperson by ID');
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store preperson from eHealth');
        }

        return new LengthAwarePaginator(collect($prepersons), count($prepersons), config('pagination.per_page'), 1, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
    }

    /**
     * Render the preperson index view.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.preperson.preperson-index', ['prepersons' => $this->prepersons]);
    }
}
