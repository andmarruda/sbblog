<?php

namespace App\Console\Commands;

use App\Enums\TransportStatus;
use App\Jobs\DispatchEvents;
use App\Models\EventTransport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('events:dispatch')]
#[Description('Queue delivery for every active transport that is behind its blog and past its backoff')]
class DispatchPendingEvents extends Command
{
    public function handle(): int
    {
        $queued = 0;

        EventTransport::query()
            ->where('enabled', true)
            ->where('status', TransportStatus::Active)
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->whereHas('blog', fn ($query) => $query->active()->whereColumn('blogs.event_sequence', '>', 'event_transports.last_dispatched_sequence'))
            ->each(function (EventTransport $transport) use (&$queued) {
                DispatchEvents::dispatch($transport);
                $queued++;
            });

        $this->info("Queued {$queued} transport(s).");

        return self::SUCCESS;
    }
}
