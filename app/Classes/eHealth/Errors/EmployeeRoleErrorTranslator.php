<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Errors;

/**
 * Translates the errors of the employee role resource.
 */
final class EmployeeRoleErrorTranslator extends BaseErrorTranslator
{
    /**
     * Messages of the employee role resource: original message => translation.
     *
     * @return array
     */
    protected function messages(): array
    {
        return [
            'Check that employee role belongs to the same legal entity as the user failed' => __('employee-roles.api_errors.of_another_legal_entity'),
            'Check that employee role with such ID belongs to to the same legal entity as the user failed' => __('employee-roles.api_errors.of_another_legal_entity'),
            'Check that employee role with such ID exists in the system (is_active = true) failed' => __('employee-roles.api_errors.not_found'),
            '{current_status} employee role cannot be DEACTIVATED' => __('employee-roles.api_errors.status_cannot_be_deactivated'),
        ];
    }
}
