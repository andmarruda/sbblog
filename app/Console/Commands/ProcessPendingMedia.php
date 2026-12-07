<?php

namespace App\Console\Commands;

use App\Jobs\ProcessMedia;
use App\Models\Media;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('media:process-pending')]
#[Description('Queue variants for recent images still missing them (a job lost with Redis comes back)')]
class ProcessPendingMedia extends Command
{
    /** Leaves time for the job queued at upload to run first. */
    private const GRACE_MINUTES = 10;

    /** Older uploads are left alone: whatever kept failing won't start working. */
    private const WINDOW_DAYS = 7;

    private const LIMIT = 200;

    public function handle(): int
    {
        $queued = 0;

        Media::query()
            ->whereNull('variants')
            ->whereIn('mime_type', ['image/jpeg', 'image/png', 'image/webp'])
            ->whereBetween('created_at', [now()->subDays(self::WINDOW_DAYS), now()->subMinutes(self::GRACE_MINUTES)])
            ->whereHas('blog', fn ($query) => $query->active()->where('autoconvert_webp', true))
            ->oldest()
            ->limit(self::LIMIT)
            ->get()
            ->each(function (Media $media) use (&$queued) {
                ProcessMedia::dispatch($media);
                $queued++;
            });

        $this->info("Queued {$queued} image(s).");

        return self::SUCCESS;
    }
}
