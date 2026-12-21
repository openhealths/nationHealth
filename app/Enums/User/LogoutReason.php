<?php

declare(strict_types=1);

namespace App\Enums\User;

enum LogoutReason: string
{
    case SESSION_EXPIRED = 'session_expired';
    case SESSION_TERMINATED = 'session_terminated';
    case SESSION_REFRESH_FAILED = 'session_refresh_failed';
    case INVALID_SESSION = 'invalid_session';
    case INVALID_ACCESS_TOKEN = 'invalid_access_token';
    case OWNER_REPLACED = 'owner_replaced';
    case LEGAL_ENTITY_CREATED = 'legal_entity_created';
    case EMPLOYEE_DISMISSED = 'employee_dismissed';

    /**
     * Translate the reason in the language of the current request.
     *
     * @return string
     */
    public function message(): string
    {
        return match ($this) {
            self::SESSION_EXPIRED => __('auth.session_expired'),
            self::SESSION_TERMINATED => __('auth.session_terminated'),
            self::SESSION_REFRESH_FAILED => __('auth.session_refresh_failed'),
            self::INVALID_SESSION => __('auth.login.error.legal_entity.invalid_session'),
            self::INVALID_ACCESS_TOKEN => __('errors.ehealth.messages.invalid_access_token'),
            self::OWNER_REPLACED => __('forms.replace_successful'),
            self::LEGAL_ENTITY_CREATED => __('forms.le_create_successfully'),
            self::EMPLOYEE_DISMISSED => __('employees.dismissalSuccess'),
        };
    }

    /**
     * @return 'success'|'error'
     */
    public function type(): string
    {
        return match ($this) {
            self::OWNER_REPLACED, self::LEGAL_ENTITY_CREATED, self::EMPLOYEE_DISMISSED => 'success',
            default => 'error',
        };
    }
}
