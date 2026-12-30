<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use Closure;
use Throwable;
use Carbon\Carbon;
use App\Models\User;
use App\Enums\User\Role;
use App\Models\LegalEntity;
use Illuminate\Support\Str;
use App\Auth\SessionBinder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Events\EHealthUserLogin;
use App\Classes\eHealth\EHealth;
use App\Mail\UserCredentialsMail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Session;
use App\Classes\eHealth\Api\EmployeeApi;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Validator;
use App\Auth\EHealth\Services\TokenStorage;
use App\Exceptions\EHealth\EHealthException;
use App\Classes\eHealth\Exceptions\ApiException;
use App\Http\Middleware\EnsureMisTwoFactorPassed;
use App\Exceptions\EHealth\EHealthConnectionException;
use Illuminate\Contracts\Validation\Validator as ResponseValidator;

class EHealthLoginController extends Controller
{
    protected bool $isFirstLogin = false;

    /**
     * Complete eHealth authentication, preserve external email warnings
     * and notify a newly assigned owner if the token lacks OWNER scopes.
     *
     * @param  Request  $request
     * @return null|RedirectResponse
     * @throws ApiException
     */
    public function __invoke(Request $request): ?RedirectResponse
    {
        // get the email entered by the user in the login form
        $sessionEmail = Session::pull('selected_email');
        $testUser = $sessionEmail && in_array($sessionEmail, config('ehealth.test.emails'), true);

        $isDevLogin = App::isLocal() && Session::pull('dev_login_callback', false);

        if ($request->query('error') === ApiException::ACCESS_DENIED) {
            return $this->redirectAfterAccessDenied($isDevLogin);
        }

        // exchange code to token && Pass certain emails anyway for testing purposes
        if (!$testUser && (config('ehealth.api.callback_prod') === false)) {
            $code = $request->input('code');
            $url = 'http://localhost/ehealth/oauth?code=' . $code;

            return redirect($url);
        }

        if (!$request->has('code')) {
            return Redirect::route('login');
        }

        // Only a user who has recently passed the MIS two-factor step may finish the eHealth login.
        // The local dev login authenticates against eHealth directly and has no such step.
        $misTwoFactorUserId = Session::get('mis_2fa.user_id');

        if (!App::isLocal() && !EnsureMisTwoFactorPassed::isGateValid(Session::get('mis_2fa'))) {
            Log::warning('eHealth login callback reached without a recent MIS two-factor step');

            return $this->breakAuth('auth.login.error.legal_entity.invalid_session');
        }

        $loginedGuard = Session::get('logined_guard', 'web');

        $selectedLegalEntityUuidFromSession = Session::pull('selected_legal_entity_uuid_for_ehealth');

        if (!$selectedLegalEntityUuidFromSession) {
            Log::warning('Legal Entity is not selected');

            return $this->breakAuth('auth.login.error.legal_entity_identity');
        }

        try {
            $eHealthTokenResponseData = $this->sendEHealthTokenRequest($request, $selectedLegalEntityUuidFromSession);
        } catch (ApiException $exception) {
            if (!$exception->isAccessDenied()) {
                throw $exception;
            }

            return $this->redirectAfterAccessDenied($isDevLogin);
        }

        if (empty($eHealthTokenResponseData)) {
            return Redirect::route('login')->with('error', __('auth.login.error.user_identity'));
        }

        $validator = $this->validateEHealthTokenResponse($eHealthTokenResponseData);

        if ($validator->fails()) {
            Log::error(__('auth.login.error.validation.auth', [], 'en'), ['errors' => $validator->errors()]);

            return Redirect::route('login')->with('error', __('auth.login.error.validation.auth'));
        }

        $validatedEHealthTokenData = $validator->validated();

        $tokenStorage = app(TokenStorage::class);

        // Grab whatever token this browser was carrying before it gets overwritten below,
        // so the eHealth session behind it can be terminated once the user is authenticated anew
        $previousBearerToken = $tokenStorage->getBearerToken();

        $tokenStorage->store($validatedEHealthTokenData);

        $authUserUUID = $validatedEHealthTokenData['user_id'];
        $authLegalEntityUUID = $validatedEHealthTokenData['details']['client_id'];

        Session::put('ehealth_legal_entity_uuid', $authLegalEntityUUID);

        // This checks if the user chose one LE, but eHealth returned another
        if ($selectedLegalEntityUuidFromSession !== $authLegalEntityUUID) {
            Log::warning('User selected a different Legal Entity in form than eHealth returned.', [
                'Selected in form' => $selectedLegalEntityUuidFromSession,
                'Returned by eHealth' => $authLegalEntityUUID,
                'User UUID' => $authUserUUID,
            ]);

            return $this->breakAuth('auth.login.error.legal_entity_identity');
        }

        $legalEntity = LegalEntity::whereUuid($authLegalEntityUUID)->firstOrFail();

        Auth::shouldUse($loginedGuard);

        $user = $this->findOrCreateUser($legalEntity, $authUserUUID, App::isLocal() ? null : $misTwoFactorUserId);

        if (!$user) {
            Log::error(__('auth.login.error.user_authentication', [], 'en'));

            return $this->breakAuth('auth.login.error.user_authentication');
        }

        if ($testUser && ($sessionEmail !== $user->email)) {
            Log::error(__('auth.login.error.test_user_email', [], 'en'));

            return $this->breakAuth('auth.login.error.test_user_email');
        }

        Auth::guard($loginedGuard)->login($user);

        new SessionBinder()->bind($user, $previousBearerToken);

        Session::forget('mis_2fa');

        $ehealthScopes = explode(
            ' ',
            trim(data_get($validatedEHealthTokenData, 'details.scope'))
        );

        $user->syncPermissions($ehealthScopes);
        app(TokenStorage::class)->storeScopesFromUserPermissions($user);

        // EmployeeCreate may assign OWNER before OwnerNewReplace runs.
        $hadOwnerRole = $user->hasRole(Role::OWNER->value, $loginedGuard);

        try {
            EHealthUserLogin::dispatch($user, $legalEntity, $authUserUUID, $ehealthScopes, $this->isFirstLogin, $loginedGuard);
        } catch (Throwable $exception) {
            $message = $exception->getMessage() ?: '';

            Log::error('EHealth login post-auth listener failed', [
                'user_id' => $user->id,
                'legal_entity_id' => $legalEntity->id,
                'selected_role' => Session::get('single_role_login'),
                'exception' => $message,
                'exception_class' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            return $this->breakAuth($message);
        }

        // Start a fresh inactivity window after the login listeners complete successfully.
        Session::put('last_activity', now()->timestamp);

        $user->refresh();

        if (!$user->party) {
            Session::put('selected_legal_entity_uuid', $legalEntity->uuid);
            $user->syncPermissions($ehealthScopes);
            app(TokenStorage::class)->storeScopesFromUserPermissions($user);

            return Redirect::route('party.verify');
        }

        if ($legalEntity) {
            Log::info(__('auth.login.success.user_auth', [], 'en'), ['User ID' => $user->id]);

            $user->syncPermissions($ehealthScopes);
            app(TokenStorage::class)->storeScopesFromUserPermissions($user);

            // Login listeners may assign OWNER after eHealth issues the token. Prompt for a new
            // combined login only if OWNER was just assigned and the current token lacks its scopes.
            if (!$hadOwnerRole
                && !Session::has('single_role_login')
                && $user->hasRole(Role::OWNER->value, $loginedGuard)
                && !$user->fresh()->hasAllowedRole(Role::OWNER)
            ) {
                Session::flash('owner_login_notice', __('auth.login.owner_assigned'));
            } elseif (Session::has('owner_login_notice')) {
                // TokenStorage saves the session, aging the notice flashed by OwnerNewReplace.
                Session::keep('owner_login_notice');
            }

            if (Session::has('owner_login_warning')) {
                Session::keep('owner_login_warning');
            }

            return Redirect::route('dashboard', [$legalEntity])->with(
                'success',
                $this->isFirstLogin ? __('auth.login.success.new_user_auth') : null
            );
        }

        Auth::guard($loginedGuard)->logout();

        return Redirect::route('login')->with('error', __('auth.login.error.legal_entity.wrong_request'));
    }

    /**
     * Finds an existing user or prepares a new one for the first login.
     * This method NO LONGER performs data synchronization.
     *
     * @param  LegalEntity  $legalEntity
     * @param  string  $authUserUUID
     * @param  int|null  $expectedUserId  User who passed the MIS two-factor step; anyone else is rejected before being created or bound
     * @return User|null
     * @throws ApiException
     */
    protected function findOrCreateUser(LegalEntity $legalEntity, string $authUserUUID, ?int $expectedUserId): ?User
    {
        $user = User::with('party')->where('uuid', $authUserUUID)->first();

        if ($user && $expectedUserId !== null && $user->id !== $expectedUserId) {
            Log::warning('eHealth returned a different user than the one who passed the MIS two-factor step', [
                'mis_user_id' => $expectedUserId,
                'ehealth_user_id' => $user->id
            ]);

            return null;
        }

        $syncStatus = $legalEntity->getEntityStatus();

        // If user already logged in before and legal entity sync is completed or processing
        if ($user && $syncStatus) {
            setPermissionsTeamId($legalEntity->id);
            $user->unsetRelation('roles')->unsetRelation('permissions');

            return $user;
        }

        $userDetailsValidator = $this->validateUserDetailsResponse(EmployeeApi::getUserDetails());

        if ($userDetailsValidator->fails()) {
            Log::error(
                __('auth.login.error.validation.user_details', [], 'en'),
                ['errors' => $userDetailsValidator->errors()]
            );

            return null;
        }

        [
            'id' => $ehealthUserId,
            'email' => $ehealthEmail,
            'inserted_at' => $ehealthInsertedAt
        ] = $userDetailsValidator->validated();

        if ($ehealthUserId !== $authUserUUID) {
            Log::error(__('auth.login.error.user_identity', [], 'en'));

            return null;
        }

        // If user exist in DB but not logged in before
        $user = User::where('email', $ehealthEmail)->first();

        // The user who passed the MIS two-factor step already exists, so nobody else may be created or bound here
        if ($expectedUserId !== null && $user?->id !== $expectedUserId) {
            Log::warning('eHealth returned a different user than the one who passed the MIS two-factor step', [
                'mis_user_id' => $expectedUserId,
                'ehealth_email' => $ehealthEmail
            ]);

            return null;
        }

        if (!$user) {
            $password = Str::random(8);

            $user = User::forceCreate([
                'uuid' => $ehealthUserId,
                'email' => $ehealthEmail,
                'password' => Hash::make($password),
                'inserted_at' => Carbon::parse($ehealthInsertedAt)
                    ->setTimezone(config('app.timezone'))
                    ->format('Y-m-d H:i:s'),
                'email_verified_at' => now(),
                'must_change_password' => true,
            ]);

            Log::info('Local user account was created during eHealth login.', [
                'user_id' => $user->id,
                'email' => $ehealthEmail,
                'ehealth_user_id' => $ehealthUserId,
            ]);

            try {
                Mail::to($user->email)->send(new UserCredentialsMail($ehealthEmail, $password));
            } catch (\Exception $e) {
                Log::error('Failed to send credentials email to user.', [
                    'user_id' => $user->id,
                    'user_email' => $user->email,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->isFirstLogin = true;

        // User can be created before first ehealth login (e.g. OWNER or any local admin)
        if (!$user->uuid) {
            $user->update(['uuid' => $ehealthUserId, 'inserted_at' => Carbon::parse($ehealthInsertedAt)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s')]);
        }

        setPermissionsTeamId($legalEntity->id);
        $user->unsetRelation('roles')->unsetRelation('permissions');

        return $user;
    }

    /**
     * Send request to EHealth to get the token for an auth code,
     * see: https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/oauth/exchange-oauth-code-grant-to-access-token
     *
     * @param  Request  $request
     * @param  string  $selectedLegalEntityUuidFromSession
     * @return array
     * @throws ApiException
     */
    protected function sendEHealthTokenRequest(Request $request, string $selectedLegalEntityUuidFromSession): array
    {
        return EmployeeApi::authenticate(
            $request->input('code'),
            $selectedLegalEntityUuidFromSession,
        );
    }

    /**
     * Only development login bypasses the eHealth page that displays the denial.
     *
     * @param  bool  $isDevLogin
     * @return RedirectResponse
     */
    protected function redirectAfterAccessDenied(bool $isDevLogin): RedirectResponse
    {
        Session::forget(['selected_legal_entity_uuid_for_ehealth', 'single_role_login', 'logined_guard']);

        return $isDevLogin
            ? Redirect::route('dev.login')->with('error', __('auth.login.error.access_denied'))
            : Redirect::route('login');
    }

    /**
     * If any error occurs...
     *
     * @param  string  $err  Text error message via translation
     * @return RedirectResponse
     */
    protected function breakAuth(string $err = ''): RedirectResponse
    {
        $err = $err ?: 'auth.login.error.common';

        Log::error(__($err, [], 'en'));

        // A failed revocation must not hide the error that caused the login to fail.
        $token = app(TokenStorage::class)->getBearerToken();

        if (\is_string($token) && $token !== '') {
            try {
                EHealth::legalEntity()->logout();
            } catch (EHealthException|EHealthConnectionException $exception) {
                Log::warning('eHealth logout failed while aborting login', [
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        $user = Auth::guard('ehealth')->user() ?? Auth::guard('web')->user();

        if ($user instanceof User) {
            new SessionBinder()->release($user);
        }

        // Clearing only the token leaves the guard authenticated, so the next request
        // replaces the original error with CheckSessionToken's "Invalid session" message.
        Auth::guard('ehealth')->logout();
        Auth::guard('web')->logout();

        Session::invalidate();
        Session::regenerateToken();

        return Redirect::route(App::isLocal() ? 'dev.login' : 'login')->with('error', __($err));
    }

    /**
     * Validate EHealth token exchange response
     * see response example: https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/oauth/exchange-oauth-code-grant-to-access-token?console=1
     *
     * @param  array  $data
     * @return ResponseValidator Returned only specified fields
     */
    protected function validateEHealthTokenResponse(array $data): ResponseValidator
    {
        return Validator::make($data, [
            'details' => ['required', 'array'],
            'details.client_id' => ['required', 'uuid', Rule::exists('legal_entities', 'uuid')],
            'details.scope' => [
                'required',
                function (string $attribute, string $value, Closure $fail) {
                    if ($attribute !== 'details.scope') {
                        return;
                    }

                    $scopesReceived = explode(' ', $value);
                    $scopesAvailable = collect(config('ehealth.roles'))
                        ->flatten()
                        ->unique()
                        ->toArray();
                    $diff = array_diff($scopesReceived, $scopesAvailable);

                    if (empty($diff)) {
                        return;
                    }

                    $fail('The following scopes are unsupported: ' . implode(', ', $diff));
                }
            ],
            'details.refresh_token' => ['required', 'string'],
            'user_id' => ['required', 'uuid'],
            'value' => ['required', 'string'],
            'expires_at' => ['required', 'numeric'],
        ]);
    }

    /**
     * Check authentication $response schema for errors
     *
     * @param  array  $data
     * @return ResponseValidator Returned only specified fields
     */
    protected function validateUserDetailsResponse(array $data): ResponseValidator
    {
        return Validator::make($data, [
            'id' => 'required|string',
            'email' => 'required|string',
            'is_blocked' => 'required|bool',
            'block_reason' => 'nullable|string',
            'person_id' => 'nullable|string',
            'tax_id' => 'nullable|string',
            'settings' => 'nullable|array',
            'inserted_at' => 'required|string',
            'updated_at' => 'required|string',
        ]);
    }
}
