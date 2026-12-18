<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Employee Roles Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines are for various messages related to employee roles,
    | e.g., employee roles search, employee roles-related API request messages, etc.,
    |
    */

    'label' => 'Ролі',
    'details' => 'Деталі ролі',
    'new' => 'Нова роль',
    'search_by_employee' => 'Пошук за ПІБ працівника',
    'employee_full_name' => 'ПІБ працівника',
    'speciality_type' => 'Вид послуги',
    'start_date' => 'Дата початку дії',
    'end_date' => 'Дата деактивації',
    'status' => 'Статус ролі',
    'employeeId' => 'Працівник, що виконує роль',
    'healthcareServiceId' => 'Вид медичної послуги',
    'deactivate' => 'Деактивація ролі',
    'deactivate_warning' => "Увага! Деактивація ролі в електронній системі охорони здоров'я є незворотною дією.",
    'start_datetime' => 'Дата та час початку дії',
    'end_datetime' => 'Дата та час деактивації',
    'inserted_at' => 'Дата та час створення',
    'inserted_by' => 'Ким створено',
    'updated_at' => 'Дата та час оновлення',
    'updated_by' => 'Ким оновлено',
    'view_employee' => 'Переглянути працівника',
    'view_healthcare_service' => 'Переглянути медичну послугу',

    'success' => [
        'created' => 'Роль успішно додано.',
        'deactivated' => 'Роль успішно деактивовано.',
        'synced' => 'Роль успішно синхронізовано.',
    ],

    'policy' => [
        'create' => 'У вас немає дозволу на додавання ролі працівнику',
        'deactivate' => 'У вас немає дозволу на деактивування ролі',
        'sync' => 'У вас немає дозволу на синхронізацію ролей працівників',
    ],

    'errors' => [
        'sync_failed' => 'Виникла помилка. Оновіть список працівників і послуги та спробуйте ще раз',
        'search_failed' => 'Не вдалося отримати ролі з ЕСОЗ. Спробуйте ще раз',
    ],

    'api_errors' => [
        'of_another_legal_entity' => 'Не вдалося перевірити, що роль працівника належить тій самій юридичній особі, що й користувач',
        'not_found' => 'Роль працівника не знайдено в системі',
        'status_cannot_be_deactivated' => 'Роль працівника з таким статусом неможливо деактивувати',
    ],
];
