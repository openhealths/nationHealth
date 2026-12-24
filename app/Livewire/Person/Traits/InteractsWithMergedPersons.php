<?php

declare(strict_types=1);

namespace App\Livewire\Person\Traits;

use App\Classes\eHealth\EHealth;
use App\Enums\Person\MergedPersonStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\MergedPerson;
use App\Models\Person\Person;
use App\Models\Preperson;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Throwable;

trait InteractsWithMergedPersons
{
    /**
     * Options of the selector that opens the records of the persons merged into this patient.
     *
     * @var array
     */
    public array $mergedPersons = [];

    /**
     * eHealth identifier of the merged person picked in the selector.
     *
     * @var string
     */
    public string $selectedMergedPerson = '';

    /**
     * Fetch the persons and prepersons merged into this patient from eHealth.
     *
     * @return void
     */
    public function searchMergedPersons(): void
    {
        if (Auth::user()->cannot('viewMergedPersons', Person::class)) {
            Session::flash('error', __('patients.policy.view_merged_persons'));

            return;
        }

        try {
            $response = EHealth::person()->searchPersonsMergedPersons($this->uuid);
            $mergedPersons = $response->map($response->validate(), $this->personId);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting merged persons');

            return;
        }

        try {
            MergedPerson::upsert(
                $mergedPersons,
                ['uuid'],
                new MergedPerson()->getFillable(),
            );
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while synchronizing merged persons');

            return;
        }

        $this->loadMergedPersons();

        if ($this->mergedPersons === []) {
            Session::flash('info', __('preperson.messages.no_merged_persons'));

            return;
        }

        Session::flash('success', __('preperson.messages.merged_persons_synced'));
    }

    /**
     * Open the records of the merged person picked in the selector, fetching the ones the merge response only
     * named by identifier along the way.
     *
     * @param  string  $mergedUuid
     * @return void
     */
    public function updatedSelectedMergedPerson(string $mergedUuid): void
    {
        if ($mergedUuid === '' || $this->personId === null) {
            return;
        }

        $mergedPerson = $this->patient()->mergedPersons()->whereMergedUuid($mergedUuid)->first();

        if ($mergedPerson === null) {
            return;
        }

        if ($mergedPerson->mergedPersonId !== null) {
            $this->redirectRoute(
                Auth::user()->can('view', Person::class) ? 'persons.summary' : 'persons.personal-data',
                [legalEntity(), 'person' => $mergedPerson->mergedPersonId],
                navigate: true,
            );

            return;
        }

        if (Auth::user()->cannot('viewAny', Preperson::class)) {
            Session::flash('error', __('preperson.policy.view'));

            return;
        }

        $prepersonId = $mergedPerson->mergedPrepersonId ?? $this->pullMergedPreperson($mergedPerson);

        if ($prepersonId === null) {
            return;
        }

        $this->redirectRoute(
            Auth::user()->can('view', Person::class) ? 'prepersons.summary' : 'prepersons.personal-data',
            [legalEntity(), 'preperson' => $prepersonId],
            navigate: true,
        );
    }

    /**
     * Build the dropdown options for the persons merged into this patient from local data.
     * The response only carries identifiers, so a merged person stays unnamed until their record is opened for the first time.
     *
     * @return void
     */
    protected function loadMergedPersons(): void
    {
        if ($this->personId === null) {
            return;
        }

        $this->mergedPersons = $this->patient()->mergedPersons()
            ->whereStatus(MergedPersonStatus::MERGED)
            ->with(['mergedPerson.names', 'mergedPreperson:id,external_id'])
            ->get()
            ->map(static function (MergedPerson $mergedPerson): array {
                $name = match (true) {
                    $mergedPerson->mergedPreperson !== null => __('preperson.merged_patient', [
                        'number' => $mergedPerson->mergedPreperson->externalId,
                    ]),
                    filled($mergedPerson->mergedPerson?->fullName) => $mergedPerson->mergedPerson->fullName,
                    default => __('preperson.merged_patient_unknown'),
                };

                return ['uuid' => $mergedPerson->mergedUuid, 'name' => $name];
            })
            ->all();
    }

    /**
     * Fetch the preperson a merged person stands for and keep their record locally. An identified person cannot be read
     * by identifier alone, it takes an approval on them, so a merged person that is not a preperson this legal entity
     * may read has no record of their own to open.
     *
     * @param  MergedPerson  $mergedPerson
     * @return int|null
     */
    protected function pullMergedPreperson(MergedPerson $mergedPerson): ?int
    {
        try {
            $response = EHealth::preperson()->getById($mergedPerson->mergedUuid);
            $prepersonData = $response->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle(
                'Error while fetching a merged preperson',
                __('preperson.messages.merged_patient_unavailable'),
            );

            return null;
        }

        try {
            $preperson = Preperson::updateOrCreate(['uuid' => $mergedPerson->mergedUuid], $prepersonData);
            $mergedPerson->update(['merged_preperson_id' => $preperson->id]);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Error while storing a merged preperson');

            return null;
        }

        return $preperson->id;
    }
}
