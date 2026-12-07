<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One attempt to deliver a batch of events to a transport. Pruned after 14 days.
 *
 * @property int $from_sequence
 * @property int $to_sequence
 * @property int $attempt
 * @property bool $succeeded
 * @property int|null $http_status
 * @property string|null $error
 * @property int $duration_ms
 * @property CarbonImmutable|null $created_at
 */
#[Fillable([
    'event_transport_id', 'from_sequence', 'to_sequence', 'attempt', 'succeeded', 'http_status', 'error', 'duration_ms',
])]
class TransportDelivery extends Model
{
    public const UPDATED_AT = null;

    /** Days a delivery attempt is kept. */
    public const RETENTION_DAYS = 14;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_sequence' => 'integer',
            'to_sequence' => 'integer',
            'attempt' => 'integer',
            'succeeded' => 'boolean',
            'http_status' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<EventTransport, $this>
     */
    public function eventTransport(): BelongsTo
    {
        return $this->belongsTo(EventTransport::class);
    }
}
