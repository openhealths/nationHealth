<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Codes of the eHealth/resources dictionary: the kind of resource a reference points to.
 */
enum ResourceType: string
{
    case EMPLOYEE = 'employee';
    case LEGAL_ENTITY = 'legal_entity';

    /**
     * Patient (person) a medical record is about.
     */
    case PATIENT = 'patient';

    /**
     * Encounter a medical record is based on.
     */
    case ENCOUNTER = 'encounter';

    /**
     * Episode of care, attached to a care plan as supporting info.
     */
    case EPISODE_OF_CARE = 'episode_of_care';

    /**
     * Procedure, attached to a care plan as a supporting medical record.
     */
    case PROCEDURE = 'procedure';

    /**
     * Diagnostic report, attached to a care plan as a supporting medical record.
     */
    case DIAGNOSTIC_REPORT = 'diagnostic_report';
}
