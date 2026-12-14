<?php

namespace Tests\Feature\Publishing;

use App\Enums\TransportStatus;
use App\Enums\WorkspaceRole;
use App\Jobs\DispatchEvents;
use App\Models\Blog;
use App\Models\EventTransport;
use App\Models\OutboxEvent;
use App\Models\TransportDelivery;
use App\Notifications\TransportSuspended;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * ADR 0001: bounded retries, suspension, probing and no concurrent delivery.
 */
class DeliveryPolicyTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedReferenceData();
        config(['sbblog.publishing.allow_private_webhooks' => true]);
    }

    private function events(Blog $blog, int $count): void
    {
        OutboxEvent::factory()->count($count)->create(['blog_id' => $blog->id]);
    }

    private function webhook(Blog $blog, array $attributes = [], array $config = []): EventTransport
    {
        return EventTransport::factory()->for($blog)->create([
            'config' => ['url' => 'https://hooks.test/in', 'secret' => 's', ...$config],
            ...$attributes,
        ]);
    }

    public function test_a_failing_transport_backs_off_then_is_suspended_and_admins_are_told(): void
    {
        Notification::fake();
        [$owner, $workspace, $blog] = $this->tenant();
        $admin = $this->member($workspace, WorkspaceRole::Admin);
        $member = $this->member($workspace);
        $transport = $this->webhook($blog);
        $this->events($blog, 2);
        Http::fake(['hooks.test/*' => Http::response('down', 503)]);

        DispatchEvents::dispatchSync($transport);

        $transport->refresh();
        $this->assertSame(TransportStatus::Active, $transport->status);
        $this->assertSame(1, $transport->failed_attempts);
        $this->assertEqualsWithDelta(now()->addMinute()->timestamp, $transport->next_attempt_at?->timestamp, 2);
        $delivery = TransportDelivery::query()->sole();
        $this->assertFalse($delivery->succeeded);
        $this->assertSame([1, 2, 1, 503], [$delivery->from_sequence, $delivery->to_sequence, $delivery->attempt, $delivery->http_status]);

        // Still backing off: nothing is queued.
        $this->artisan('events:dispatch')->expectsOutput('Queued 0 transport(s).');

        $this->travel(61)->seconds();
        $this->artisan('events:dispatch')->expectsOutput('Queued 1 transport(s).');

        $transport->refresh();
        $this->assertSame(TransportStatus::Suspended, $transport->status);
        $this->assertSame(2, $transport->failed_attempts);
        $this->assertNotNull($transport->suspended_at);
        $this->assertSame(0, $transport->last_dispatched_sequence);
        $this->assertSame(2, TransportDelivery::query()->count());

        Notification::assertSentTo([$owner, $admin], TransportSuspended::class);
        Notification::assertNotSentTo($member, TransportSuspended::class);

        // Suspended transports are only probed, never dispatched.
        $this->travel(1)->hours();
        $this->artisan('events:dispatch')->expectsOutput('Queued 0 transport(s).');
        Http::assertSentCount(2);
    }

    public function test_the_backoff_doubles_on_every_failure(): void
    {
        [, , $blog] = $this->tenant();
        $transport = $this->webhook($blog, ['max_attempts' => 4]);
        $this->events($blog, 1);
        Http::fake(['hooks.test/*' => Http::response('down', 500)]);

        foreach ([1, 2, 4] as $minutes) {
            DispatchEvents::dispatchSync($transport);
            $this->assertEqualsWithDelta(now()->addMinutes($minutes)->timestamp, $transport->refresh()->next_attempt_at?->timestamp, 2);
        }

        DispatchEvents::dispatchSync($transport);
        $this->assertSame(TransportStatus::Suspended, $transport->refresh()->status);
    }

    public function test_a_success_resets_the_failure_count(): void
    {
        [, , $blog] = $this->tenant();
        $transport = $this->webhook($blog);
        $this->events($blog, 1);
        Http::fake(['hooks.test/*' => Http::sequence()->push('down', 500)->push('ok', 200)]);

        DispatchEvents::dispatchSync($transport);
        DispatchEvents::dispatchSync($transport);

        $transport->refresh();
        $this->assertSame([0, 1, null], [$transport->failed_attempts, $transport->last_dispatched_sequence, $transport->next_attempt_at]);
        $this->assertSame([false, true], TransportDelivery::query()->orderBy('id')->pluck('succeeded')->all());
        $this->assertSame(200, TransportDelivery::query()->latest('id')->value('http_status'));
    }

    public function test_attempts_are_configurable_per_transport_and_per_instance(): void
    {
        Notification::fake();
        [$owner, $workspace, $blog] = $this->tenant();
        $base = "/{$workspace->slug}/{$blog->slug}/publishing/transports";
        $transport = $this->webhook($blog);
        $this->events($blog, 1);
        Http::fake(['hooks.test/*' => Http::response('down', 500)]);

        $this->assertSame(2, $transport->maxAttempts());
        config(['sbblog.publishing.transport_max_attempts' => 5]);
        $this->assertSame(5, $transport->maxAttempts());

        $this->actingAs($owner)->patch("{$base}/{$transport->id}", ['max_attempts' => 11])->assertSessionHasErrors('max_attempts');
        $this->actingAs($owner)->patch("{$base}/{$transport->id}", ['max_attempts' => 1])->assertSessionHasNoErrors();
        $this->assertSame(1, $transport->refresh()->max_attempts);
        $this->assertTrue($transport->enabled);

        DispatchEvents::dispatchSync($transport);
        $this->assertSame(TransportStatus::Suspended, $transport->refresh()->status);

        $this->actingAs($owner)->patch("{$base}/{$transport->id}", ['max_attempts' => null])->assertSessionHasNoErrors();
        $this->assertNull($transport->refresh()->max_attempts);
    }

    public function test_suspended_transports_resume_only_when_the_destination_answers(): void
    {
        [, , $blog] = $this->tenant();
        $transport = $this->webhook($blog, ['status' => TransportStatus::Suspended, 'failed_attempts' => 2, 'suspended_at' => now()]);
        $this->events($blog, 2);
        $up = false;
        Http::fake(function () use (&$up) {
            return $up ? Http::response('ok', 200) : Http::failedConnection();
        });

        $this->artisan('events:probe')->expectsOutput('Resumed 0 transport(s).');
        $this->assertSame(TransportStatus::Suspended, $transport->refresh()->status);
        $this->assertSame(0, TransportDelivery::query()->count());

        $up = true;
        $this->artisan('events:probe')->expectsOutput('Resumed 1 transport(s).');

        $transport->refresh();
        $this->assertSame(TransportStatus::Active, $transport->status);
        $this->assertSame([0, null], [$transport->failed_attempts, $transport->suspended_at]);
        // Delivery restarts from the event that was never acknowledged.
        $this->assertSame(2, $transport->last_dispatched_sequence);
    }

    public function test_the_probe_uses_the_health_url_and_needs_a_2xx_from_it(): void
    {
        [, , $blog] = $this->tenant();
        $transport = $this->webhook($blog, ['status' => TransportStatus::Suspended], ['health_url' => 'https://hooks.test/health']);
        Http::fake([
            'hooks.test/health' => Http::response('starting', 503),
            'hooks.test/in' => Http::response('', 405),
        ]);

        $this->artisan('events:probe')->expectsOutput('Resumed 0 transport(s).');

        Http::assertSent(fn ($request) => $request->url() === 'https://hooks.test/health' && $request->method() === 'GET');
    }

    public function test_without_a_health_url_any_answer_from_the_webhook_counts(): void
    {
        [, , $blog] = $this->tenant();
        $this->webhook($blog, ['status' => TransportStatus::Suspended]);
        Http::fake(['hooks.test/*' => Http::response('', 405)]);

        $this->artisan('events:probe')->expectsOutput('Resumed 1 transport(s).');

        Http::assertSent(fn ($request) => $request->method() === 'HEAD');
    }

    public function test_the_console_can_resume_a_transport_now(): void
    {
        [$owner, $workspace, $blog] = $this->tenant();
        $url = fn (EventTransport $transport) => "/{$workspace->slug}/{$blog->slug}/publishing/transports/{$transport->id}/resume";
        $transport = $this->webhook($blog, ['status' => TransportStatus::Suspended]);
        $up = false;
        Http::fake(function () use (&$up) {
            return $up ? Http::response('ok', 200) : Http::failedConnection();
        });

        $this->actingAs($owner)->post($url($transport))->assertRedirect();
        $this->assertSame(TransportStatus::Suspended, $transport->refresh()->status);

        $up = true;
        $this->actingAs($owner)->post($url($transport))->assertRedirect();
        $this->assertSame(TransportStatus::Active, $transport->refresh()->status);

        $editor = $this->member($workspace, WorkspaceRole::Member, $blog, 'editor');
        $this->actingAs($editor)->post($url($transport))->assertForbidden();
    }

    public function test_a_transport_is_never_delivered_twice_at_the_same_time(): void
    {
        [, , $blog] = $this->tenant();
        $transport = $this->webhook($blog);
        $this->events($blog, 1);
        Http::fake();

        $lock = Cache::lock("transport:{$transport->id}", 300);
        $this->assertTrue($lock->get());

        DispatchEvents::dispatchSync($transport);
        Http::assertNothingSent();
        $this->assertSame(0, $transport->refresh()->last_dispatched_sequence);

        $lock->release();
        DispatchEvents::dispatchSync($transport);
        $this->assertSame(1, $transport->refresh()->last_dispatched_sequence);
    }

    public function test_a_run_starts_no_new_batch_after_its_time_budget(): void
    {
        [, , $blog] = $this->tenant();
        $transport = $this->webhook($blog);
        $this->events($blog, DispatchEvents::BATCH + 20);
        Http::fake();
        config(['sbblog.publishing.transport_time_budget_seconds' => 0]);

        DispatchEvents::dispatchSync($transport);
        $this->assertSame(DispatchEvents::BATCH, $transport->refresh()->last_dispatched_sequence);

        DispatchEvents::dispatchSync($transport);
        $this->assertSame(DispatchEvents::BATCH + 20, $transport->refresh()->last_dispatched_sequence);
    }

    public function test_the_job_dies_before_the_queue_could_hand_it_to_another_worker(): void
    {
        $job = new DispatchEvents(new EventTransport);

        $this->assertLessThan(config('queue.connections.redis.retry_after'), $job->timeout);
        $this->assertLessThan(config('queue.connections.database.retry_after'), $job->timeout);
        // The last batch may start just before the budget ends, and a webhook waits 10 s at most.
        $this->assertLessThan($job->timeout, config('sbblog.publishing.transport_time_budget_seconds') + 10);
    }

    public function test_old_delivery_attempts_are_pruned(): void
    {
        [, , $blog] = $this->tenant();
        $transport = $this->webhook($blog);
        $make = fn (int $daysAgo) => TransportDelivery::query()->forceCreate([
            'event_transport_id' => $transport->id, 'from_sequence' => 1, 'to_sequence' => 1, 'attempt' => 1,
            'succeeded' => true, 'duration_ms' => 5, 'created_at' => now()->subDays($daysAgo),
        ]);
        $old = $make(TransportDelivery::RETENTION_DAYS + 1);
        $recent = $make(1);

        $this->artisan('events:prune')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }

    public function test_the_dashboard_flags_suspended_transports(): void
    {
        [$owner, $workspace, $blog] = $this->tenant();
        $this->webhook($blog, ['status' => TransportStatus::Suspended]);
        $this->webhook($blog, ['status' => TransportStatus::Suspended, 'enabled' => false]);

        $this->actingAs($owner)->get("/{$workspace->slug}/{$blog->slug}")
            ->assertInertia(fn ($page) => $page->where('suspendedTransports', 1));

        $this->actingAs($owner)->get("/{$workspace->slug}/{$blog->slug}/publishing")
            ->assertInertia(fn ($page) => $page->where('transports.0.status', 'suspended')->where('defaultMaxAttempts', 2));
    }
}
