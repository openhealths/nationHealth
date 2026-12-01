@php
    use App\Enums\Status;
    use App\Models\Connection;
    use App\Models\{Contracts\Contract,Contracts\ContractRequest,Declaration,DeclarationRequest,Division,EmployeeRole,Equipment,HealthcareService,LegalEntity,License};
    use App\Models\Employee\{Employee,EmployeeRequest};
    use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
    use App\Models\MedicalEvents\Sql\Specimen;
    use App\Models\Person\{Person,PersonRequest};
    use App\Models\Preperson;
    use App\Models\Relations\PersonVerificationDetail;
    use Illuminate\Support\Facades\Auth;

    $isLegalEntityNew = legalEntity()?->status === Status::NEW->value;
@endphp

<aside
    id="drawer-navigation"
    class="fixed top-0 left-0 z-40 h-screen w-78 -translate-x-full border-r border-gray-200 bg-white pt-14 transition-transform max-lg:h-dvh max-lg:max-w-[calc(100%-1rem)] lg:translate-x-0 dark:border-gray-700 dark:bg-gray-800"
    aria-label="Sidebar"
>
    <div class="h-full overflow-y-auto bg-white px-3 py-5 scheme-light dark:bg-gray-800 dark:scheme-dark">
        <ul class="space-y-2">
            @if (Auth::user()->can('viewAny', LegalEntity::class) || Auth::user()->can('limitedAction', LegalEntity::class))
                <li x-data="{ open: {{ request()->routeIs('legal-entity.*') ? 'true' : 'false' }} }" class="space-y-2">
                    <button
                        @click="open = ! open"
                        type="button"
                        class="menu-item"
                        @style([
                            'cursor: default' => $isLegalEntityNew,
                            'pointer-events: none' => $isLegalEntityNew,
                        ])
                        aria-controls="dropdown-legal-entity"
                        :aria-expanded="open"
                        @disabled($isLegalEntityNew)
                    >
                        @icon('institution')
                        <span>{{ __('forms.institution') }}</span>

                        <svg
                            fill="currentColor"
                            viewBox="0 0 20 20"
                            xmlns="http://www.w3.org/2000/svg"
                            :class="{ 'rotate-180': open, 'rotate-0': ! open }"
                        >
                            <path
                                fill-rule="evenodd"
                                d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                clip-rule="evenodd"
                            ></path>
                        </svg>
                    </button>

                    <ul
                        id="dropdown-legal-entity"
                        @if (!request()->routeIs('legal-entity.*')) x-cloak @endif
                        class="space-y-2 py-2"
                        x-show="open"
                        x-transition:enter="transition ease-out duration-100"
                        x-transition:enter-start="transform opacity-0 scale-95"
                        x-transition:enter-end="transform opacity-100 scale-100"
                        x-transition:leave="transition ease-in duration-75"
                        x-transition:leave-start="transform opacity-100 scale-100"
                        x-transition:leave-end="transform opacity-0 scale-95"
                    >
                        @if (legalEntity())
                            @can('access', legalEntity())
                                <li>
                                    <a
                                        href="{{ route('legal-entity.details', [legalEntity()]) }}"
                                        class="submenu-item {{ request()->routeIs('legal-entity.details.*') ? 'submenu-item-active' : '' }}"
                                    >
                                        @icon('details')
                                        <span>{{ __('forms.details') }}</span>
                                    </a>
                                </li>
                            @endcan
                        @endif

                        @if (legalEntity()?->type->name !== LegalEntity::TYPE_MSP_LIMITED)
                            @if (legalEntity())
                                @can('edit', [LegalEntity::class, legalEntity()])
                                    <li>
                                        <a
                                            href="{{ route('legal-entity.edit', [legalEntity()]) }}"
                                            class="submenu-item {{ request()->routeIs('legal-entity.edit.*') ? 'submenu-item-active' : '' }}"
                                        >
                                            @icon('edit2')
                                            <span>{{ __('forms.edit') }}</span>
                                        </a>
                                    </li>
                                @endcan
                            @endif

                            @canany(['create', 'limitedAction'], LegalEntity::class)
                                <li>
                                    <a
                                        href="{{
                                            legalEntity()
                                            ? route('legal-entity.create', [legalEntity()->id])
                                            : route('legal-entity.new.create')
                                        }}"
                                        class="submenu-item"
                                    >
                                        @icon('create')
                                        <span>{{ __('forms.create_legal_entity') }}</span>
                                    </a>
                                </li>
                            @endcanany
                        @endif
                    </ul>
                </li>
            @endif

            @if (legalEntity())
                @canany(['create', 'viewAny'], Connection::class)
                    <li>
                        <a
                            href="{{
                                Auth::user()->can('viewAny', Connection::class)
                                ? route('connection.index', [legalEntity()])
                                : route('connection.legal-entity.create', [legalEntity()])
                            }}"
                            class="menu-item-simple {{ request()->routeIs('connection.*') ? 'menu-item-active' : '' }}"
                        >
                            @icon('connection-two-way')
                            <span>{{ __('legal-entity-connection.connection_sidebar') }}</span>
                        </a>
                    </li>
                @endcanany
            @endif

            @if (legalEntity() && Auth::user()->cannot('limitedAction', LegalEntity::class))
                @can('viewAny', Division::class)
                    <li>
                        <a
                            href="{{ route('division.index', [legalEntity()]) }}"
                            class="menu-item-simple {{ request()->routeIs('division.*') ? 'menu-item-active' : '' }}"
                        >
                            @icon('divisions')
                            <span>{{ __('forms.divisions') }}</span>
                        </a>
                    </li>
                @endcan

                @can('viewAny', HealthcareService::class)
                    <li>
                        <a
                            href="{{ route('healthcare-services.index', [legalEntity()]) }}"
                            class="menu-item-simple {{ request()->routeIs('healthcare-services.*') ? 'menu-item-active' : '' }}"
                        >
                            @icon('settings')
                            <span>{{ __('forms.services') }}</span>
                        </a>
                    </li>
                @endcan

                @if (Auth::user()->can('viewAny', Employee::class) || Auth::user()->can('viewAny', EmployeeRequest::class))
                    <li
                        x-data="{ open: {{ request()->routeIs('employee.*', 'employee-request.*', 'employee-role.*', 'party.verification.*') ? 'true' : 'false' }} }"
                        class="space-y-2"
                    >
                        <button
                            @click="open = ! open"
                            type="button"
                            class="menu-item"
                            aria-controls="dropdown-employees"
                            :aria-expanded="open"
                        >
                            @icon('employees')
                            <span>{{ __('forms.employees') }}</span>

                            <svg
                                fill="currentColor"
                                viewBox="0 0 20 20"
                                xmlns="http://www.w3.org/2000/svg"
                                :class="{ 'rotate-180': open, 'rotate-0': ! open }"
                            >
                                <path
                                    fill-rule="evenodd"
                                    d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                    clip-rule="evenodd"
                                ></path>
                            </svg>
                        </button>

                        <ul
                            id="dropdown-employees"
                            @if (!request()->routeIs('employee.*', 'employee-request.*', 'employee-role.*', 'party.verification.*')) x-cloak @endif
                            class="space-y-2 py-2"
                            x-show="open"
                            x-transition:enter="transition ease-out duration-100"
                            x-transition:enter-start="transform opacity-0 scale-95"
                            x-transition:enter-end="transform opacity-100 scale-100"
                            x-transition:leave="transition ease-in duration-75"
                            x-transition:leave-start="transform opacity-100 scale-100"
                            x-transition:leave-end="transform opacity-0 scale-95"
                        >
                            <li>
                                <a
                                    href="{{ route('employee.index', [legalEntity()]) }}"
                                    class="submenu-item {{ request()->routeIs('employee.*') ? 'submenu-item-active' : '' }}"
                                >
                                    @icon('positions')
                                    <span>{{ __('forms.positions') }}</span>
                                </a>
                            </li>

                            {{-- Register of applications --}}
                            @can('viewAny', EmployeeRequest::class)
                                <li>
                                    <a
                                        href="{{ route('employee-request.index', [legalEntity()]) }}"
                                        class="submenu-item {{ request()->routeIs('employee-request.*') ? 'submenu-item-active' : '' }}"
                                    >
                                        @icon('pencil-clipboard', )
                                        <span class="ml-3">Реєстр заявок</span>
                                    </a>
                                </li>
                            @endcan

                            @can('viewAny', EmployeeRole::class)
                                <li>
                                    <a
                                        href="{{ route('employee-role.index', [legalEntity()]) }}"
                                        class="submenu-item {{ request()->routeIs('employee-role.*') ? 'submenu-item-active' : '' }}"
                                    >
                                        @icon('users-roles')
                                        <span class="ml-3">{{ __('employee-roles.label') }}</span>
                                    </a>
                                </li>
                            @endcan

                            @can('party_verification:details')
                                <li>
                                    <a
                                        href="{{ route('party.verification.index', [legalEntity()]) }}"
                                        class="submenu-item {{ request()->routeIs('party.verification.*') ? 'submenu-item-active' : '' }}"
                                    >
                                        @icon('verifications')
                                        <span>{{ __('forms.verifications') }}</span>
                                    </a>
                                </li>
                            @endcan
                        </ul>
                    </li>
                @endif

                {{-- Section of Contracts (Dropdown) --}}
                @if (Auth::user()->can('viewAny', Contract::class) || Auth::user()->can('viewAny', ContractRequest::class))
                    <li x-data="{ open: {{ request()->routeIs('contract*') ? 'true' : 'false' }} }" class="space-y-2">
                        <button
                            @click="open = ! open"
                            type="button"
                            class="menu-item"
                            aria-controls="dropdown-contracts"
                            :aria-expanded="open"
                        >
                            @icon('contracts')
                            <span>{{ __('Договори') }}</span>

                            <svg
                                fill="currentColor"
                                viewBox="0 0 20 20"
                                xmlns="http://www.w3.org/2000/svg"
                                :class="{ 'rotate-180': open, 'rotate-0': ! open }"
                            >
                                <path
                                    fill-rule="evenodd"
                                    d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                    clip-rule="evenodd"
                                ></path>
                            </svg>
                        </button>

                        <ul
                            id="dropdown-contracts"
                            @if (!request()->routeIs('contract*')) x-cloak @endif
                            class="space-y-2 py-2"
                            x-show="open"
                            x-transition:enter="transition ease-out duration-100"
                            x-transition:enter-start="transform opacity-0 scale-95"
                            x-transition:enter-end="transform opacity-100 scale-100"
                            x-transition:leave="transition ease-in duration-75"
                            x-transition:leave-start="transform opacity-100 scale-100"
                            x-transition:leave-end="transform opacity-0 scale-95"
                        >
                            <li>
                                <a
                                    href="{{ route('contract-request.index', [legalEntity()]) }}"
                                    class="submenu-item {{ request()->routeIs('contract-request.*') ? 'submenu-item-active' : '' }}"
                                >
                                    @icon('hugeicons-contracts')
                                    <span>{{ __('contracts.contract_requests') }}</span>
                                </a>
                            </li>

                            <li>
                                <a
                                    href="{{ route('contract.index', [legalEntity()]) }}"
                                    class="submenu-item {{ request()->routeIs('contract.*') ? 'submenu-item-active' : '' }}"
                                >
                                    @icon('document-catch-up')
                                    <span>{{ __('contracts.contracts_list') }}</span>
                                </a>
                            </li>
                        </ul>
                    </li>
                @endif

                @can('viewAny', License::class)
                    <li>
                        <a
                            href="{{ route('license.index', [legalEntity()]) }}"
                            class="menu-item-simple {{ request()->routeIs('license.*') ? 'menu-item-active' : '' }}"
                        >
                            @icon('licenses')
                            <span>{{ __('forms.licenses') }}</span>
                        </a>
                    </li>
                @endcan

                @if (Auth::user()->can('viewAny', Declaration::class) || Auth::user()->can('viewAny', DeclarationRequest::class))
                    <li>
                        <a
                            href="{{ route('declaration.index', [legalEntity()]) }}"
                            class="menu-item-simple {{ request()->routeIs('declaration.*') ? 'menu-item-active' : '' }}"
                        >
                            @icon('declaration')
                            <span>{{ __('forms.declarations') }}</span>
                        </a>
                    </li>
                @endif

                @if (Auth::user()->can('viewAny', Person::class) || Auth::user()->can('viewAny', PersonRequest::class))
                    <li>
                        <a
                            href="{{ route('persons.index', [legalEntity()]) }}"
                            class="menu-item-simple {{ request()->routeIs('persons.*') && !request()->routeIs('persons.care-plans', 'persons.verifications') ? 'menu-item-active' : '' }}"
                        >
                            @icon('patients')
                            <span>{{ __('patients.patients') }}</span>
                        </a>
                    </li>
                @endif

                @can('viewAny', PersonVerificationDetail::class)
                    <li
                        x-data="{ open: {{ request()->routeIs('persons.verifications') ? 'true' : 'false' }} }"
                        class="space-y-2"
                    >
                        <button
                            @click="open = ! open"
                            type="button"
                            class="menu-item"
                            aria-controls="dropdown-my-patients"
                            :aria-expanded="open"
                        >
                            @icon('fluent-patient')
                            <span>{{ __('patients.my_patients') }}</span>

                            <svg
                                fill="currentColor"
                                viewBox="0 0 20 20"
                                xmlns="http://www.w3.org/2000/svg"
                                :class="{ 'rotate-180': open, 'rotate-0': ! open }"
                            >
                                <path
                                    fill-rule="evenodd"
                                    d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                    clip-rule="evenodd"
                                ></path>
                            </svg>
                        </button>

                        <ul
                            id="dropdown-my-patients"
                            @if (!request()->routeIs('persons.verifications')) x-cloak @endif
                            class="space-y-2 py-2"
                            x-show="open"
                            x-transition:enter="transition ease-out duration-100"
                            x-transition:enter-start="transform opacity-0 scale-95"
                            x-transition:enter-end="transform opacity-100 scale-100"
                            x-transition:leave="transition ease-in duration-75"
                            x-transition:leave-start="transform opacity-100 scale-100"
                            x-transition:leave-end="transform opacity-0 scale-95"
                        >
                            <li>
                                <a
                                    href="{{ route('persons.verifications', [legalEntity()]) }}"
                                    class="submenu-item {{ request()->routeIs('persons.verifications') ? 'submenu-item-active' : '' }}"
                                >
                                    @icon('verifications')
                                    <span>{{ __('forms.verifications') }}</span>
                                </a>
                            </li>
                        </ul>
                    </li>
                @endcan

                @can('viewAny', Preperson::class)
                    <li>
                        <a
                            href="{{ route('prepersons.index', [legalEntity()]) }}"
                            class="menu-item-simple {{ request()->routeIs('prepersons.*') ? 'menu-item-active' : '' }}"
                        >
                            @icon('person')
                            <span>{{ __('preperson.label') }}</span>
                        </a>
                    </li>
                @endcan

                <li>
                    <a
                        href="{{ route('care-plans.index', [legalEntity()]) }}"
                        class="menu-item-simple {{ (request()->routeIs('care-plan.*') || request()->routeIs('persons.care-plans')) ? 'menu-item-active' : '' }}"
                    >
                        @icon('hugeicons-contracts')
                        <span>{{ __('care-plan.care_plan') }}</span>
                    </a>
                </li>

                @if (legalEntity()->isPharmacy())
                    <li>
                        <a
                            href="{{ route('medication-requests.index', [legalEntity()]) }}"
                            class="menu-item-simple {{ request()->routeIs('medication-requests.*') ? 'menu-item-active' : '' }}"
                        >
                            @icon('medication-requests')
                            <span>Електронні рецепти</span>
                        </a>
                    </li>
                @else
                    <li>
                        <a
                            href="{{ route('referrals.index', [legalEntity()]) }}"
                            class="menu-item-simple {{ request()->routeIs('referrals.*') ? 'menu-item-active' : '' }}"
                        >
                            @icon('referrals')
                            <span>Направлення</span>
                        </a>
                    </li>
                @endif

                @can('viewAny', DeviceRequestRequest::class)
                    <li>
                        <a
                            href="{{ route('device-requests.index', [legalEntity()]) }}"
                            class="menu-item-simple {{ request()->routeIs('device-requests.index') ? 'menu-item-active' : '' }}"
                        >
                            @icon('device-requests')
                            <span>{{ __('device-requests.labels.registry') }}</span>
                        </a>
                    </li>
                @endcan

                @can('view', Specimen::class)
                    <li>
                        <a
                            href="{{ route('specimens.index', [legalEntity()]) }}"
                            class="menu-item-simple {{ request()->routeIs('specimens.*') ? 'menu-item-active' : '' }}"
                        >
                            @icon('sample-outline')
                            <span>{{ __('specimens.sidebar_title') }}</span>
                        </a>
                    </li>
                @endcan

                @can('viewAny', Equipment::class)
                    <li>
                        <a
                            href="{{ route('equipment.index', [legalEntity()]) }}"
                            class="menu-item-simple {{ request()->routeIs('equipment.*') ? 'menu-item-active' : '' }}"
                        >
                            @icon('equipment')
                            <span>{{ __('equipments.label') }}</span>
                        </a>
                    </li>
                @endcan

                <li>
                    <a
                        href="{{ route('data-access.index', [legalEntity()]) }}"
                        class="menu-item-simple {{ request()->routeIs('data-access.*') ? 'menu-item-active' : '' }}"
                    >
                        @icon('hugeicons-access')
                        <span>{{ __('patients.data_access') }}</span>
                    </a>
                </li>

                <li x-data="{ open: {{ request()->routeIs('dictionaries.*') ? 'true' : 'false' }} }" class="space-y-2">
                    <button
                        @click="open = ! open"
                        type="button"
                        class="menu-item"
                        aria-controls="dropdown-dictionaries"
                        :aria-expanded="open"
                    >
                        @icon('library-linear')
                        <span>{{ __('dictionaries.label') }}</span>

                        <svg
                            fill="currentColor"
                            viewBox="0 0 20 20"
                            xmlns="http://www.w3.org/2000/svg"
                            :class="{ 'rotate-180': open, 'rotate-0': ! open }"
                        >
                            <path
                                fill-rule="evenodd"
                                d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                clip-rule="evenodd"
                            ></path>
                        </svg>
                    </button>

                    <ul
                        id="dropdown-dictionaries"
                        @if (!request()->routeIs('dictionaries.*')) x-cloak @endif
                        class="space-y-2 py-2"
                        x-show="open"
                        x-transition:enter="transition ease-out duration-100"
                        x-transition:enter-start="transform opacity-0 scale-95"
                        x-transition:enter-end="transform opacity-100 scale-100"
                        x-transition:leave="transition ease-in duration-75"
                        x-transition:leave-start="transform opacity-100 scale-100"
                        x-transition:leave-end="transform opacity-0 scale-95"
                    >
                        <li>
                            <a
                                href="{{ route('dictionaries.medication-programs.index', [legalEntity()]) }}"
                                class="submenu-item {{ request()->routeIs('dictionaries.medication-programs.*') ? 'submenu-item-active' : '' }}"
                            >
                                @icon('boxicons-file')
                                <span>{{ __('dictionaries.medication_programs.title') }}</span>
                            </a>
                        </li>
                        <li>
                            <a
                                href="{{ route('dictionaries.service-programs.index', [legalEntity()]) }}"
                                class="submenu-item {{ request()->routeIs('dictionaries.service-programs.*') ? 'submenu-item-active' : '' }}"
                            >
                                @icon('boxicons-file')
                                <span>{{ __('dictionaries.service_programs.title') }}</span>
                            </a>
                        </li>

                        @can('view-drugs')
                            <li>
                                <a
                                    href="{{ route('dictionaries.drug-list.index', [legalEntity()]) }}"
                                    class="submenu-item {{ request()->routeIs('dictionaries.drug-list.*') ? 'submenu-item-active' : '' }}"
                                >
                                    @icon('boxicons-file')
                                    <span>{{ __('dictionaries.drug_list.title') }}</span>
                                </a>
                            </li>
                        @endcan

                        @can('view-service-catalog')
                            <li>
                                <a
                                    href="{{ route('dictionaries.service-catalog.index', [legalEntity()]) }}"
                                    class="submenu-item {{ request()->routeIs('dictionaries.service-catalog.*') ? 'submenu-item-active' : '' }}"
                                >
                                    @icon('boxicons-file')
                                    <span>{{ __('dictionaries.service_catalog.title') }}</span>
                                </a>
                            </li>
                        @endcan
                        <li>
                            <a
                                href="{{ route('dictionaries.condition-diagnose.index', [legalEntity()]) }}"
                                class="submenu-item {{ request()->routeIs('dictionaries.condition-diagnose.*') ? 'submenu-item-active' : '' }}"
                            >
                                @icon('boxicons-file')
                                <span>{{ __('dictionaries.condition_diagnose.title') }}</span>
                            </a>
                        </li>
                        <li>
                            <a
                                href="{{ route('dictionaries.forbidden-group.index', [legalEntity()]) }}"
                                class="submenu-item {{ request()->routeIs('dictionaries.forbidden-group.*') ? 'submenu-item-active' : '' }}"
                            >
                                @icon('boxicons-file')
                                <span>{{ __('dictionaries.forbidden_group.title') }}</span>
                            </a>
                        </li>
                        <li>
                            <a
                                href="{{ route('dictionaries.medical-device.index', [legalEntity()]) }}"
                                class="submenu-item {{ request()->routeIs('dictionaries.medical-device.*') ? 'submenu-item-active' : '' }}"
                            >
                                @icon('boxicons-file')
                                <span>{{ __('dictionaries.medical_device.title') }}</span>
                            </a>
                        </li>
                        @can('view-device-definitions')
                            <li>
                                <a
                                    href="{{ route('dictionaries.device-definition.index', [legalEntity()]) }}"
                                    class="submenu-item {{ request()->routeIs('dictionaries.device-definition.*') ? 'submenu-item-active' : '' }}"
                                >
                                    @icon('boxicons-file')
                                    <span>{{ __('dictionaries.medical_device.page_title') }}</span>
                                </a>
                            </li>
                        @endcan
                    </ul>
                </li>
            @endif

            {{-- Create connection for unauthorized (by eHealth) user --}}
            @if (!legalEntity() && Auth::user()->can('create', Connection::class))
                <li>
                    <a
                        href="{{ route('connection.create') }}"
                        class="menu-item-simple {{ request()->routeIs('connection.*') ? 'menu-item-active' : '' }}"
                    >
                        @icon('connection-two-way')
                        <span>{{ __('legal-entity-connection.connection_sidebar') }}</span>
                    </a>
                </li>
            @endif
        </ul>
    </div>
</aside>
