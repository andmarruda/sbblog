<?php

namespace App\Jobs;

use App\Enums\TransportDriver;
use App\Enums\TransportStatus;
use App\Models\EventTransport;
use App\Publishing\DeliveryPolicy;
use App\Publishing\Transports\CloudflareTransport;
use App\Publishing\Transports\KafkaTransport;
use App\Publishing\Transports\Transport;
use App\Publishing\Transports\TransportFailed;
use App\Publishing\Transports\WebhookTransport;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Delivers a transport's pending events in order, in batches (ADR 0001). The position only moves
 * after a successful delivery; failures go through the DeliveryPolicy (backoff, then suspension).
 *
 * Never two deliveries of one transport at a time: a lock covers the whole run, the job is killed
 * (timeout) before the queue could hand it to another worker (retry_after), and no batch starts
 * once the time budget is spent.
 */
class DispatchEvents implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const BATCH = 100;

    /** Seconds; must stay below the queue's retry_after (180). */
    public int $timeout = 120;

    /** Retries are the DeliveryPolicy's job: a timed-out run is picked up by the next events:dispatch. */
    public int $tries = 1;

    /** A crashed worker can't hold the unique lock longer than this. */
    public int $uniqueFor = 300;

    /** The model may be gone by the time the job runs; then there's nothing to do. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly EventTransport $transport) {}

    public function uniqueId(): string
    {
        return $this->transport->id;
    }

    public static function driver(TransportDriver $driver): Transport
    {
        return match ($driver) {
            TransportDriver::Webhook => app(WebhookTransport::class),
            TransportDriver::Cloudflare => app(CloudflareTransport::class),
            TransportDriver::Kafka => app(KafkaTransport::class),
        };
    }

    public function handle(DeliveryPolicy $policy): void
    {
        Cache::lock("transport:{$this->transport->id}", $this->uniqueFor)->get(fn () => $this->deliver($policy));
    }

    private function deliver(DeliveryPolicy $policy): void
    {
        $transport = $this->transport->fresh();

        if ($transport === null || ! $transport->enabled || $transport->status !== TransportStatus::Active) {
            return;
        }

        $started = hrtime(true);
        $budget = (int) config('sbblog.publishing.transport_time_budget_seconds') * 1_000_000_000;

        do {
            $rows = DB::table('outbox_events')
                ->where('blog_id', $transport->blog_id)
                ->where('sequence', '>', $transport->last_dispatched_sequence)
                ->orderBy('sequence')
                ->limit(self::BATCH)
                ->get(['sequence', 'type', 'schema_version', 'aggregate_type', 'aggregate_id', 'occurred_at', DB::raw('payload::text as payload')]);

            if ($rows->isEmpty()) {
                return;
            }

            $envelopes = $rows->map(fn (object $row) => [
                'sequence' => (int) $row->sequence,
                'type' => $row->type,
                'schema_version' => (int) $row->schema_version,
                'aggregate_type' => $row->aggregate_type,
                'aggregate_id' => $row->aggregate_id,
                'occurred_at' => now()->parse($row->occurred_at)->toIso8601String(),
                'payload' => json_decode((string) $row->payload),
            ])->values()->all();
            $envelopes = array_values($envelopes);

            $from = (int) $rows->first()->sequence;
            $to = (int) $rows->last()->sequence;
            $sent = hrtime(true);

            try {
                $status = self::driver($transport->driver)->send($transport, $envelopes);
            } catch (Throwable $exception) {
                $policy->failed($transport, $from, $to, $exception instanceof TransportFailed ? $exception->status : null, $exception, self::elapsedMs($sent));

                return;
            }

            $policy->succeeded($transport, $from, $to, $status, self::elapsedMs($sent));
        } while (hrtime(true) - $started < $budget);
    }

    private static function elapsedMs(int|float $since): int
    {
        return (int) ((hrtime(true) - $since) / 1_000_000);
    }
}
