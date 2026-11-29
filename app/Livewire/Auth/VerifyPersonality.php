<?php

declare(strict_types=1);

namespace App\Livewire\Auth;

use App\Core\BaseForm;
use Livewire\Component;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use Livewire\Attributes\Layout;
use App\Events\EhealthUserVerified;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use App\Models\Employee\EmployeeRequest;
use App\Exceptions\Cipher\CipherConnectionException;
use App\Exceptions\Cipher\CipherException;

#[Layout('layouts.guest')]
class VerifyPersonality extends Component
{
    public BaseForm $form;

    public function login(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        $validated = $this->form->validate($this->form->signingRules());

        try {
            $response = signatureService()->getPersonalData(
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password']
            );
        } catch (CipherException|CipherConnectionException $exception) {
            $exception->handle('Error when loading KEP key', 'Сталася помилка під час завантаження ключа');

            return;
        }

        $ownerFullName = $response?->getOwnerFullName();
        $taxId = $response?->getTaxId();
        [$lastName, $firstName, $secondName] = explode(' ', $ownerFullName);

        /*
         * Search for the Party (person) based on the e-signature data.
         * We no longer check for `whereNull('user_id')` as this column
         * was removed from the 'parties' table during refactoring.
         */
        $party = Party::whereTaxId($taxId)
            ->whereRaw('LOWER(TRIM(last_name)) = ?', [mb_strtolower($lastName)])
            ->whereRaw('LOWER(TRIM(first_name)) = ?', [mb_strtolower($firstName)])
            ->whereRaw('LOWER(TRIM(second_name)) = ?', [mb_strtolower($secondName)])
            ->first();

        if (!$party) {
            Session::flash('error', __('Співпадінь не знайдено, зверніться до адміністратора'));

            return;
        }

        $user = Auth::user();

        $legalEntityUuid = Session::pull('selected_legal_entity_uuid');
        $legalEntity = LegalEntity::whereUuid($legalEntityUuid)->firstOrFail();

        // Get all EmployeeRequests for the user's email that are APPROVED and have a start_date, ordered by most recent
        $employeeRequests = EmployeeRequest::approvedForEmail($user->email, $legalEntity->id)
            ->whereNotNull('start_date')
            ->latest('applied_at')
            ->get();

        if ($employeeRequests->isEmpty()) {
            Session::flash('error', __('Для вашого профілю не знайдено записів про посади у цьому закладі. Зверніться до адміністратора.'));

            return;
        }

        // Find APPROVED employees of this party in the selected legal entity whose
        // employee type, position, and start date match one of the account's approved requests.
        $matchesEmployees = $party->employees()
            ->matchingApprovedRequests($legalEntity->id, $employeeRequests);

        // Clone the query so whereNull('user_id') applies only to the update and does not
        // conflict with whereUserId($user->id) when checking already-linked employees below.
        $affectedRows = (clone $matchesEmployees)->whereNull('user_id')->update(['user_id' => $user->id]);

        if ($affectedRows === 0 && !$matchesEmployees->whereUserId($user->id)->exists()) {
            Session::flash('error', __('auth.login.error.no_active_positions'));

            return;
        }

        /*
         * Link the verified Party only after the employee checks above succeed.
         * associate($party) sets party_id and updates the User's in-memory party
         * relation to the same Party. save() writes this link to the users table.
         *
         * This check (`!$user->partyId`) is crucial for idempotency.
         * It handles scenarios where a user might land on this verification
         * page even after they are already linked to a Party.
         *
         * How can this happen?
         * 1. User verifies successfully, `$user->partyId` is set.
         * 2. They are redirected to the dashboard.
         * 3. They use the browser's "Back" button, which re-loads this page.
         * 4. They (mistakenly) try to submit the form a second time.
         *
         * This `if` block prevents our code from trying to re-link an
         * already-linked user.
         */
        if (!$user->partyId) {
            $user->party()->associate($party)->save();
        }

        EhealthUserVerified::dispatch($user, $legalEntity->id);

        $this->redirectRoute('dashboard', ['legalEntity' => $legalEntity], navigate: true);
    }
}
