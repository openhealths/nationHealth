<?php

declare(strict_types=1);

namespace App\Models\Relations;

use App\Enums\Party\VerificationDirection;
use App\Enums\Party\VerificationStatus;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Verification result of a party against one eHealth registry.
 */
class PartyVerificationDetail extends Model
{
    use HasCamelCasing;

    protected $table = 'party_verification_details';

    protected $fillable = [
        'party_id',
        'source',
        'verification_status',
        'verification_reason',
        'verification_comment',
        'result',
        'status'
    ];

    protected $hidden = [
        'id',
        'created_at',
        'updated_at'
    ];

    protected $casts = [
        'source' => VerificationDirection::class,
        'verification_status' => VerificationStatus::class
    ];

    /**
     * The party this verification detail belongs to.
     *
     * @return BelongsTo
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }
}
