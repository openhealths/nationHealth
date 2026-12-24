@extends('layouts.base')

@section('title', __('general.site_title'))
@section('description', __('general.site_description'))

@section('content')
    <script>
        if (window.location.hash) {
            history.replaceState(null, null, window.location.pathname + window.location.search);
        }
    </script>

    <section
        class="relative flex min-h-screen items-center bg-cover bg-center bg-no-repeat"
        style="background-image: url('{{ Vite::asset('resources/images/BG 1.png') }}');"
    >
        <div class="container mx-auto flex flex-col justify-center px-6 sm:px-12 lg:px-16">
            <div class="w-full max-w-4xl text-left lg:w-3/4">
                <h1 class="hero-title mb-6 max-w-4xl text-4xl leading-tight font-bold tracking-normal text-white uppercase sm:text-6xl lg:text-7xl">
                    {{ __('forms.first_mis_without_subscription') }}
                </h1>
                <p class="hero-subtitle mb-10 text-xl leading-snug font-bold tracking-normal text-white uppercase sm:text-3xl lg:text-4xl">
                    {{ __('forms.why_pay_monthly') }}
                </p>
                <a
                    href="javascript:void(0)"
                    onclick="document.getElementById('consultation-form')?.scrollIntoView({ behavior: 'smooth' })"
                    class="hero-register-btn inline-flex h-12 w-64 cursor-pointer items-center justify-center rounded-full border-2 border-white bg-transparent text-sm font-medium tracking-wider text-white uppercase transition-all duration-300 hover:border-white hover:bg-white hover:text-[#104475] focus:bg-white focus:text-[#104475] active:bg-white active:text-[#104475] sm:text-base"
                >
                    {{ __('forms.register_institution') }}
                </a>
            </div>
        </div>
    </section>

    <section
        class="relative flex min-h-screen items-center bg-cover bg-no-repeat"
        style="background-image: url('{{ Vite::asset('resources/images/BG-2.jpg') }}'); background-position: right top;"
    >
        <div
            class="relative z-10 container mx-auto flex flex-col justify-center px-6 sm:px-12 lg:px-16"
            style="padding-top: 80px; padding-bottom: 140px"
        >
            <div class="w-full text-left lg:w-1/2">
                <h2
                    class="font-bold text-[#104475] uppercase"
                    style="
                        color: #104475;
                        font-family: 'e-Ukraine', 'Noto Sans', sans-serif;
                        font-size: clamp(2rem, 8vw, 3rem);
                        font-weight: 700;
                        line-height: 120%;
                        letter-spacing: 0;
                        max-width: 625px;
                        margin-bottom: 32px;
                    "
                >
                    {{ __('forms.own_medical') }}<br />
                    {{ __('forms.informational') }}<br />
                    {{ __('forms.system') }}
                </h2>
                <p
                    class="font-bold text-[#104475] uppercase"
                    style="
                        color: #104475;
                        font-family: 'e-Ukraine', 'Noto Sans', sans-serif;
                        font-size: 38px;
                        font-weight: 700;
                        line-height: 120%;
                        letter-spacing: 0;
                        margin-bottom: 48px;
                    "
                >
                    {{ __('forms.for_your_institution') }}
                </p>

                <style>
                    @media (max-width: 1023px) {
                        .mobile-pill {
                            background-color: rgba(232, 236, 246, 0.95); /* #E8ECF6 */
                            padding: 16px;
                            border-radius: 24px;
                            box-shadow:
                                0 4px 6px -1px rgba(0, 0, 0, 0.1),
                                0 2px 4px -1px rgba(0, 0, 0, 0.06);
                        }
                    }
                </style>
                <ul style="display: flex; flex-direction: column; gap: 24px; width: 100%" class="lg:gap-12">
                    <li class="mobile-pill flex items-center gap-5">
                        <div
                            class="flex shrink-0 items-center justify-center rounded-full bg-[#104475] text-white"
                            style="width: 64px; height: 64px; background-color: #104475"
                        >
                            @icon('carbon_security', 'w-7 h-7 text-white')
                        </div>
                        <span
                            class="font-semibold text-[#104475]"
                            style="
                                font-size: 20px;
                                line-height: 120%;
                                font-weight: 600;
                                color: #104475;
                                letter-spacing: 0;
                            "
                        >
                            {{ __('forms.full_control_and') }}<br />
                            {{ __('forms.data_security') }}
                        </span>
                    </li>
                    <li class="mobile-pill flex items-center gap-5">
                        <div
                            class="flex shrink-0 items-center justify-center rounded-full bg-[#104475] text-white"
                            style="width: 64px; height: 64px; background-color: #104475"
                        >
                            @icon('streamline_subscription-cashflow', 'w-7 h-7 text-white')
                        </div>
                        <span
                            class="font-semibold text-[#104475]"
                            style="
                                font-size: 20px;
                                line-height: 120%;
                                font-weight: 600;
                                color: #104475;
                                letter-spacing: 0;
                            "
                        >
                            {{ __('forms.no_monthly') }}<br />
                            {{ __('forms.payments_and_subscriptions') }}
                        </span>
                    </li>
                    <li class="mobile-pill flex items-center gap-5">
                        <div
                            class="flex shrink-0 items-center justify-center rounded-full bg-[#104475] text-white"
                            style="width: 64px; height: 64px; background-color: #104475"
                        >
                            @icon('tdesign_system-2', 'w-7 h-7 text-white')
                        </div>
                        <span
                            class="font-semibold text-[#104475]"
                            style="
                                font-size: 20px;
                                line-height: 120%;
                                font-weight: 600;
                                color: #104475;
                                letter-spacing: 0;
                            "
                        >
                            {{ __('forms.independence_from') }}<br />
                            {{ __('forms.mis_providers') }}
                        </span>
                    </li>
                    <li class="mobile-pill flex items-center gap-5">
                        <div
                            class="flex shrink-0 items-center justify-center rounded-full bg-[#104475] text-white"
                            style="width: 64px; height: 64px; background-color: #104475"
                        >
                            @icon('bx_customize', 'w-7 h-7 text-white')
                        </div>
                        <span
                            class="font-semibold text-[#104475]"
                            style="
                                font-size: 20px;
                                line-height: 120%;
                                font-weight: 600;
                                color: #104475;
                                letter-spacing: 0;
                            "
                        >
                            {{ __('forms.system_customization') }}<br />
                            {{ __('forms.for_institution_needs') }}
                        </span>
                    </li>
                </ul>
            </div>
        </div>
    </section>

    <section
        id="offers"
        class="flex items-center bg-cover bg-no-repeat pt-20 pr-5 pb-20 pl-5 sm:pt-30 sm:pb-30"
        style="background-image: linear-gradient(rgba(240, 247, 249, 0.8), rgba(240, 247, 249, 0.8)), url('{{ Vite::asset('resources/images/BG-4.jpg') }}'); background-position: center top;"
    >
        <div class="container mx-auto flex flex-row flex-wrap items-start justify-between gap-8">
            <div class="flex min-w-0 flex-col" style="flex: 1 1 559px; max-width: 559px">
                <h2
                    class="mb-4 text-left font-bold text-[#104475] uppercase"
                    style="
                        color: #104475;
                        font-family: 'e-Ukraine', 'Noto Sans', sans-serif;
                        font-size: clamp(32px, 4vw, 48px);
                        font-weight: 700;
                        line-height: 120%;
                        letter-spacing: 0;
                    "
                >
                    {{ __('forms.stop') }}<br />
                    {{ __('forms.overpaying') }}
                </h2>
                <div
                    class="mb-10 bg-[#104475]"
                    style="width: 483px; max-width: 100%; height: 4px; background-color: #104475"
                ></div>

                <h2
                    class="mt-10 mb-6 text-left font-bold text-[#104475] uppercase"
                    style="
                        color: #104475;
                        font-family: 'e-Ukraine', 'Noto Sans', sans-serif;
                        font-size: clamp(32px, 4vw, 48px);
                        font-weight: 700;
                        line-height: 120%;
                        letter-spacing: 0;
                    "
                >
                    {{ __('forms.other_mis') }}
                </h2>

                <div class="mb-10 w-full overflow-hidden rounded-xl bg-white shadow-sm" style="min-height: 272px">
                    <table class="pricing-table w-full text-left">
                        <thead class="uppercase">
                            <tr>
                                <th scope="col">{{ __('forms.number_of_medical_workers') }}</th>
                                <th scope="col">{{ __('forms.cost_per_month') }}</th>
                                <th scope="col">{{ __('forms.cost_per_year') }}</th>
                            </tr>
                        </thead>
                        <tbody class="text-[14px] font-medium">
                            <tr>
                                <td>30</td>
                                <td>18000</td>
                                <td>216000</td>
                            </tr>
                            <tr>
                                <td>50</td>
                                <td>30000</td>
                                <td>360000</td>
                            </tr>
                            <tr>
                                <td>100</td>
                                <td>60000</td>
                                <td>720000</td>
                            </tr>
                            <tr>
                                <td>200</td>
                                <td>120000</td>
                                <td>1440000</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div
                style="
                    flex: 0 0 420px;
                    max-width: 100%;
                    display: flex;
                    flex-direction: column;
                    justify-content: flex-start;
                    padding-top: 0;
                "
            >
                <div class="mb-12 flex flex-col items-start" style="width: 361px; max-width: 100%; margin-bottom: 48px">
                    <img
                        src="{{ Vite::asset('resources/images/nation_health_logo.png') }}"
                        alt="{{ __('general.site_title') }}"
                        class="object-contain"
                        style="width: 361px; max-width: 100%"
                    />
                </div>

                <div style="display: flex; flex-direction: column; gap: 48px; width: 100%">
                    <div class="flex items-start gap-6">
                        <div
                            class="flex shrink-0 items-center justify-center rounded-full bg-[#104475] text-white"
                            style="width: 64px; height: 64px; background-color: #104475"
                        >
                            <span
                                class="text-2xl leading-none font-bold text-white"
                                style="color: #ffffff; font-size: 28px; font-weight: 700; line-height: 1"
                            >1</span>
                        </div>
                        <span
                            class="pt-1.5 font-medium text-[#104475]"
                            style="
                                color: #104475;
                                font-size: 20px;
                                line-height: 120%;
                                font-weight: 500;
                                font-family: 'e-Ukraine', 'Noto Sans', sans-serif;
                                max-width: 337px;
                            "
                        >
                            {{ __('forms.system_installation_on_server') }}
                        </span>
                    </div>

                    <div class="flex items-start gap-6">
                        <div
                            class="flex shrink-0 items-center justify-center rounded-full bg-[#104475] text-white"
                            style="width: 64px; height: 64px; background-color: #104475"
                        >
                            <span
                                class="text-2xl leading-none font-bold text-white"
                                style="color: #ffffff; font-size: 28px; font-weight: 700; line-height: 1"
                            >2</span>
                        </div>
                        <span
                            class="pt-1.5 font-medium text-[#104475]"
                            style="
                                color: #104475;
                                font-size: 20px;
                                line-height: 120%;
                                font-weight: 500;
                                font-family: 'e-Ukraine', 'Noto Sans', sans-serif;
                                max-width: 337px;
                            "
                        >
                            {{ __('forms.certification_and_ehealth_connection') }}
                        </span>
                    </div>

                    <div class="flex items-start gap-6">
                        <div
                            class="flex shrink-0 items-center justify-center rounded-full bg-[#104475] text-white"
                            style="width: 64px; height: 64px; background-color: #104475"
                        >
                            @icon('pajamas-repeat', 'w-8 h-8 text-white')
                        </div>
                        <div
                            class="flex flex-col pt-1.5 font-medium text-[#104475]"
                            style="
                                color: #104475;
                                font-size: 20px;
                                line-height: 120%;
                                font-weight: 500;
                                font-family: 'e-Ukraine', 'Noto Sans', sans-serif;
                                max-width: 337px;
                            "
                        >
                            <span> {{ __('forms.server_technical_support_and_updates') }} </span>
                            <span class="mt-1.5 font-medium text-[#104475]" style="font-size: 20px">
                                {{ __('forms.approx_up_to_120000_uah_year') }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section id="services" class="bg-white pt-20 pr-5 pb-20 pl-5 sm:pt-30 sm:pb-30">
        <div class="container mx-auto">
            <h2
                class="mb-10 text-left font-bold text-[#104475] uppercase"
                style="color: #104475; font-size: clamp(32px, 4vw, 48px); line-height: 120%; letter-spacing: 0"
            >
                {{ __('forms.nation_health_mis_advantages') }}
            </h2>

            <div class="grid grid-cols-1 gap-4 gap-y-10 sm:grid-cols-1 md:grid-cols-2 md:gap-y-4 lg:grid-cols-4">
                <div class="shadow-card flex h-57.5 flex-col justify-start rounded-lg bg-white p-6 transition-all hover:shadow-lg">
                    <div class="mb-4 text-[#104475]" style="color: #104475">
                        @icon('code', 'w-10 h-10')
                    </div>

                    <h3 class="mb-2 text-[20px] leading-[125%] font-bold text-[#104475]" style="color: #104475">
                        {{ __('forms.open_source_code') }}
                    </h3>
                    <p class="text-sm leading-relaxed font-normal text-[#64748B]">
                        {{ __('forms.open_source_description') }}
                    </p>
                </div>

                <div class="shadow-card flex h-57.5 flex-col justify-start rounded-lg bg-white p-6 transition-all hover:shadow-lg">
                    <div class="mb-4 text-[#104475]" style="color: #104475">
                        @icon('cloud', 'w-10 h-10')
                    </div>

                    <h3 class="mb-2 text-[20px] leading-[125%] font-bold text-[#104475]" style="color: #104475">
                        {{ __('forms.cloud_technologies') }}
                    </h3>
                    <p class="text-sm leading-relaxed font-normal text-[#64748B]">
                        {{ __('forms.cloud_technologies_description') }}
                    </p>
                </div>

                <div class="shadow-card flex h-57.5 flex-col justify-start rounded-lg bg-white p-6 transition-all hover:shadow-lg">
                    <div class="mb-4 text-[#104475]" style="color: #104475">
                        @icon('codesandbox', 'w-10 h-10')
                    </div>

                    <h3 class="mb-2 text-[20px] leading-[125%] font-bold text-[#104475]" style="color: #104475">
                        {{ __('forms.ehealth_integration') }}
                    </h3>
                    <p class="text-sm leading-relaxed font-normal text-[#64748B]">
                        {{ __('forms.ehealth_integration_description') }}
                    </p>
                </div>

                <div class="shadow-card flex h-57.5 flex-col justify-start rounded-lg bg-white p-6 transition-all hover:shadow-lg">
                    <div class="mb-4 text-[#104475]" style="color: #104475">
                        @icon('grid', 'w-10 h-10')
                    </div>

                    <h3 class="mb-2 text-[20px] leading-[125%] font-bold text-[#104475]" style="color: #104475">
                        {{ __('forms.intuitive_interface') }}
                    </h3>
                    <p class="text-sm leading-relaxed font-normal text-[#64748B]">
                        {{ __('forms.intuitive_interface_description') }}
                    </p>
                </div>

                <div class="shadow-card flex h-57.5 flex-col justify-start rounded-lg bg-white p-6 transition-all hover:shadow-lg">
                    <div class="mb-4 text-[#104475]" style="color: #104475">
                        @icon('message-circle', 'w-10 h-10')
                    </div>

                    <h3 class="mb-2 text-[20px] leading-[125%] font-bold text-[#104475]" style="color: #104475">
                        {{ __('forms.human_support_service') }}
                    </h3>
                    <p class="text-sm leading-relaxed font-normal text-[#64748B]">
                        {{ __('forms.human_support_service_description') }}
                    </p>
                </div>

                <div class="shadow-card flex h-57.5 flex-col justify-start rounded-lg bg-white p-6 transition-all hover:shadow-lg">
                    <div class="mb-4 text-[#104475]" style="color: #104475">
                        @icon('server', 'w-10 h-10')
                    </div>

                    <h3 class="mb-2 text-[20px] leading-[125%] font-bold text-[#104475]" style="color: #104475">
                        {{ __('forms.mis_on_your_server') }}
                    </h3>
                    <p class="text-sm leading-relaxed font-normal text-[#64748B]">
                        {{ __('forms.system_installation_on_server') }}
                    </p>
                </div>

                <div class="shadow-card flex h-57.5 flex-col justify-start rounded-lg bg-white p-6 transition-all hover:shadow-lg">
                    <div class="mb-4 text-[#104475]" style="color: #104475">
                        @icon('cpu', 'w-10 h-10')
                    </div>

                    <h3 class="mb-2 text-[20px] leading-[125%] font-bold text-[#104475]" style="color: #104475">
                        {{ __('forms.use_of_ai') }}
                    </h3>
                    <p class="text-sm leading-relaxed font-normal text-[#64748B]">
                        {{ __('forms.use_of_ai_description') }}
                    </p>
                </div>

                <div class="shadow-card flex h-57.5 flex-col justify-start rounded-lg bg-white p-6 transition-all hover:shadow-lg">
                    <div class="mb-4 text-[#104475]" style="color: #104475">
                        @icon('shield', 'w-10 h-10')
                    </div>

                    <h3 class="mb-2 text-[20px] leading-[125%] font-bold text-[#104475]" style="color: #104475">
                        {{ __('forms.security_and_transparency') }}
                    </h3>
                    <p class="text-sm leading-relaxed font-normal text-[#64748B]">
                        {{ __('forms.security_and_transparency_description') }}
                    </p>
                </div>
            </div>
        </div>
    </section>

    <section
        id="custom-development"
        class="relative flex items-center bg-cover bg-no-repeat pt-20 pr-5 pb-20 pl-5 sm:pt-30 sm:pb-30"
        style="background-image: url('{{ Vite::asset('resources/images/BG-6-clean.jpg') }}'); background-position: center center;"
    >
        <div class="container mx-auto">
            <h2
                class="text-left font-bold text-white uppercase"
                style="
                    color: #ffffff;
                    font-family: 'e-Ukraine', 'Noto Sans', sans-serif;
                    font-size: clamp(2rem, 8vw, 3rem);
                    font-weight: 700;
                    line-height: 120%;
                    letter-spacing: 0;
                    margin-bottom: 64px;
                "
            >
                {{ __('forms.custom_development') }}
            </h2>

            <div
                class="relative grid grid-cols-1 lg:grid-cols-3"
                style="column-gap: 48px; row-gap: 32px; align-items: start"
            >
                @php
                    $offers = [
                        [
                            'image' => '4.png',
                            'imageAlt' => 'forms.mis_integration_alt',
                            'question' => 'forms.offer_1_question',
                            'answer' => 'forms.offer_1_answer',
                        ],
                        [
                            'image' => '2.png',
                            'imageAlt' => 'forms.acquiring_and_fiscalization_alt',
                            'question' => 'forms.offer_2_question',
                            'answer' => 'forms.offer_2_answer',
                        ],
                        [
                            'image' => '3.png',
                            'imageAlt' => 'forms.analytical_reports_alt',
                            'question' => 'forms.offer_3_question',
                            'answer' => 'forms.offer_3_answer',
                        ],
                    ];
                @endphp

                <style>
                    @media (min-width: 1024px) {
                        .custom-dev-col-1 {
                            grid-column: 1;
                        }
                        .custom-dev-col-2 {
                            grid-column: 2;
                        }
                        .custom-dev-col-3 {
                            grid-column: 3;
                        }
                        .custom-dev-row-1 {
                            grid-row: 1;
                        }
                        .custom-dev-row-2 {
                            grid-row: 2;
                        }
                        .custom-dev-row-3 {
                            grid-row: 3;
                        }
                    }
                </style>

                @foreach ($offers as $i => $offer)
                    <div class="flex justify-center lg:justify-start custom-dev-col-{{ $i + 1 }} custom-dev-row-1">
                        <div
                            class="w-full overflow-hidden"
                            style="max-width: 385px; height: 125px; border-radius: 20px; border: 1px solid #ffffff"
                        >
                            <img
                                src="{{ Vite::asset('resources/images/' . $offer['image']) }}"
                                alt="{{ __($offer['imageAlt']) }}"
                                class="h-full w-full object-cover"
                            />
                        </div>
                    </div>

                    <div class="flex items-start justify-center lg:justify-start gap-3 custom-dev-col-{{ $i + 1 }} custom-dev-row-2">
                        <img
                            src="{{ Vite::asset('resources/images/502.png') }}"
                            alt="{{ __('forms.director_of_medical_institution') }}"
                            class="shrink-0 rounded-full object-cover"
                            style="width: 81px; height: 81px"
                        />
                        <div
                            class="w-full bg-white p-4 text-black shadow-md"
                            style="max-width: 292px; border-radius: 0 20px 20px 20px"
                        >
                            <div class="mb-1 flex items-center gap-2">
                                <span class="text-[13px] font-bold text-gray-900">{{ __('forms.director_of_medical_institution') }}</span>
                                <span class="text-xs font-normal text-gray-400">11:46</span>
                            </div>
                            <p class="text-[13px] leading-snug font-normal text-gray-800">
                                {!! __($offer['question']) !!}
                            </p>
                        </div>
                    </div>

                    <div class="flex items-end justify-center lg:justify-start gap-3 custom-dev-col-{{ $i + 1 }} custom-dev-row-3">
                        <div
                            class="w-full bg-white p-4 text-black shadow-md"
                            style="max-width: 292px; border-radius: 20px 0 20px 20px"
                        >
                            <div class="mb-1 flex items-center gap-2">
                                <span class="text-[13px] font-bold text-[#104475]" style="color: #104475"
                                    >МІС Nation Health</span>
                                <span class="text-xs font-normal text-gray-400">11:48</span>
                            </div>
                            <p class="text-[13px] leading-snug font-normal text-gray-800">{{ __($offer['answer']) }}</p>
                        </div>
                        <img
                            src="{{ Vite::asset('resources/images/logo-152x152.png') }}"
                            alt="МІС Nation Health"
                            class="shrink-0 rounded-full bg-white object-contain p-3 shadow-md"
                            style="width: 81px; height: 81px"
                        />
                    </div>
                @endforeach

                <div
                    class="hidden lg:block"
                    style="
                        position: absolute;
                        left: 33.33%;
                        top: 0;
                        bottom: 0;
                        width: 2px;
                        background-color: #ffffff;
                        z-index: 10;
                    "
                ></div>
                <div
                    class="hidden lg:block"
                    style="
                        position: absolute;
                        left: 66.66%;
                        top: 0;
                        bottom: 0;
                        width: 2px;
                        background-color: #ffffff;
                        z-index: 10;
                    "
                ></div>
            </div>
        </div>
    </section>

    <section
        class="flex items-center bg-cover bg-no-repeat pt-20 pr-5 pb-20 pl-5 sm:pt-30 sm:pb-30"
        style="background-image: linear-gradient(rgba(240, 247, 249, 0.8), rgba(240, 247, 249, 0.8)), url('{{ Vite::asset('resources/images/BG-4.jpg') }}'); background-position: center top;"
    >
        <div id="consultation-form" class="container mx-auto flex flex-row flex-wrap items-start justify-between gap-8">
            <div
                style="
                    flex: 1 1 500px;
                    max-width: 600px;
                    display: flex;
                    flex-direction: column;
                    justify-content: flex-start;
                "
            >
                <h2
                    class="font-bold text-[#104475] uppercase"
                    style="
                        color: #104475;
                        font-family: inherit;
                        font-size: 48px;
                        line-height: 120%;
                        letter-spacing: 0;
                        margin: 0 0 16px 0;
                    "
                >
                    {{ __('forms.contact_us') }}
                </h2>
                <p
                    style="
                        font-family: inherit;
                        font-size: 20px;
                        line-height: 150%;
                        letter-spacing: 0;
                        color: #6b7280;
                        font-weight: 400;
                        margin: 0;
                    "
                >
                    {{ __('forms.fill_form_contact_prompt') }}
                </p>
            </div>

            <div
                style="
                    flex: 0 0 448px;
                    width: 448px;
                    max-width: 100%;
                    background: #ffffff;
                    border-radius: 8px;
                    padding: 32px;
                    box-shadow:
                        0 4px 6px 0 rgba(0, 0, 0, 0.05),
                        0 10px 15px -3px rgba(0, 0, 0, 0.1);
                    display: flex;
                    flex-direction: column;
                    justify-content: center;
                "
            >
                <form
                    id="contact-form"
                    method="POST"
                    action="{{ route('send.email') }}"
                    data-error-message="{{ __('forms.contact_form_send_failed') }}"
                >
                    @csrf
                    <div style="margin-bottom: 16px">
                        <label
                            for="contact-phone"
                            style="
                                font-family: inherit;
                                display: block;
                                margin-bottom: 6px;
                                font-size: 13px;
                                font-weight: 600;
                                color: #374151;
                            "
                        >
                            {{ __('forms.your_phone_number') }}
                        </label>
                        <input
                            id="contact-phone"
                            type="tel"
                            name="phone"
                            placeholder="+380"
                            pattern="\+380[0-9]{9}"
                            autocomplete="tel"
                            required
                            style="
                                font-family: inherit;
                                width: 100%;
                                border: 1px solid #e2e8f0;
                                border-radius: 8px;
                                padding: 10px 16px;
                                font-size: 14px;
                                color: #374151;
                                background: #f8fafc;
                                outline: none;
                                box-sizing: border-box;
                            "
                            title="{{ __('forms.enter_valid_phone_hint') }}"
                        />
                    </div>
                    <div style="margin-bottom: 24px">
                        <label
                            for="contact-email"
                            style="
                                font-family: inherit;
                                display: block;
                                margin-bottom: 6px;
                                font-size: 13px;
                                font-weight: 600;
                                color: #374151;
                            "
                        >
                            {{ __('forms.your_email') }}
                        </label>
                        <input
                            id="contact-email"
                            type="email"
                            name="email"
                            placeholder="test@gmail.com"
                            autocomplete="email"
                            maxlength="255"
                            required
                            style="
                                font-family: inherit;
                                width: 100%;
                                border: 1px solid #e2e8f0;
                                border-radius: 8px;
                                padding: 10px 16px;
                                font-size: 14px;
                                color: #374151;
                                background: #f8fafc;
                                outline: none;
                                box-sizing: border-box;
                            "
                        />
                    </div>
                    <button
                        type="submit"
                        class="bg-[#104475] text-white hover:bg-blue-700"
                        style="
                            font-family: inherit;
                            width: 100%;
                            background: #104475;
                            color: #fff;
                            font-size: 15px;
                            font-weight: 600;
                            padding: 12px 0;
                            border: none;
                            border-radius: 8px;
                            cursor: pointer;
                            transition: opacity 0.2s;
                        "
                        onmouseover="this.style.opacity = '0.9'"
                        onmouseout="this.style.opacity = '1'"
                    >
                        {{ __('forms.send') }}
                    </button>
                    
                    <p
                        id="contact-form-error"
                        class="mt-3 hidden text-sm text-danger"
                        role="alert"
                    ></p>
                </form>
            </div>
        </div>
    </section>
@endsection

@push('modals')
    <div
        id="successModal"
        class="bg-opacity-75 fixed inset-0 z-50 mr-3 ml-3 flex hidden items-center justify-center bg-gray-500"
    >
        <div class="shadow-card w-full max-w-lg transform overflow-hidden rounded-lg border-black bg-white p-6 transition-all hover:shadow-lg">
            <div class="text-center">
                <h3 class="text-lg font-medium text-gray-900">{{ __('forms.message_sent_successfully') }}</h3>
                <div class="mt-2">
                    <p class="text-sm text-gray-500">{{ __('forms.thank_you_contact_message') }}</p>
                </div>
            </div>
            <div class="mt-4">
                <button
                    id="closeModal"
                    type="button"
                    class="inline-flex w-full justify-center rounded-md border border-transparent bg-[#104475] px-4 py-2 text-base font-medium text-white shadow-sm hover:bg-blue-700 hover:shadow-lg focus:ring-2 focus:ring-[#104475] focus:ring-offset-2 focus:outline-none sm:text-sm"
                    style="background-color: #104475"
                >
                    {{ __('forms.close') }}
                </button>
            </div>
        </div>
    </div>
@endpush

@push('scripts')
    @vite(['resources/css/home.css', 'resources/js/home.js'])
@endpush
