<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Auth\EHealthLoginController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\EmailController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Icd10Controller;
use App\Livewire\Actions\Logout;
use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\LoginDev;
use App\Livewire\Auth\MisLogin;
use App\Livewire\Auth\Register;
use App\Livewire\Auth\ResetPassword;
use App\Livewire\Auth\VerifyEmail;
use App\Livewire\Auth\VerifyPersonality;
use App\Livewire\Contract\CapitationContractCreate;
use App\Livewire\Contract\ContractIndex;
use App\Livewire\Contract\ContractShow;
use App\Livewire\Contract\ReimbursementContractCreate;
use App\Livewire\ContractRequest\ContractRequestEdit;
use App\Livewire\ContractRequest\ContractRequestIndex;
use App\Livewire\ContractRequest\ContractRequestShow;
use App\Models\Contracts\ContractRequest;
use App\Livewire\Dashboard;
use App\Livewire\DeviceRequest\DeviceRequestIndex;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Livewire\Declaration\DeclarationIndex;
use App\Livewire\Division\DivisionCreate;
use App\Livewire\Division\DivisionEdit;
use App\Livewire\Division\DivisionIndex;
use App\Livewire\Division\DivisionView;
use App\Livewire\Division\HealthcareService\HealthcareServiceCreate;
use App\Livewire\Division\HealthcareService\HealthcareServiceEdit;
use App\Livewire\Division\HealthcareService\HealthcareServiceIndex;
use App\Livewire\Division\HealthcareService\HealthcareServiceUpdate;
use App\Livewire\Division\HealthcareService\HealthcareServiceView;
use App\Livewire\Employee\EmployeeCreate;
use App\Livewire\Employee\EmployeeEdit;
use App\Livewire\Employee\EmployeeIndex;
use App\Livewire\Employee\EmployeePositionAdd;
use App\Livewire\EmployeeRequest\EmployeeRequestEdit;
use App\Livewire\EmployeeRequest\EmployeeRequestShow;
use App\Livewire\Employee\EmployeeShow;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Livewire\EmployeeRequest\EmployeeRequestIndex;
use App\Livewire\EmployeeRole\EmployeeRoleCreate;
use App\Livewire\EmployeeRole\EmployeeRoleIndex;
use App\Livewire\EmployeeRole\EmployeeRoleView;
use App\Livewire\Equipment\EquipmentCreate;
use App\Livewire\Equipment\EquipmentEdit;
use App\Livewire\Equipment\EquipmentIndex;
use App\Livewire\LegalEntity\LegalEntityDetails;
use App\Livewire\Equipment\EquipmentView;
use App\Livewire\LegalEntity\CreateLegalEntity;
use App\Livewire\LegalEntity\EditLegalEntity;
use App\Livewire\License\LicenseCreate;
use App\Livewire\License\LicenseEdit;
use App\Livewire\License\LicenseIndex;
use App\Livewire\License\LicenseView;
use App\Livewire\Party\PartyEdit;
use App\Livewire\Party\PartyVerify;
use App\Livewire\Party\PartyVerificationIndex;
use App\Livewire\Specimen\SpecimenCreate;
use App\Livewire\Specimen\SpecimenIndex;
use App\Models\MedicalEvents\Sql\Specimen;
use App\Models\Relations\Party;
use App\Models\Connection;
use App\Models\Declaration;
use App\Models\Division;
use App\Models\EmployeeRole;
use App\Models\Equipment;
use App\Models\HealthcareService;
use App\Models\LegalEntity;
use App\Models\License;
use App\Models\MedicalEvents\Sql\Encounter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Livewire\LegalEntity\Connections\LegalEntityConnectionShow;
use App\Livewire\LegalEntity\Connections\LegalEntityConnectionIndex;
use App\Livewire\LegalEntity\Connections\LegalEntityConnectionCreate;
use App\Repositories\Repository;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', [HomeController::class, 'index'])->name('home.index');
Route::post('/send-email', [EmailController::class, 'sendEmail'])->name('send.email');

/* Auth */

Route::get('/ehealth/oauth', EHealthLoginController::class)->name('ehealth.oauth.callback');

Route::middleware('guest')->group(function () {
    Route::get('login', Login::class)->middleware('mis.2fa')->name('login');
    Route::get('register', Register::class)->name('register');

    // Local MIS authentication: email/password login plus its password-reset lifecycle
    Route::prefix('mis')->group(function () {
        Route::get('login', MisLogin::class)->name('mis.login');
        Route::get('forgot-password', ForgotPassword::class)->name('forgot.password');
        Route::get('reset-password/{token}', ResetPassword::class)->name('password.reset');
    });

    Route::get('email/verify', VerifyEmail::class)->name('verification.notice');

    Route::get('email/verify/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    // Login to eHealth for development environment only
    if (App::isLocal()) {
        Route::get('dev/login', LoginDev::class)->name('dev.login');
    }
});

Route::post('logout', Logout::class)->name('logout');

Route::middleware(['auth:web', 'verified'])->group(function () {
    Route::prefix('/dashboard')->group(function () {
        Route::get('/', Dashboard::class)
            ->can('limitedAction', LegalEntity::class)
            ->name('dashboard.index');

        Route::get('/legal-entities/create', CreateLegalEntity::class)
            ->can('limitedAction', LegalEntity::class)
            ->name('legal-entity.new.create');

        Route::get('/connection/create', LegalEntityConnectionCreate::class)
            ->can('create', Connection::class)
            ->name('connection.create');
    });
});

/* Dashboard */
Route::middleware(['auth:ehealth', 'verified'])->group(function () {
    Route::get('/verify-personality', VerifyPersonality::class)->name('party.verify');

    Route::middleware(['can:access,legalEntity'])->prefix('/dashboard/{legalEntity}')
        ->whereNumber('legalEntity')
        ->group(function () {
            Route::get('/', [HomeController::class, 'dashboard'])->name('dashboard');

            Route::get('/edit', EditLegalEntity::class)
                ->can('edit', 'legalEntity')
                ->name('legal-entity.edit');

            Route::get('/create', CreateLegalEntity::class)
                ->can('create', LegalEntity::class)
                ->name('legal-entity.create');

            Route::get('/details', LegalEntityDetails::class)
                ->can('viewAny', LegalEntity::class)
                ->name('legal-entity.details');

            Route::get('/connection/create', LegalEntityConnectionCreate::class)
                ->can('create', Connection::class)
                ->name('connection.legal-entity.create');

            Route::prefix('connection')->name('connection.')->middleware(['permission:connection:read|client:read'])->group(function () {
                Route::get('/', LegalEntityConnectionIndex::class)->can('viewAny', Connection::class)->name('index');
                Route::get('/{connection}', LegalEntityConnectionShow::class)->can('view', 'connection')->name('show');
            });

            Route::get('/healthcare-service', HealthcareServiceIndex::class)
                ->name('healthcare-service.index')
                ->can('viewAny', HealthcareService::class);

            Route::prefix('division')->scopeBindings()->whereNumber('division')->group(function () {
                Route::get('/', DivisionIndex::class)->name('division.index')->can('viewAny', Division::class);
                Route::get('/create', DivisionCreate::class)->name('division.create')->can('create', Division::class);
                Route::get('/{division}', DivisionView::class)->name('division.view')->can('view', 'division');
                Route::get('/{division}/edit', DivisionEdit::class)->name('division.edit')->can('update', 'division');

                Route::prefix('{division}/healthcare-service')->name('healthcare-service.')->scopeBindings()->whereNumber('healthcareService')->middleware(['permission:division:read|division:details'])->group(static function () {
                    Route::get('/create', HealthcareServiceCreate::class)
                        ->name('create')
                        ->can('create', HealthcareService::class);
                    Route::get('/{healthcareService}', HealthcareServiceView::class)
                        ->name('view')
                        ->can('view', 'healthcareService');
                    Route::get('/{healthcareService}/edit', HealthcareServiceEdit::class)
                        ->name('edit')
                        ->can('edit', 'healthcareService');
                    Route::get('/{healthcareService}/update', HealthcareServiceUpdate::class)
                        ->name('update')
                        ->can('update', 'healthcareService');
                });
            });

            Route::prefix('employee')->name('employee.')->middleware('auth')->group(function () {
                Route::get('/', EmployeeIndex::class)->name('index')->can('viewAny', Employee::class);

                Route::get('/{employee}', EmployeeShow::class)
                    ->whereNumber('employee')
                    ->name('show')->middleware('can:view,employee');

                Route::get('/{employee}/edit', EmployeeEdit::class)
                    ->whereNumber('employee')
                    ->name('edit')->middleware('can:update,employee');
            });

            // --- Group for Employee Requests ---
            Route::prefix('employee-request')->name('employee-request.')->middleware('auth')->group(function () {
                Route::get('/', EmployeeRequestIndex::class)->name('index')->can('viewAny', EmployeeRequest::class);
                Route::get('/create', EmployeeCreate::class)->name('create')->can('create', EmployeeRequest::class);
                Route::get('/party/{party}/position-add', EmployeePositionAdd::class)->name('position-add');

                Route::get('/{employee_request}', EmployeeRequestShow::class)
                    ->whereNumber('employee_request')
                    ->name('show')->middleware('can:view,employee_request');

                Route::get('/{employee_request}/edit', EmployeeRequestEdit::class)
                    ->whereNumber('employee_request')
                    ->name('edit')->middleware('can:view,employee_request');
            });

            Route::get('/party-verifications', PartyVerificationIndex::class)
                ->name('party.verification.index')
                ->can('viewAnyVerification', Party::class);
            Route::get('/party/{party}/verification', PartyVerify::class)
                ->name('party.verification.show')
                ->can('viewVerification', 'party');
            Route::get('/party/{party}/edit', PartyEdit::class)
                ->name('party.edit')
                ->can('updatePersonalData', 'party');

            Route::prefix('employee-role')->name('employee-role.')->group(static function () {
                Route::get('/', EmployeeRoleIndex::class)
                    ->name('index')
                    ->can('viewAny', EmployeeRole::class);
                Route::get('/create', EmployeeRoleCreate::class)
                    ->name('create')
                    ->can('create', EmployeeRole::class);
                Route::get('/{employeeRole}', EmployeeRoleView::class)
                    ->name('view')
                    ->whereNumber('employeeRole')
                    ->can('view', 'employeeRole');
            });

            Route::get('/icd10/search', [Icd10Controller::class, 'search'])
                ->can('create', Encounter::class)
                ->name('icd10.search');
            Route::get('/icd10/lookup', [Icd10Controller::class, 'lookup'])->name('icd10.lookup');
            Route::get('/icd10/descriptions', [Icd10Controller::class, 'descriptions'])->name('icd10.descriptions');

            // --- Referrals ---
            Route::prefix('referrals')->name('referrals.')->group(function () {
                Route::get('/', \App\Livewire\Referral\ReferralIndex::class)
                    ->middleware('permission:service_request:read')
                    ->name('index');

                Route::prefix('api')->name('api.')->group(function () {
                    Route::get('/search', [ReferralController::class, 'search'])
                        ->middleware('permission:service_request:read')
                        ->name('search');
                    Route::post('/{uuid}/process', [ReferralController::class, 'process'])
                        ->middleware('permission:service_request:makeinprogress')
                        ->name('process');
                    Route::post('/{uuid}/complete', [ReferralController::class, 'complete'])
                        ->middleware('permission:service_request:complete')
                        ->name('complete');
                    Route::post('/{uuid}/cancel-usage', [ReferralController::class, 'cancelUsage'])
                        ->middleware('permission:service_request:use')
                        ->name('cancel-usage');
                });
            });

            // --- Medication Requests (ePrescriptions) ---
            Route::prefix('medication-requests')->name('medication-requests.')->group(function () {
                Route::get('/', \App\Livewire\MedicationRequest\MedicationRequestIndex::class)
                    ->middleware('permission:medication_dispense:write|medication_dispense:process|medication_request:details_pharm')
                    ->name('index');
            });

            // --- Device Requests (Медичні Вироби) ---
            Route::get('/device-requests', DeviceRequestIndex::class)
                ->can('viewAny', DeviceRequestRequest::class)->name('device-requests.index');

            // --- Group of Contracts (Already signed/active) ---
            Route::prefix('contract')->name('contract.')->group(function () {
                // Main page of existing contracts
                Route::get('/', ContractIndex::class)->name('index');

                // View (default type = 'contract')
                Route::get('/{contract}', ContractShow::class)->name('show');
            });

            // --- Contract Request Group (Contract Requests) ---
            Route::prefix('contract-request')->name('contract-request.')->group(function () {
                Route::get('/', ContractRequestIndex::class)->name('index');
                Route::get('/{contractRequest}', ContractRequestShow::class)
                    ->name('show')
                    ->middleware('can:view,contractRequest');
                Route::get('/{contractRequest}/edit', ContractRequestEdit::class)->name('edit');
                Route::get('/create/capitation', CapitationContractCreate::class)
                    ->name('capitation.create')
                    ->middleware('can:createCapitation,'.ContractRequest::class);
                Route::get('/create/reimbursement', ReimbursementContractCreate::class)
                    ->name('reimbursement.create')
                    ->middleware('can:createReimbursement,'.ContractRequest::class);
            });

            // Routes related to legal entity licenses; primary license can't be edited
            Route::prefix('license')->middleware(['permission:license:read|license:write'])
                ->name('license.')
                ->group(function () {
                    Route::get('/', LicenseIndex::class)->name('index')->can('viewAny', License::class);
                    Route::get('/create', LicenseCreate::class)->name('create')->can('create', License::class);

                    Route::middleware(['can:view,license'])->prefix('{license}')
                        ->whereNumber('license')->group(function () {
                            Route::get('/', LicenseView::class)->name('view')->can('view', 'license');
                            Route::get('/edit', LicenseEdit::class)->name('edit')->can('update', 'license');
                        });
                });

            Route::get('/care-plans', \App\Livewire\CarePlan\CarePlanIndex::class)
                ->name('care-plans.index');
            Route::get('/specimens', SpecimenIndex::class)
                ->can('view', Specimen::class)
                ->name('specimens.index');
            Route::get('/specimens/create', SpecimenCreate::class)
                ->can('create', Specimen::class)
                ->name('specimens.create');
            Route::get('/care-plans/create/{personId?}', \App\Livewire\CarePlan\CarePlanCreate::class)
                ->name('care-plans.create')
                ->can('create', \App\Models\CarePlan::class);
            $redirectEncounterCarePlan = static function (\App\Models\LegalEntity $legalEntity, \App\Models\MedicalEvents\Sql\Encounter $encounter) {
                $person = Repository::carePlan()->findPatient((int) $encounter->person_id) ?? abort(404);
                \Illuminate\Support\Facades\Gate::authorize('view', [$encounter, $person]);

                return redirect()->route('persons.encounters.care-plans.create', ['legalEntity' => $legalEntity, 'person' => $person, 'encounter' => $encounter]);
            };
            Route::get('/encounters/{encounter}/care-plan/create', $redirectEncounterCarePlan)
                ->whereNumber('encounter')
                ->can('create', \App\Models\CarePlan::class);
            Route::get('/encounter/{encounter}/care-plan/create', $redirectEncounterCarePlan)
                ->whereNumber('encounter')
                ->can('create', \App\Models\CarePlan::class);
            Route::get('/care-plans/{carePlan}', \App\Livewire\CarePlan\CarePlanShow::class)
                ->whereNumber('carePlan')
                ->can('view', 'carePlan')
                ->name('care-plans.show');
            Route::get('/care-plans/{carePlan}/activities/{activity}', \App\Livewire\CarePlan\Activity\Show\CarePlanActivityShow::class)
                ->whereNumber(['carePlan', 'activity'])
                ->scopeBindings()
                ->can('view', 'carePlan')
                ->name('care-plans.activities.show');
            Route::get('/care-plans/{carePlan}/edit', \App\Livewire\CarePlan\CarePlanUpdate::class)
                ->whereNumber('carePlan')
                ->can('view', 'carePlan')
                ->name('care-plans.edit');

            Route::prefix('equipment')->name('equipment.')->group(static function () {
                Route::get('/', EquipmentIndex::class)->name('index')->can('viewAny', Equipment::class);
                Route::get('/create', EquipmentCreate::class)->name('create')->can('create', Equipment::class);
                Route::get('/{equipment}/edit', EquipmentEdit::class)->name('edit')->can('edit', 'equipment');
                Route::get('/{equipment}', EquipmentView::class)->name('view')->can('view', 'equipment');
            });

            Route::prefix('data-access')->name('data-access.')->group(static function () {
                Route::get('/', \App\Livewire\Approval\ApprovalIndex::class)->name('index');
                Route::get('/{approval}', \App\Livewire\Approval\ApprovalView::class)->can('view', 'approval')->name('view');
            });

            require __DIR__ . '/dictionaries.php';

            Route::get('/declaration', DeclarationIndex::class)
                ->name('declaration.index')
                ->can('viewAny', Declaration::class);

            require __DIR__ . '/persons.php';
        });
});

Route::get('/page-not-found', fn () => view('errors.404'))->name('url.page-not-found');

/*
 * GLOBAL FALLBACK ROUTE (MUST BE LAST IN web.php)
 * This Route::fallback() will trigger for ANY request that has not been matched by any route above.
 * This is final 404 handler for both authenticated and unauthenticated users,
 * or for routes that simply do not fit into any structured groups.
 */
Route::fallback(static function (Request $request): RedirectResponse {
    // Unknown API URLs get a 404 response that the exception handler renders as JSON
    if ($request->is('api/*')) {
        abort(404);
    }

    return redirect()->route('url.page-not-found');
});
