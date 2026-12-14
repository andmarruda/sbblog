<?php

namespace App\Console\Commands;

use App\Enums\TransportDriver;
use App\Enums\TransportStatus;
use App\Jobs\DispatchEvents;
use App\Models\EventTransport;
use App\Publishing\DeliveryPolicy;
use App\Publishing\Transports\TracksConsumer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('events:probe')]
#[Description('Resume suspended transports whose destination answers again, and check that consumers keep up')]
class ProbeTransports extends Command
{
    public function handle(DeliveryPolicy $policy): int
    {
        $resumed = 0;

        EventTransport::query()
            ->where('enabled', true)
            ->where('status', TransportStatus::Suspended)
            ->whereHas('blog', fn ($query) => $query->active())
            ->each(function (EventTransport $transport) use ($policy, &$resumed) {
                if ($policy->resume($transport)) {
                    $resumed++;
                }
            });

        $this->info("Resumed {$resumed} transport(s).");

        EventTransport::query()
            ->where('enabled', true)
            ->where('status', TransportStatus::Active)
            ->whereIn('driver', [TransportDriver::Cloudflare, TransportDriver::Kafka])
            ->whereHas('blog', fn ($query) => $query->active())
            ->each(fn (EventTransport $transport) => $this->checkConsumer($transport));

        return self::SUCCESS;
    }

    /**
     * Records where the consumer is. It counts as progressing when it moved or has nothing
     * left; a consumer stuck behind for too long shows on the dashboard.
     */
    private function checkConsumer(EventTransport $transport): void
    {
        $driver = DispatchEvents::driver($transport->driver);
        $progress = $driver instanceof TracksConsumer ? $driver->consumerProgress($transport) : null;

        if ($progress === null) {
            $transport->forceFill(['consumer_checked_at' => now()])->save();

            return;
        }

        $progressed = $transport->consumer_position !== $progress['position'] || $progress['lag'] === 0;

        $transport->forceFill([
            'consumer_position' => $progress['position'],
            'consumer_lag' => $progress['lag'],
            'consumer_checked_at' => now(),
            'consumer_progress_at' => $progressed ? now() : $transport->consumer_progress_at,
        ])->save();
    }
}
