<?php

declare(strict_types=1);

namespace App\Dto\Employee;

use App\Dto\EhealthMapping;
use App\Enums\Status;
use App\Livewire\Employee\Forms\EmployeeDeactivationForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Employee deactivation payload in the format expected by the eHealth API: the status and the end date.
 * Properties without #[Map] are taken from the form property with the same name.
 */
#[Map(source: EmployeeDeactivationForm::class)]
class EhealthDeactivate
{
    use EhealthMapping;

    public string $status;

    #[Map(source: 'endDate', transform: [self::class, 'endDate'])]
    public ?string $endDate = null;

    /**
     * End date in the Y-m-d format for STOPPED. ENTERED_IN_ERROR is sent without an end date.
     *
     * @param  string  $endDate
     * @param  EmployeeDeactivationForm  $form
     * @return string|null
     */
    public static function endDate(string $endDate, EmployeeDeactivationForm $form): ?string
    {
        return $form->status === Status::STOPPED->value ? toIsoDate($endDate) : null;
    }
}
