<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EhealthJob extends Model
{
    protected $fillable = [
        'processing_method',
        'status',
        'request_data',
        'response_data',
        'eta'
    ];

    protected $casts = [
        'request_data' => 'array',
        'response_data' => 'array',
        'eta' => 'datetime'
    ];

    public function links(): HasMany
    {
        return $this->hasMany(EhealthLink::class, 'ehealth_job_id');
    }

    public function submitter(?User $fallback): ?User
    {
        $id = $this->request_data['userId'] ?? null;
        if ($id === null || $id === $fallback?->id) {
            return $fallback;
        }

        return is_int($id) ? User::find($id) : null;
    }
}
