<?php

namespace App\Notifications;

use App\Models\Blog;
use App\Models\EventTransport;
use App\Models\Workspace;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent once, when a transport runs out of attempts (ADR 0001).
 */
class TransportSuspended extends Notification
{
    use Queueable;

    public function __construct(
        public readonly EventTransport $transport,
        public readonly Blog $blog,
        public readonly Workspace $workspace,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Event delivery suspended for :blog', ['blog' => $this->blog->name]))
            ->line(__('A :driver transport of :blog failed :count times in a row and was suspended.', [
                'driver' => $this->transport->driver->value,
                'blog' => $this->blog->name,
                'count' => $this->transport->failed_attempts,
            ]))
            ->line(__('Last error: :error', ['error' => (string) $this->transport->last_error]))
            ->line(__('No event is lost. Delivery resumes from the same event as soon as the destination answers again; we check every 5 minutes.'))
            ->action(__('Open publishing'), route('publishing.index', ['workspace' => $this->workspace->slug, 'blog' => $this->blog->slug]));
    }
}
