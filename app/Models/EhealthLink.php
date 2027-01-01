<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\PollingEHealthJob;
use App\Enums\JobStatus;
use Carbon\CarbonImmutable;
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
     * Store the final result while the repository holds the pending link lock.
     * The record and both statuses must commit together.
     */
    public function recordSignedResult(array $jobData): ?JobStatus
    {
        $status = JobStatus::signedSubmissionResult($jobData['status']);
        if ($status === null) {
            return null;
        }

        $attributes = ['status' => $status->value];
        if ($status === JobStatus::FAILED) {
            $error = $jobData['error'] ?? null;
            $attributes['error'] = is_array($error) ? $error : ['message' => $error ?? __('errors.ehealth.messages.request_error')];
            $attributes['error_code'] = $jobData['status_code'] ?? null;
        }

        $this->job()->update(['status' => $status->value]);
        $this->update($attributes);

        return $status;
    }

    /**
     * Whether no job follows the submission and its result can no longer be expected. A recent one may still be
     * processed, so an unchanged record does not prove that it was rejected.
     *
     * @return bool
     */
    public function isLost(): bool
    {
        return $this->href === null
            && $this->createdAt->isBefore(CarbonImmutable::now()->subHours(PollingEHealthJob::POLLING_HOURS));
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
