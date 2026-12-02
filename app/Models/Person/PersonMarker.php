<?php

declare(strict_types=1);

namespace App\Models\Person;

use App\Casts\UtcDateTimeCast;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PersonMarker extends Model
{
    use HasCamelCasing;

    protected $fillable = [
        'person_id',
        'code',
        'value',
        'reason',
        'ehealth_updated_at',
        'ehealth_updated_by',
    ];

    protected $casts = [
        'ehealth_updated_at' => UtcDateTimeCast::class,
    ];

    /**
     * The identified patient the marker is set for.
     *
     * @return BelongsTo
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
