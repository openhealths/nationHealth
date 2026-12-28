<?php

declare(strict_types=1);

namespace App\Models\MedicalEvents\Sql;

use App\Casts\UtcDateTimeCast;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompositionIntegration extends Model
{
    use HasCamelCasing;

    protected $fillable = [
        'component', 'type', 'integration_status', 'task_status',
        'record_number', 'status_code', 'status_message', 'details', 'ehealth_updated_at',
    ];

    protected function casts(): array
    {
        return ['ehealth_updated_at' => UtcDateTimeCast::class, 'details' => 'array'];
    }

    public function composition(): BelongsTo
    {
        return $this->belongsTo(Composition::class);
    }

    public function toDetail(): array
    {
        $updatedAt = $this->ehealthUpdatedAt;

        return [
            'component' => $this->component,
            'type' => $this->type,
            'integrationStatus' => $this->integrationStatus,
            'taskStatus' => $this->taskStatus,
            'details' => $this->details ?? ['SL_NUM' => $this->recordNumber],
            'statusCode' => $this->statusCode,
            'statusMessage' => $this->statusMessage,
            'updatedAt' => $updatedAt?->micro ? $updatedAt->toISOString(keepOffset: true) : $updatedAt?->toIso8601String(),
        ];
    }
}
