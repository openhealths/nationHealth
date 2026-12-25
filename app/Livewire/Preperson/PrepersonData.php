<?php

declare(strict_types=1);

namespace App\Livewire\Preperson;

use App\Classes\eHealth\EHealth;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\Preperson\Forms\PrepersonForm as Form;
use App\Livewire\Preperson\Traits\UpdatesPreperson;
use App\Models\LegalEntity;
use App\Models\MergeRequest;
use App\Models\Preperson;
use App\Traits\LogsExceptions;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

class PrepersonData extends Component
{
    use LogsExceptions;
    use UpdatesPreperson;

    public Form $form;

    /**
     * Local database ID of the route-bound preperson shown on the page.
     *
     * @var int
     */
    #[Locked]
    public int $prepersonId;

    /**
     * Local database ID of the record loaded into the edit form.
     * On this single-record page it is a constant (this preperson), so the modal can open client-side without a round-trip.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $editingId = null;

    /**
     * Initialize the component from the route-bound preperson and pre-fill the edit form.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Preperson  $preperson
     * @return void
     */
    public function mount(LegalEntity $legalEntity, Preperson $preperson): void
    {
        $this->prepersonId = $preperson->id;
        $this->editingId = $preperson->id;

        $this->form->fillFromPreperson($preperson);
    }

    /**
     * Fetch the latest preperson data from eHealth by its identifier and refresh the local record.
     *
     * @param  Preperson  $preperson
     * @return void
     */
    public function syncFromEHealth(Preperson $preperson): void
    {
        if (Auth::user()->cannot('view', $preperson)) {
            Session::flash('error', __('preperson.policy.view'));

            return;
        }

        try {
            $response = EHealth::preperson()->getById($preperson->uuid);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when fetching a preperson from eHealth');

            return;
        }

        try {
            $preperson->update($response->validate());
            // Otherwise the next edit would send the values from before the synchronization
            $this->form->fillFromPreperson($preperson);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to sync preperson from eHealth');

            return;
        }

        Session::flash('success', __('preperson.messages.synced'));
    }

    /**
     * Fetch the latest merge requests for this preperson from eHealth and refresh the local records.
     *
     * @param  Preperson  $preperson
     * @return void
     */
    public function syncMergeRequests(Preperson $preperson): void
    {
        if (Auth::user()->cannot('create', MergeRequest::class)) {
            Session::flash('error', __('preperson.policy.merge'));

            return;
        }

        try {
            $response = EHealth::mergeRequest()->getMergeRequests(['merge_person_id' => $preperson->uuid]);
            $mergeRequests = $response->map($response->validate(), $preperson->id);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when fetching merge requests');

            return;
        }

        try {
            if (!empty($mergeRequests)) {
                // Only the received columns are updated, as the list doesn't carry the consent form kept on approve
                MergeRequest::upsert($mergeRequests, ['uuid']);
            }
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to sync merge requests');

            return;
        }

        Session::flash('success', __('preperson.messages.merge_requests_synced'));
    }

    /**
     * Render the preperson data screen.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.preperson.preperson-data')
            ->with([
                'preperson' => Preperson::with([
                    'insertedByUser.party',
                    'updatedByUser.party',
                    'mergeRequests.masterPerson.names',
                ])->findOrFail($this->prepersonId),
            ]);
    }
}
