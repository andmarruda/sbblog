<?php

namespace Tests\Integration;

use App\Enums\TransportStatus;
use App\Jobs\DispatchEvents;
use App\Models\EventTransport;

/**
 * Webhooks over real HTTP to a receiver container: signature, failure policy and recovery.
 */
class WebhookDeliveryTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->resetSink();
    }

    public function test_batches_arrive_signed_and_verifiable_by_the_receiver(): void
    {
        [, , $blog] = $this->tenant();
        $transport = EventTransport::factory()->for($blog)->create(['config' => ['url' => $this->sinkUrl(), 'secret' => 'it-secret']]);
        $this->publish($blog, 3);

        DispatchEvents::dispatchSync($transport);

        $this->assertSame(3, $transport->refresh()->last_dispatched_sequence);
        $requests = $this->sinkRequests();
        $this->assertNotEmpty($requests);

        $sequences = [];
        foreach ($requests as $request) {
            // What a receiver must do: HMAC of the raw body with the shared secret.
            $this->assertSame('sha256='.hash_hmac('sha256', $request['body'], 'it-secret'), $request['headers']['x-sbblog-signature']);
            $this->assertSame($blog->id, $request['headers']['x-sbblog-blog']);

            foreach (json_decode($request['body'], true)['events'] as $envelope) {
                $this->assertValidEnvelope($envelope);
                $sequences[] = $envelope['sequence'];
            }
        }

        $this->assertSame([1, 2, 3], $sequences);
    }

    public function test_a_failing_receiver_is_suspended_and_resumed_by_the_probe(): void
    {
        [, , $blog] = $this->tenant();
        $transport = EventTransport::factory()->for($blog)->create(['config' => ['url' => $this->sinkUrl(), 'secret' => 'it-secret']]);
        $this->publish($blog, 2);
        $this->sinkAnswers(500);

        // Past the backoff between attempts (ADR 0001), like the scheduler minutes later.
        DispatchEvents::dispatchSync($transport);
        $this->assertSame(500, $transport->deliveries()->latest('id')->value('http_status'));
        $this->travel(10)->minutes();
        DispatchEvents::dispatchSync($transport->refresh());

        $transport->refresh();
        $this->assertSame(TransportStatus::Suspended, $transport->status);
        $this->assertSame(0, $transport->last_dispatched_sequence);
        $this->assertSame(500, $transport->deliveries()->latest('id')->value('http_status'));

        // The receiver is back: the probe resumes from the same event, nothing is lost.
        $this->resetSink(200);
        $this->artisan('events:probe')->assertSuccessful();

        $this->assertSame(TransportStatus::Active, $transport->refresh()->status);
        $this->assertSame(2, $transport->last_dispatched_sequence);
        $delivered = array_merge(...array_map(fn (array $r) => json_decode($r['body'], true)['events'], $this->sinkRequests()));
        $this->assertSame([1, 2], array_column($delivered, 'sequence'));
    }
}
