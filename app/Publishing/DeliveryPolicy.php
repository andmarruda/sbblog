<?php

namespace App\Publishing;

use App\Enums\TransportStatus;
use App\Enums\WorkspaceRole;
use App\Jobs\DispatchEvents;
use App\Models\EventTransport;
use App\Models\TransportDelivery;
use App\Notifications\TransportSuspended;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * ADR 0001: a transport gets `max_attempts` consecutive tries with exponential backoff, then it
 * is suspended and only probed until the destination answers again. The position never moves
 * past an event that wasn't acknowledged, so no event is ever skipped.
 */
class DeliveryPolicy
{
    public function succeeded(EventTransport $transport, int $from, int $to, ?int $status, int $durationMs): void
    {
        $this->log($transport, $from, $to, true, $status, null, $durationMs);

        $transport->forceFill([
            'last_dispatched_sequence' => $to,
            'failed_attempts' => 0,
            'next_attempt_at' => null,
            'last_error' => null,
            'last_error_at' => null,
        ])->save();
    }

    public function failed(EventTransport $transport, int $from, int $to, ?int $status, Throwable $exception, int $durationMs): void
    {
        $error = mb_substr($exception->getMessage(), 0, 1000);
        $this->log($transport, $from, $to, false, $status, $error, $durationMs);

        $failures = $transport->failed_attempts + 1;
        $suspend = $failures >= $transport->maxAttempts();
        $backoff = max(1, (int) config('sbblog.publishing.transport_backoff_minutes')) * 2 ** ($failures - 1);

        $transport->forceFill([
            'failed_attempts' => $failures,
            'next_attempt_at' => $suspend ? null : now()->addMinutes($backoff),
            'status' => $suspend ? TransportStatus::Suspended : TransportStatus::Active,
            'suspended_at' => $suspend ? now() : null,
            'last_error' => $error,
            'last_error_at' => now(),
        ])->save();

        if ($suspend) {
            $this->notifySuspended($transport);
        }
    }

    /**
     * Probes a suspended transport; when the destination answers, delivery resumes from the
     * stored position.
     */
    public function resume(EventTransport $transport): bool
    {
        if (! DispatchEvents::driver($transport->driver)->probe($transport)) {
            return false;
        }

        $transport->forceFill([
            'status' => TransportStatus::Active,
            'failed_attempts' => 0,
            'next_attempt_at' => null,
            'suspended_at' => null,
        ])->save();

        DispatchEvents::dispatch($transport);

        return true;
    }

    private function log(EventTransport $transport, int $from, int $to, bool $succeeded, ?int $status, ?string $error, int $durationMs): void
    {
        TransportDelivery::query()->create([
            'event_transport_id' => $transport->id,
            'from_sequence' => $from,
            'to_sequence' => $to,
            'attempt' => $transport->failed_attempts + 1,
            'succeeded' => $succeeded,
            'http_status' => $status,
            'error' => $error,
            'duration_ms' => $durationMs,
        ]);
    }

    private function notifySuspended(EventTransport $transport): void
    {
        $transport->loadMissing('blog.workspace');
        $blog = $transport->blog;
        $workspace = $blog?->workspace;

        if ($blog === null || $workspace === null) {
            return;
        }

        $recipients = $workspace->members()
            ->wherePivotIn('workspace_role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value])
            ->with('language') // the mail's locale
            ->get();

        Notification::send($recipients, new TransportSuspended($transport, $blog, $workspace));
    }
}
