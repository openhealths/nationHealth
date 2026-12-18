<?php

declare(strict_types=1);

namespace App\Dto\Equipment;

use App\Dto\EhealthMapping;
use App\Enums\Equipment\Status;
use App\Livewire\Equipment\EquipmentIndex;
use App\Livewire\Equipment\EquipmentView;
use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(source: EquipmentIndex::class)]
#[Map(source: EquipmentView::class)]
class EhealthChangeStatus
{
    use EhealthMapping;

    public string $status;

    #[Map(if: [self::class, 'isEnteredInError'])]
    public ?string $errorReason = null;

    /**
     * Whether the new status is entered in error, the only one sent with a reason. The reason field is hidden for other
     * statuses, so a reason picked before the status was switched is left out.
     *
     * @param  mixed  $value
     * @param  object  $source
     * @return bool
     */
    public static function isEnteredInError(mixed $value, object $source): bool
    {
        return $source->status === Status::ENTERED_IN_ERROR->value;
    }
}
