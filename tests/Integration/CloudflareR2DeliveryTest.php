<?php

namespace Tests\Integration;

use App\Enums\DeliveryMode;
use App\Enums\TransportStatus;
use App\Jobs\DispatchEvents;
use App\Publishing\Transports\CloudflareTransport;

/**
 * ADR 0002 Cloudflare delivery against a real S3 API (SeaweedFS standing in for R2). Covers the
 * bucket layout a Worker reads: immutable events, head, snapshots and applied.json.
 *
 * Not covered here: the R2 → Queue notification and the Worker itself, which only exist inside
 * Cloudflare (see docs/v2/integration-tests.md).
 */
class CloudflareR2DeliveryTest extends IntegrationTestCase
{
    public function test_a_new_blog_is_probed_and_bootstrapped_with_a_snapshot_in_the_bucket(): void
    {
        [$owner, $workspace] = $this->tenant();

        $this->createBlog($workspace, $owner, $this->cloudflare(['secret_access_key' => 'wrong-secret']), 'Bad Keys')
            ->assertSessionHasErrors('delivery.bucket');
        $this->createBlog($workspace, $owner, $this->cloudflare(['bucket' => 'no-such-bucket']), 'No Bucket')
            ->assertSessionHasErrors('delivery.bucket');

        $this->createBlog($workspace, $owner, $this->cloudflare(), 'Edge News')->assertSessionHasNoErrors();
        $blog = $this->blog('edge-news');
        $this->assertSame(DeliveryMode::Cloudflare, $blog->delivery_mode);

        $latest = json_decode((string) $this->r2Object("blogs/{$blog->id}/snapshots/latest.json"), true);
        $this->assertSame(0, $latest['up_to_sequence']);

        $snapshot = json_decode((string) gzdecode((string) $this->r2Object($latest['key'])), true);
        $this->assertIsArray($snapshot, 'The snapshot is gzipped JSON a Worker can read without the console.');
    }

    public function test_events_are_written_once_as_immutable_objects_with_a_head(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->cloudflare(), 'Immutable News')->assertSessionHasNoErrors();
        $blog = $this->blog('immutable-news');
        $transport = $blog->eventTransports()->sole();
        $this->publish($blog, 3);

        DispatchEvents::dispatchSync($transport);

        $this->assertSame(3, $transport->refresh()->last_dispatched_sequence);
        $this->assertCount(3, $this->r2Keys("blogs/{$blog->id}/events/"));
        $this->assertSame(['sequence' => 3], json_decode((string) $this->r2Object("blogs/{$blog->id}/head.json"), true));

        foreach ([1, 2, 3] as $sequence) {
            $envelope = json_decode((string) $this->r2Object(CloudflareTransport::eventKey($blog->id, $sequence)), true);
            $this->assertSame($sequence, $envelope['sequence']);
            $this->assertValidEnvelope($envelope);
        }

        // A retried batch (position lost after a crash) must not rewrite events, or the Worker
        // would be notified twice.
        $key = CloudflareTransport::eventKey($blog->id, 1);
        $before = $this->s3()->headObject(['Bucket' => self::env('IT_R2_BUCKET'), 'Key' => $key])['ETag'];
        sleep(1);
        $transport->forceFill(['last_dispatched_sequence' => 0])->save();
        DispatchEvents::dispatchSync($transport);
        $after = $this->s3()->headObject(['Bucket' => self::env('IT_R2_BUCKET'), 'Key' => $key]);

        $this->assertSame($before, $after['ETag']);
        $this->assertSame(3, $transport->refresh()->last_dispatched_sequence);
    }

    public function test_the_console_reads_the_workers_progress_from_applied_json(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->cloudflare(), 'Worker News')->assertSessionHasNoErrors();
        $blog = $this->blog('worker-news');
        $transport = $blog->eventTransports()->sole();
        $this->publish($blog, 4);
        DispatchEvents::dispatchSync($transport);

        // What the Worker writes after applying events.
        $this->s3()->putObject([
            'Bucket' => self::env('IT_R2_BUCKET'), 'Key' => "blogs/{$blog->id}/applied.json",
            'Body' => json_encode(['sequence' => 1]), 'ContentType' => 'application/json',
        ]);

        $this->artisan('events:probe')->assertSuccessful();
        $this->assertSame([1, 3], [$transport->refresh()->consumer_position, $transport->consumer_lag]);
    }

    public function test_revoked_credentials_follow_the_delivery_policy(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->cloudflare(), 'Revoked News')->assertSessionHasNoErrors();
        $blog = $this->blog('revoked-news');
        $transport = $blog->eventTransports()->sole();
        $this->publish($blog, 1);

        // As if the R2 token had been revoked in the Cloudflare dashboard.
        $transport->update(['config' => [...($transport->config ?? []), 'secret_access_key' => 'revoked']]);

        DispatchEvents::dispatchSync($transport);
        DispatchEvents::dispatchSync($transport);

        $transport->refresh();
        $this->assertSame(TransportStatus::Suspended, $transport->status);
        $this->assertSame(0, $transport->last_dispatched_sequence);
        $this->assertSame(403, $transport->deliveries()->latest('id')->value('http_status'));
        $this->assertSame([], $this->r2Keys("blogs/{$blog->id}/events/"));
    }
}
