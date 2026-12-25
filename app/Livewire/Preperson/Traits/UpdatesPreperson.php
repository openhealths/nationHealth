<?php

declare(strict_types=1);

namespace App\Livewire\Preperson\Traits;

use App\Classes\eHealth\EHealth;
use App\Core\Arr;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\Preperson;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Updating a registered preperson and registering their death, for the components with the preperson form.
 */
trait UpdatesPreperson
{
    /**
     * Validate the edited preperson, push the changes to eHealth and persist the response locally.
     * Tells whether the changes were saved, as the modal stays open for the corrections otherwise.
     *
     * @param  Preperson  $preperson
     * @return bool
     */
    public function saveEdit(Preperson $preperson): bool
    {
        if (Auth::user()->cannot('update', $preperson)) {
            Session::flash('error', __('preperson.policy.update'));

            return false;
        }

        try {
            $validated = $this->form->validate($this->form->rulesForUpdate($preperson));
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());

            throw $exception;
        }

        $personData = $validated['person'];

        if (!empty($personData['birthDate'])) {
            $personData['birthDate'] = convertToYmd($personData['birthDate']);
        }

        // The cleared second name is sent as null, because the old value is kept when the field is omitted
        $payload = removeEmptyKeys(Arr::toSnakeCase($personData)) + ['second_name' => null];

        try {
            $response = EHealth::preperson()->update($preperson->uuid, $payload);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when updating a preperson');

            return false;
        }

        try {
            $preperson->update($response->validate());
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to update preperson');

            return false;
        }

        Session::flash('success', __('preperson.messages.updated'));

        return true;
    }

    /**
     * Validate the death date, register it in eHealth (which deactivates the record) and persist the response locally.
     * Tells whether the death was registered, as the modal stays open otherwise.
     *
     * @param  Preperson  $preperson
     * @return bool
     */
    public function registerDeath(Preperson $preperson): bool
    {
        if (Auth::user()->cannot('update', $preperson)) {
            Session::flash('error', __('preperson.policy.update'));

            return false;
        }

        $validated = $this->form->validate($this->form->rulesForDeath());

        $payload = ['death_date' => convertToYmd($validated['deathDate'])];

        try {
            $response = EHealth::preperson()->update($preperson->uuid, $payload);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error when registering a preperson death');

            return false;
        }

        try {
            $preperson->update($response->validate());
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to register preperson death');

            return false;
        }

        $this->form->reset('deathDate');
        Session::flash('success', __('preperson.messages.death_registered'));

        return true;
    }
}
