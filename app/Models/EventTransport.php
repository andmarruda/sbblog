<?php

namespace App\Models;

use App\Enums\TransportDriver;
use App\Enums\TransportStatus;
use Carbon\CarbonImmutable;
use Database\Factories\EventTransportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property TransportDriver $driver
 * @property array<string, mixed>|null $config
 * @property bool $enabled
 * @property TransportStatus $status
 * @property int|null $max_attempts
 * @property int $failed_attempts
 * @property int $last_dispatched_sequence
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $suspended_at
 * @property CarbonImmutable|null $last_error_at
 */
#[Fillable([
    'blog_id', 'driver', 'config', 'enabled', 'status', 'max_attempts', 'failed_attempts', 'next_attempt_at',
    'suspended_at', 'last_dispatched_sequence', 'last_error_at', 'last_error',
])]
#[Hidden(['config'])]
class EventTransport extends Model
{
    /** @use HasFactory<EventTransportFactory> */
    use HasFactory, HasUuids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'driver' => TransportDriver::class,
            'config' => 'encrypted:array',
            'enabled' => 'boolean',
            'status' => TransportStatus::class,
            'max_attempts' => 'integer',
            'failed_attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'suspended_at' => 'datetime',
            'last_dispatched_sequence' => 'integer',
            'last_error_at' => 'datetime',
        ];
    }

    /**
     * Consecutive failures allowed before suspending: the transport's own value, else the
     * instance default.
     */
    public function maxAttempts(): int
    {
        return $this->max_attempts ?? max(1, (int) config('sbblog.publishing.transport_max_attempts'));
    }

    /**
     * @return BelongsTo<Blog, $this>
     */
    public function blog(): BelongsTo
    {
        return $this->belongsTo(Blog::class);
    }

    /**
     * @return HasMany<TransportDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(TransportDelivery::class);
    }
}
