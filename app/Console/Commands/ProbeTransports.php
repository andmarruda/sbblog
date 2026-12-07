<?php

namespace App\Console\Commands;

use App\Enums\TransportStatus;
use App\Models\EventTransport;
use App\Publishing\DeliveryPolicy;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('events:probe')]
#[Description('Resume suspended transports whose destination answers again')]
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

        return self::SUCCESS;
    }
}
