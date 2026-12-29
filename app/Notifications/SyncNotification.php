<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class SyncNotification extends Notification
{
    use DeliversInAppNotification;
    use Queueable;

    /** @var array Entity types mapping for sync operations with Ukrainian descriptions */
    protected const array SYNC_ENTITIES = [
        'legators' => 'Синхронізація залежних закладів',
        'legal_entity' => 'Синхронізація даних медичного закладу',
        'connection' => 'Синхронізація підключень СГуСОЗ',
        'connection_client' => 'Синхронізація даних клієнтських підключень СГуСОЗ',
        'employee' => 'Синхронізація працівників',
        'employee_request' => 'Синхронізація заявок',
        'employee_request_full' => 'Планова актуалізація заявок',
        'division' => 'Синхронізація місць надання послуг',
        'hcs' => 'Синхронізація послуг',
        'equipment' => 'Синхронізація обладнання',
        'employee_role' => 'Синхронізація ролей',
        'patient' => 'Синхронізація пацієнтів',
        'license' => 'Синхронізація ліцензій',
        'contract' => 'Синхронізація договорів',
        'contract_request' => 'Синхронізація заявок на договори',
        'declaration' => 'Синхронізація декларацій',
        'declaration_request' => 'Синхронізація заявок на декларації',
        'episode' => 'Синхронізація епізодів',
        'care_plan' => 'Синхронізація планів лікування',
        'encounter' => 'Синхронізація взаємодій',
        'clinical_impression' => 'Синхронізація клінічних оцінок',
        'immunization' => 'Синхронізація вакцинацій',
        'observation' => 'Синхронізація спостережень',
        'condition' => 'Синхронізація станів',
        'diagnostic_report' => 'Синхронізація діагностичних звітів',
        'procedure' => 'Синхронізація процедур',
        'device' => 'Синхронізація медичних виробів',
        'specimen' => 'Синхронізація зразків біоматеріалу',
        'detected_issue' => 'Синхронізація виявлених проблем медичних виробів',
        'device_association' => "Синхронізація зв'язків медичних виробів з пацієнтом",
        'device_dispense' => 'Синхронізація видач медичних виробів',
        'approval' => 'Синхронізація доступів до даних пацієнта'
    ];

    /** @var array Sync action statuses mapping with Ukrainian descriptions */
    protected const array SYNC_ACTIONS = [
        'started' => 'розпочата',
        'completed' => 'завершена',
        'failed' => 'не вдалася',
        'paused' => 'призупинена',
        'resumed' => 'відновлена'
    ];

    protected string $type;

    protected string $action;

    /**
     * TODO: implement enum
     * Create a new notification instance.
     *
     * @param  string|null  $type
     * @param  string  $action
     * @param  string|null  $reason  Translated explanation for the user.
     * @param  string|null  $syncEntity  Actual sync owner when the message uses a generic label.
     */
    public function __construct(
        ?string $type,
        string $action,
        protected ?string $reason = null,
        private ?string $syncEntity = null,
    ) {
        $this->type = $type ?? '';
        $this->action = $action;
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => $this->type,
            'action' => $this->action,
            'message' => $this->formatMessage(),
            'time' => now()->toDateTimeString(),
        ];
    }

    protected function supportsBroadcasting(): bool
    {
        if ($this->syncEntity === '') {
            return false;
        }

        return !in_array(rtrim($this->syncEntity ?? $this->type, '_'), ['care_plan', 'approval'], true);
    }

    /**
     * Format the notification message by combining entity type and action.
     *
     * This method creates a human-readable message in Ukrainian by looking up
     * the entity description and action status from the predefined constants.
     * Falls back to default values if the provided type or action is not found.
     *
     * @return string
     */
    protected function formatMessage(): string
    {
        $entity = data_get(self::SYNC_ENTITIES, rtrim($this->type, '_'), 'Синхронізація даних');
        $action = data_get(self::SYNC_ACTIONS, $this->action, '');

        return trim("{$entity} {$action}. {$this->reason}");
    }
}
