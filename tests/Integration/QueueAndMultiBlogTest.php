<?php

namespace Tests\Integration;

use App\Enums\DeliveryMode;
use App\Models\EventTransport;
use App\Models\Frontend;
use App\Support\SyncToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

/**
 * The production path (scheduler → Redis queue → worker) and the "one console, many blogs in
 * different places" promise of ADR 0002, end to end against every real service at once.
 */
class QueueAndMultiBlogTest extends IntegrationTestCase
{
    public function test_delivery_jobs_go_through_redis_and_a_worker_like_in_production(): void
    {
        $this->resetSink();
        Redis::connection()->flushdb();
        config(['queue.default' => 'redis']);

        [, , $blog] = $this->tenant();
        $transport = EventTransport::factory()->for($blog)->create(['config' => ['url' => $this->sinkUrl(), 'secret' => 'queue-secret']]);
        $this->publish($blog, 2);

        // What the scheduler runs every minute.
        $this->artisan('events:dispatch')->assertSuccessful();
        $this->assertSame(1, Queue::connection('redis')->size('default'), 'One job per transport that is behind, on Redis.');
        $this->assertSame(0, $transport->refresh()->last_dispatched_sequence, 'Nothing is sent until a worker runs.');

        // What Horizon's workers run.
        Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'default', '--once' => true, '--stop-when-empty' => true]);

        $this->assertSame(0, Queue::connection('redis')->size('default'));
        $this->assertSame(2, $transport->refresh()->last_dispatched_sequence);
        $this->assertCount(1, $this->sinkRequests());
    }

    public function test_one_console_feeds_five_blogs_in_different_places_without_mixing_them(): void
    {
        $this->resetSink();
        [$owner, $workspace] = $this->tenant();

        $this->createBlog($workspace, $owner, $this->kafkaPlaintext(), 'Blog Vercel')->assertSessionHasNoErrors();
        $this->createBlog($workspace, $owner, $this->kafkaSasl(), 'Blog Confluent')->assertSessionHasNoErrors();
        $this->createBlog($workspace, $owner, $this->cloudflare(), 'Blog Workers')->assertSessionHasNoErrors();
        $this->createBlog($workspace, $owner, ['mode' => 'pull'], 'Blog Webhook')->assertSessionHasNoErrors();
        $this->createBlog($workspace, $owner, ['mode' => 'pull'], 'Blog Pull')->assertSessionHasNoErrors();

        $vercel = $this->blog('blog-vercel');
        $confluent = $this->blog('blog-confluent');
        $workers = $this->blog('blog-workers');
        $webhook = $this->blog('blog-webhook');
        $pull = $this->blog('blog-pull');

        $this->assertSame(
            [DeliveryMode::Kafka, DeliveryMode::Kafka, DeliveryMode::Cloudflare, DeliveryMode::Pull, DeliveryMode::Pull],
            [$vercel->delivery_mode, $confluent->delivery_mode, $workers->delivery_mode, $webhook->delivery_mode, $pull->delivery_mode],
        );

        // A pull blog can still push to a webhook as an extra destination.
        EventTransport::factory()->for($webhook)->create(['config' => ['url' => $this->sinkUrl(), 'secret' => 'hook']]);
        $token = SyncToken::generate();
        Frontend::factory()->for($pull)->create(['sync_token_hash' => SyncToken::hash($token)]);

        // Different amounts per blog, so a mix-up shows in the counts.
        $this->publish($vercel, 1);
        $this->publish($confluent, 2);
        $this->publish($workers, 3);
        $this->publish($webhook, 4);
        $this->publish($pull, 5);

        // One scheduler tick delivers every blog to its own destination.
        $this->artisan('events:dispatch')->assertSuccessful();

        $this->assertSame([1], array_map(fn (array $m) => $m['value']['sequence'], $this->consumeKafka('sbblog.it.events', $vercel->id, 1)));
        $this->assertSame([1, 2], array_map(fn (array $m) => $m['value']['sequence'], $this->consumeKafka('sbblog.it.sasl', $confluent->id, 2)));
        $this->assertCount(3, $this->r2Keys("blogs/{$workers->id}/events/"));

        $hooks = $this->sinkRequests();
        $this->assertSame([$webhook->id], array_values(array_unique(array_map(fn (array $r) => $r['headers']['x-sbblog-blog'], $hooks))));
        $this->assertCount(4, array_merge(...array_map(fn (array $r) => json_decode($r['body'], true)['events'], $hooks)));

        $synced = $this->withToken($token)->getJson('/api/sync')->assertOk();
        $synced->assertJsonPath('blog_id', $pull->id)->assertJsonCount(5, 'events');

        // Nothing leaked across blogs: no blog's events reached another blog's destination.
        $this->assertSame([], $this->consumeKafka('sbblog.it.events', $confluent->id, 0));
        $this->assertSame([], $this->r2Keys("blogs/{$vercel->id}/"));
    }
}
