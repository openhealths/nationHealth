<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\JobStatus;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class EhealthLink extends Model
{
    use HasCamelCasing;

    protected $fillable = [
        'linkable_type',
        'linkable_id',
        'ehealth_job_id',
        'entity',
        'href',
        'error',
        'error_code',
        'status',
    ];

    protected $casts = [
        'error' => 'array',
    ];

    public function linkable(): MorphTo
    {
        return $this->morphTo();
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(EhealthJob::class, 'ehealth_job_id');
    }

    public function processingData(): HasMany
    {
        return $this->hasMany(EhealthRequestProcessing::class, 'ehealth_link_id');
    }

    /**
     * Release a submission that could not be tracked; this does not confirm its remote outcome.
     *
     * @return void
     */
    public function markAsFailed(): void
    {
        $this->job()->update(['status' => JobStatus::FAILED->value]);
        $this->update(['status' => JobStatus::FAILED->value]);
    }
}
