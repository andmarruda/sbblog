<?php

namespace App\Http\Controllers\Publishing;

use App\Actions\Blogs\ConfigureDelivery;
use App\Enums\DeliveryMode;
use App\Enums\StoreAdapter;
use App\Enums\TransportDriver;
use App\Http\Controllers\Controller;
use App\Jobs\BuildSnapshot;
use App\Jobs\DispatchEvents;
use App\Models\Blog;
use App\Models\EventTransport;
use App\Models\Frontend;
use App\Models\Snapshot;
use App\Models\TransportDelivery;
use App\Models\Workspace;
use App\Publishing\DeliveryPolicy;
use App\Support\AuditLogger;
use App\Support\SafeUrl;
use App\Support\SyncToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Frontends, snapshots and push transports of one blog.
 */
class PublishingController extends Controller
{
    /** Upper bound for a transport's own max_attempts. */
    private const MAX_ATTEMPTS = 10;

    public function index(Request $request, Workspace $workspace, Blog $blog): Response
    {
        $primary = ConfigureDelivery::primary($blog);

        return Inertia::render('publishing/index', [
            'latestSequence' => $blog->event_sequence,
            'frontends' => $blog->frontends()->orderBy('name')->get()->map(fn (Frontend $frontend) => [
                'id' => $frontend->id,
                'name' => $frontend->name,
                'base_url' => $frontend->base_url,
                'store_adapter' => $frontend->store_adapter->value,
                'last_acked_sequence' => $frontend->last_acked_sequence,
                'behind' => max(0, $blog->event_sequence - $frontend->last_acked_sequence),
                'last_sync_at' => $frontend->last_sync_at?->toIso8601String(),
                'core_version' => $frontend->core_version,
            ]),
            'snapshots' => $blog->snapshots()->latest('up_to_sequence')->limit(5)->get()->map(fn (Snapshot $snapshot) => [
                'id' => $snapshot->id,
                'up_to_sequence' => $snapshot->up_to_sequence,
                'size_bytes' => $snapshot->size_bytes,
                'created_at' => $snapshot->created_at?->toIso8601String(),
            ]),
            'delivery' => [
                'mode' => $blog->delivery_mode->value,
                'transport' => $primary === null ? null : $this->transport($blog, $primary),
                'config' => ConfigureDelivery::safeConfig($primary),
                'has_secret' => $primary !== null && collect(ConfigureDelivery::SECRETS)->contains(fn (string $field) => ($primary->config[$field] ?? null) !== null),
            ],
            'deliveryModes' => array_map(fn (DeliveryMode $mode) => $mode->value, DeliveryMode::cases()),
            'transports' => $blog->eventTransports()->where('driver', TransportDriver::Webhook)->orderBy('created_at')->get()
                ->map(fn (EventTransport $eventTransport) => $this->transport($blog, $eventTransport)),
            'defaultMaxAttempts' => max(1, (int) config('sbblog.publishing.transport_max_attempts')),
            'storeAdapters' => array_map(fn (StoreAdapter $adapter) => $adapter->value, StoreAdapter::cases()),
            'syncUrl' => route('sync.events'),
            // Shown once, right after creating or rotating a token.
            'newToken' => $request->session()->get('new_sync_token'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function transport(Blog $blog, EventTransport $eventTransport): array
    {
        return [
            'id' => $eventTransport->id,
            'driver' => $eventTransport->driver->value,
            'url' => $eventTransport->config['url'] ?? null,
            'health_url' => $eventTransport->config['health_url'] ?? null,
            'enabled' => $eventTransport->enabled,
            'status' => $eventTransport->status->value,
            'max_attempts' => $eventTransport->max_attempts,
            'effective_max_attempts' => $eventTransport->maxAttempts(),
            'failed_attempts' => $eventTransport->failed_attempts,
            'next_attempt_at' => $eventTransport->next_attempt_at?->toIso8601String(),
            'suspended_at' => $eventTransport->suspended_at?->toIso8601String(),
            'last_dispatched_sequence' => $eventTransport->last_dispatched_sequence,
            'behind' => max(0, $blog->event_sequence - $eventTransport->last_dispatched_sequence),
            'last_error' => $eventTransport->last_error,
            'last_error_at' => $eventTransport->last_error_at?->toIso8601String(),
            'deliveries' => $eventTransport->deliveries()->latest('id')->limit(50)->get()->map(fn (TransportDelivery $delivery) => [
                'id' => $delivery->id,
                'from_sequence' => $delivery->from_sequence,
                'to_sequence' => $delivery->to_sequence,
                'attempt' => $delivery->attempt,
                'succeeded' => $delivery->succeeded,
                'http_status' => $delivery->http_status,
                'error' => $delivery->error,
                'duration_ms' => $delivery->duration_ms,
                'created_at' => $delivery->created_at?->toIso8601String(),
            ]),
            'consumer_position' => $eventTransport->consumer_position,
            'consumer_lag' => $eventTransport->consumer_lag,
            'consumer_progress_at' => $eventTransport->consumer_progress_at?->toIso8601String(),
            'consumer_checked_at' => $eventTransport->consumer_checked_at?->toIso8601String(),
            'consumer_stalled' => $eventTransport->consumerStalled(),
        ];
    }

    public function storeFrontend(Request $request, Workspace $workspace, Blog $blog, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateFrontend($request);
        $token = SyncToken::generate();

        $frontend = $blog->frontends()->create([...$validated, 'sync_token_hash' => SyncToken::hash($token)]);
        $audit->record('frontend.created', $frontend, ['name' => $frontend->name], blog: $blog);

        return back()->with('new_sync_token', ['frontend' => $frontend->id, 'token' => $token]);
    }

    public function updateFrontend(Request $request, Workspace $workspace, Blog $blog, Frontend $frontend): RedirectResponse
    {
        $frontend->update($this->validateFrontend($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved.')]);

        return back();
    }

    public function rotateToken(Workspace $workspace, Blog $blog, Frontend $frontend, AuditLogger $audit): RedirectResponse
    {
        $token = SyncToken::generate();
        $frontend->update(['sync_token_hash' => SyncToken::hash($token)]);
        $audit->record('frontend.token_rotated', $frontend, blog: $blog);

        return back()->with('new_sync_token', ['frontend' => $frontend->id, 'token' => $token]);
    }

    public function destroyFrontend(Workspace $workspace, Blog $blog, Frontend $frontend, AuditLogger $audit): RedirectResponse
    {
        $frontend->delete();
        $audit->record('frontend.deleted', null, ['name' => $frontend->name], blog: $blog);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Frontend removed. Its token no longer works.')]);

        return back();
    }

    public function buildSnapshot(Workspace $workspace, Blog $blog): RedirectResponse
    {
        BuildSnapshot::dispatch($blog);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Snapshot requested. It appears here when ready.')]);

        return back();
    }

    public function storeTransport(Request $request, Workspace $workspace, Blog $blog, AuditLogger $audit): RedirectResponse
    {
        $eventTransport = $blog->eventTransports()->create([
            'driver' => TransportDriver::Webhook,
            'config' => [...$this->validateWebhook($request, create: true), 'secret' => Str::random(40)],
            'enabled' => true,
            // Start from now: history is available through a snapshot.
            'last_dispatched_sequence' => $blog->event_sequence,
        ]);

        $audit->record('transport.created', $eventTransport, ['driver' => 'webhook'], blog: $blog);

        return back()->with('new_sync_token', ['transport' => $eventTransport->id, 'token' => $eventTransport->config['secret'] ?? '']);
    }

    public function updateTransport(Request $request, Workspace $workspace, Blog $blog, EventTransport $eventTransport): RedirectResponse
    {
        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'max_attempts' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.self::MAX_ATTEMPTS],
        ]);

        $eventTransport->update([
            ...$validated,
            // Cloudflare and Kafka settings change through updateDelivery, with a probe.
            'config' => $eventTransport->driver === TransportDriver::Webhook
                ? [...($eventTransport->config ?? []), ...$this->validateWebhook($request, create: false)]
                : $eventTransport->config,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved.')]);

        return back();
    }

    public function testTransport(Workspace $workspace, Blog $blog, EventTransport $eventTransport): RedirectResponse
    {
        // R2 and Kafka keep every message: a test event would land in the blog's real stream.
        if ($eventTransport->driver !== TransportDriver::Webhook) {
            $reachable = DispatchEvents::driver($eventTransport->driver)->probe($eventTransport);

            Inertia::flash('toast', $reachable
                ? ['type' => 'success', 'message' => __('The destination answers.')]
                : ['type' => 'error', 'message' => __('The destination does not answer.')]);

            return back();
        }

        $ping = [[
            'sequence' => 0,
            'type' => 'transport.test',
            'schema_version' => 1,
            'aggregate_type' => 'blog',
            'aggregate_id' => $blog->id,
            'occurred_at' => now()->toIso8601String(),
            'payload' => (object) [],
        ]];

        try {
            DispatchEvents::driver($eventTransport->driver)->send($eventTransport, $ping);
        } catch (Throwable $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $exception->getMessage()]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Test event delivered.')]);

        return back();
    }

    /**
     * Switches between Cloudflare, Kafka and pull only, or updates the current destination's
     * settings (blank secrets keep the stored ones).
     */
    public function updateDelivery(Request $request, Workspace $workspace, Blog $blog, ConfigureDelivery $configureDelivery): RedirectResponse
    {
        /** @var array{delivery: array<string, mixed>} $validated */
        $validated = $request->validate(ConfigureDelivery::rules(secretsOptional: ConfigureDelivery::primary($blog) !== null));

        $configureDelivery->apply($blog, $configureDelivery->prepare($validated['delivery'], $blog), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Delivery saved.')]);

        return back();
    }

    /**
     * Probes a suspended transport now instead of waiting for events:probe.
     */
    public function resumeTransport(Workspace $workspace, Blog $blog, EventTransport $eventTransport, DeliveryPolicy $policy, AuditLogger $audit): RedirectResponse
    {
        if (! $policy->resume($eventTransport)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('The destination still does not answer. Delivery stays suspended.')]);

            return back();
        }

        $audit->record('transport.resumed', $eventTransport, blog: $blog);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Delivery resumed from event :sequence.', ['sequence' => $eventTransport->last_dispatched_sequence + 1])]);

        return back();
    }

    public function destroyTransport(Workspace $workspace, Blog $blog, EventTransport $eventTransport, AuditLogger $audit): RedirectResponse
    {
        $eventTransport->delete();
        $audit->record('transport.deleted', null, ['driver' => $eventTransport->driver->value], blog: $blog);

        // Removing the Cloudflare or Kafka transport leaves the blog on pull.
        if ($eventTransport->driver !== TransportDriver::Webhook) {
            $blog->update(['delivery_mode' => DeliveryMode::Pull]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Transport removed.')]);

        return back();
    }

    /**
     * @return array{name: string, base_url: string, store_adapter: string}
     */
    private function validateFrontend(Request $request): array
    {
        /** @var array{name: string, base_url: string, store_adapter: string} */
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'base_url' => ['required', 'url:https,http', 'max:255'],
            'store_adapter' => ['required', Rule::enum(StoreAdapter::class)],
        ]);
    }

    /**
     * The webhook URL (required when creating) and an optional health URL for the probe. Only
     * the fields present in the request are returned.
     *
     * @return array{url?: string, health_url?: string|null}
     */
    private function validateWebhook(Request $request, bool $create): array
    {
        // HTTPS only outside local development.
        $schemes = app()->isProduction() ? 'https' : 'https,http';
        $public = fn (string $attribute, mixed $value, \Closure $fail) => SafeUrl::isPublic((string) $value)
            ? null
            : $fail(__('This address is not reachable from the internet.'));

        /** @var array{url?: string, health_url?: string|null} */
        return $request->validate([
            'url' => [$create ? 'required' : 'sometimes', "url:{$schemes}", 'max:500', $public],
            'health_url' => ['sometimes', 'nullable', "url:{$schemes}", 'max:500', $public],
        ]);
    }
}
