<?php

declare(strict_types=1);

return [
    'label' => 'Довідники',

    'party_verification_statuses' => [
        'VERIFIED' => 'Верифіковано',
        'NOT_VERIFIED' => 'Не верифіковано',
        'VERIFICATION_NEEDED' => 'Потребує верифікації',
        'VERIFICATION_NOT_NEEDED' => 'Не потребує верифікації',
    ],

    // Common translations for all program types
    'program_label' => 'Програма',
    'search_title' => 'Пошук програм',
    'mr_blank_type' => 'Тип рецептурного бланка',

    'program_diagnoses' => [
        'title' => 'Дозволені діагнози',
        'unrestricted' => 'без обмежень',
        'show' => 'Показати',
        'hide' => 'Сховати',
        'search_placeholder' => 'Пошук за кодом або назвою',
        'limit_notice' => 'Показано :shown із :total. Уточніть пошук.',
        'load_failed' => 'Не вдалося завантажити перелік діагнозів.',
    ],

    // Headings of the code lists, by the code system
    'code_systems' => [
        'eHealth/ICD10_AM/condition_codes' => 'Стани та діагнози за МКХ-10-АМ',
        'eHealth/ICPC2/condition_codes' => 'Стани та діагнози за ICPC-2',
        'eHealth/ICPC2/reasons' => 'Причини звернення за ICPC-2',
    ],

    'medication_programs' => [
        'title' => 'Програми - Медикаменти',
        'prescription_medication' => 'Рецептурний лікарський засіб',

        // Program details block
        'funding_source' => 'Джерело фінансування',
        'care_plan_required' => "Обов'язковість використання плану лікування для EP",
        'employee_types_to_create_request' => 'Типи користувачів, яким дозволено виписувати EP',
        'speciality_types_request_allowed' => 'Перелік спеціальностей користувачів, яким дозволено виписувати EP за програмою',
        'speciality_types_care_plan_activity_allowed' => 'Перелік спеціальностей користувачів, яким дозволено створювати призначення ПЛ за програмою',
        'skip_treatment_period' => 'Можливість виписувати EP на такий самий МНН протягом курсу лікування',
        'request_max_period_day' => 'Максимальна тривалість курсу лікування на який може бути виписаний EP за програмою',
        'skip_request_employee_declaration_verify' => 'Можливість виписувати EP незалежно від наявності укладеної декларації з пацієнтом',
        'skip_request_legal_entity_declaration_verify' => 'Можливість виписувати EP незалежно від наявності укладеної декларації в закладі, де виписується EP',
        'multi_medication_dispense_allowed' => 'Можливість часткового погашення EP',
        'request_notification_disabled' => 'Сповіщення пацієнта при операціях з рецептом вимкнено',
        'patient_categories_allowed' => 'Категорії пацієнтів, яким дозволено створення призначення ПЛ',
    ],

    'service_programs' => [
        'title' => 'Програми - Послуги',

        // Program details block
        'care_plan_required' => "Обов'язковість використання плану лікування для ЕН",
    ],

    'drug_list' => [
        'title' => 'Лікарські засоби',
        'search' => 'Пошук ліків',

        // Additional filters
        'name' => 'Назва ЛЗ',
        'inn_name' => 'Міжнародна непатентована назва ЛЗ',
        'innm_dosage_form' => 'форма виписку ЛЗ',
        'medication_code_atc' => 'Код анатоміко-терапевтично-хімічної класифікації',
        'atc_code_in_cyrillic' => ':code (кирилиця)',
        'dosage_form' => 'Форма випуску ЛЗ',

        // Details panel
        'dosage_form_is_dosed' => 'Ознака дозованості',
        'ingredient' => [
            'label' => 'Складові',
            'name' => 'Назва складової',
            'is_primary' => 'Ознака пріоритетності складової',
            'dosage' => [
                'numerator_value' => 'Дозування складової',
                'numerator_unit' => 'Одиниця виміру дозування складової',
                'denumerator_value' => 'На яку кількість сутності визначене дозування складової',
                'denumerator_unit' => 'Одиниця виміру кількості сутності складової',
            ],
        ],
        'daily_dosage' => 'Підтримуюча добова доза ЛЗ до виписування',
        'max_daily_dosage' => 'Максимальна добова доза ЛЗ до виписування',
        'package' => [
            'label' => 'Пакування',
            'container_quantity' => "Кількість/об'єм ЛЗ в первинній упаковці",
            'container_quantity_unit' => "Одиниця виміру кількості/об'єму ЛЗ в первинній упаковці",
            'primary_packages_count' => 'Кількість первинних упаковок',
            'primary_package_unit' => 'Одиниця виміру первинної упаковки',
            'min_sale_quantity' => 'Мінімальна кількість ЛЗ до продажу',
            'package_quantity' => 'Кількість ЛЗ в упаковці',
            'max_request_quantity' => 'Максимальна кількість ЛЗ до виписування',
        ],
    ],

    'service_catalog' => [
        'search_pending' => 'Натисніть «Шукати» або Enter, щоб оновити список послуг за новим запитом.',
        'too_many_results' => 'Знайдено багато послуг, тому групи згорнуто. Уточніть пошук або розгорніть потрібну групу.',
        'title' => 'Каталог послуг',
        'search_services' => 'Пошук послуг',
        'service_category' => 'Категорія послуг',
        'service_active' => 'Послуга активна',
        'service_group_active' => 'Група послуг активна',
        'allowed_for_en' => 'Дозволяється використання у ЕН',
        'search_service' => 'Пошук послуги',
        'choose_from_catalog' => 'Обрати з довідника',

        'categories' => [
            'nervous_system' => 'Процедури на нервовій системі',
        ],
    ],

    'loinc_observation_dictionary' => 'Довідник спостережень LOINC',
    'icf_dictionary_condition_patient' => 'Довідник станів пацієнта МКФ',
    'custom_observation_dictionary' => 'Довідник додаткових показників Спостережень поза класифікацією LOINC',

    'condition_diagnose' => [
        'title' => 'Каталог груп станів/діагнозів',
        'search_title' => 'Пошук груп станів/діагнозів',
        'group_label' => 'Група діагнозів',
    ],

    'forbidden_group' => [
        'title' => 'Каталог чутливих груп',
        'search_title' => 'Пошук чутливих груп',
        'group_label' => 'Обмежувальна група',
        'services_list_title' => 'Список послуг',
    ],

    'medical_device' => [
        'title' => 'Програми - медичні вироби',
        'page_title' => 'Медичні вироби',
        'medical_guarantees' => 'Програма медичних гарантій',
        'other_program' => 'Інша програма',
        'search' => 'Пошук медичних виробів',
        'device_type' => 'Тип медичного виробу',
        'device_model_number' => 'Номер моделі медичного виробу',
        'prescription_medication_details' => 'Деталі програми',
        'table' => [
            'package' => 'Пакування',
            'program_participants' => 'Учасники програми',
        ],
        'participant_details' => [
            'period' => 'Період дії учасника програми',
            'max_daily_dose' => 'Максимальна добова кількість',
            'end_date_not_set' => 'Дату не визначено',
        ],
        'funding_source' => 'Джерело фінансування',
        'employee_types_to_create_request' => 'Категорії лікарів яким дозволено створювати е-запит',
        'speciality_types_request_allowed' => 'Перелік спеціальностей користувачів, яким дозволено створювати е-запит',
        'speciality_types_care_plan_activity_allowed' => 'Перелік спеціальностей користувачів, яким дозволено створювати призначення ПЛ',
        'skip_treatment_period' => 'Можливість створювати е-запит на такий самий медичний виріб протягом курсу лікування',
        'request_max_period_day' => 'Максимальна тривалість курсу лікування на який може бути виписаний е-запит за медичною програмою',
        'skip_request_employee_declaration_verify' => 'Можливість створювати е-запит незалежно від наявності укладеної декларації з пацієнтом',
        'skip_request_legal_entity_declaration_verify' => 'Можливість створювати е-запит незалежно від наявності укладеної декларації в закладі, де виписується EP',
    ],
];
