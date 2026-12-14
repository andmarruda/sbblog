<?php

namespace Tests\Feature\Publishing;

use App\Actions\Content\ArticleEditor;
use App\Enums\DeliveryMode;
use App\Enums\TransportDriver;
use App\Enums\TransportStatus;
use App\Enums\WorkspaceRole;
use App\Jobs\DispatchEvents;
use App\Models\Article;
use App\Models\Blog;
use App\Models\EventTransport;
use App\Models\Language;
use App\Models\User;
use App\Models\Workspace;
use App\Publishing\Cloudflare\R2Connector;
use App\Publishing\Kafka\KafkaClient;
use App\Publishing\Transports\CloudflareTransport;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\Fakes\FakeKafkaClient;
use Tests\Fakes\FakeR2Connector;
use Tests\TestCase;

/**
 * ADR 0002: each blog picks Cloudflare, Kafka or pull-only delivery.
 */
class DeliveryModesTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private FakeR2Connector $r2;

    private FakeKafkaClient $kafka;

    private const ACCOUNT = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedReferenceData();
        // The fakes never open sockets; this only lets example hosts pass the SSRF check.
        config(['sbblog.publishing.allow_private_webhooks' => true]);
        $this->r2 = new FakeR2Connector;
        $this->kafka = new FakeKafkaClient;
        $this->app->instance(R2Connector::class, $this->r2);
        $this->app->instance(KafkaClient::class, $this->kafka);
    }

    /**
     * @return array<string, string>
     */
    private function cloudflare(array $overrides = []): array
    {
        return [
            'mode' => 'cloudflare', 'account_id' => self::ACCOUNT, 'bucket' => 'blog-events',
            'jurisdiction' => 'none', 'access_key_id' => 'AKID', 'secret_access_key' => 'r2-secret', ...$overrides,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function kafkaSettings(array $overrides = []): array
    {
        return [
            'mode' => 'kafka', 'bootstrap_servers' => 'broker-1.example.com:9093,broker-2.example.com:9093',
            'security_protocol' => 'SASL_SSL', 'sasl_mechanism' => 'SCRAM-SHA-512', 'username' => 'blog',
            'password' => 'kafka-secret', 'topic' => 'sbblog.news.events', 'consumer_group' => 'news-frontend', ...$overrides,
        ];
    }

    private function createBlog(Workspace $workspace, $user, array $delivery, string $name = 'News')
    {
        return $this->actingAs($user)->post("/{$workspace->slug}/settings/blogs", [
            'name' => $name,
            'language_id' => Language::query()->where('code', 'pt-BR')->value('id'),
            'delivery' => $delivery,
        ]);
    }

    private function publish(Blog $blog, int $count): void
    {
        foreach (range(1, $count) as $i) {
            app(ArticleEditor::class)->publish(Article::factory()->for($blog)->create());
        }
    }

    public function test_a_new_blog_must_choose_how_its_frontend_receives_events(): void
    {
        [$owner, $workspace] = $this->tenant();

        $this->createBlog($workspace, $owner, [])->assertSessionHasErrors('delivery');
        $this->createBlog($workspace, $owner, ['mode' => 'carrier-pigeon'])->assertSessionHasErrors('delivery.mode');

        $this->createBlog($workspace, $owner, ['mode' => 'pull'])->assertRedirect("/{$workspace->slug}/news");

        $blog = Blog::query()->where('slug', 'news')->sole();
        $this->assertSame(DeliveryMode::Pull, $blog->delivery_mode);
        $this->assertSame(0, $blog->eventTransports()->count());
    }

    public function test_a_cloudflare_blog_is_probed_stored_encrypted_and_bootstrapped_in_r2(): void
    {
        [$owner, $workspace] = $this->tenant();

        $this->r2->reachable = false;
        $this->createBlog($workspace, $owner, $this->cloudflare())->assertSessionHasErrors('delivery.bucket');
        $this->assertSame(0, Blog::query()->where('slug', 'news')->count());

        $this->r2->reachable = true;
        $this->createBlog($workspace, $owner, $this->cloudflare())->assertRedirect("/{$workspace->slug}/news");

        $blog = Blog::query()->where('slug', 'news')->sole();
        $transport = $blog->eventTransports()->sole();
        $this->assertSame(DeliveryMode::Cloudflare, $blog->delivery_mode);
        $this->assertSame(TransportDriver::Cloudflare, $transport->driver);
        $this->assertSame('r2-secret', $transport->config['secret_access_key']);
        $this->assertNull($transport->config['jurisdiction']);
        $this->assertStringNotContainsString('r2-secret', (string) $transport->getRawOriginal('config'));

        // The Worker can bootstrap from R2 without calling the console.
        $latest = $this->r2->json('blog-events', "blogs/{$blog->id}/snapshots/latest.json");
        $this->assertSame(0, $latest['up_to_sequence']);
        $this->assertSame('gzip', $this->r2->objects['blog-events'][$latest['key']]['encoding']);
    }

    public function test_bad_cloudflare_and_kafka_settings_are_refused(): void
    {
        [$owner, $workspace] = $this->tenant();

        $this->createBlog($workspace, $owner, $this->cloudflare(['account_id' => 'not-an-account', 'bucket' => 'UPPER']))
            ->assertSessionHasErrors(['delivery.account_id', 'delivery.bucket']);
        $this->createBlog($workspace, $owner, $this->cloudflare(['secret_access_key' => '']))
            ->assertSessionHasErrors('delivery.secret_access_key');
        $this->createBlog($workspace, $owner, $this->kafkaSettings(['topic' => 'bad topic', 'password' => '']))
            ->assertSessionHasErrors(['delivery.topic', 'delivery.password']);

        config(['sbblog.publishing.allow_private_webhooks' => false]);
        $this->createBlog($workspace, $owner, $this->kafkaSettings(['bootstrap_servers' => '127.0.0.1:9092']))
            ->assertSessionHasErrors('delivery.bootstrap_servers');
        $this->createBlog($workspace, $owner, $this->kafkaSettings(['bootstrap_servers' => 'not a broker']))
            ->assertSessionHasErrors('delivery.bootstrap_servers');

        $this->assertSame(1, Blog::query()->count());
    }

    public function test_onboarding_can_start_on_kafka(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/onboarding', [
            'workspace_name' => 'Acme', 'blog_name' => 'Acme Blog',
            'language_id' => Language::query()->where('code', 'pt-BR')->value('id'),
            'delivery' => $this->kafkaSettings(),
        ])->assertRedirect('/acme/acme-blog');

        $blog = Blog::query()->where('slug', 'acme-blog')->sole();
        $this->assertSame(DeliveryMode::Kafka, $blog->delivery_mode);
        $this->assertSame('kafka-secret', $blog->eventTransports()->sole()->config['password']);
    }

    public function test_cloudflare_writes_each_event_once_as_an_immutable_object(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->cloudflare());
        $blog = Blog::query()->where('slug', 'news')->sole();
        $transport = $blog->eventTransports()->sole();
        $this->publish($blog, 3);

        DispatchEvents::dispatchSync($transport);

        $this->assertSame(3, $transport->refresh()->last_dispatched_sequence);
        foreach ([1, 2, 3] as $sequence) {
            $envelope = $this->r2->json('blog-events', CloudflareTransport::eventKey($blog->id, $sequence));
            $this->assertSame([$sequence, 'article.published'], [$envelope['sequence'], $envelope['type']]);
        }
        $this->assertSame(['sequence' => 3], $this->r2->json('blog-events', "blogs/{$blog->id}/head.json"));

        // A retried batch (position lost after a crash) rewrites nothing but the head.
        $puts = $this->r2->puts;
        $transport->forceFill(['last_dispatched_sequence' => 0])->save();
        DispatchEvents::dispatchSync($transport);
        $this->assertSame($puts + 1, $this->r2->puts);
    }

    public function test_r2_failures_follow_the_delivery_policy(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->cloudflare());
        $blog = Blog::query()->where('slug', 'news')->sole();
        $transport = $blog->eventTransports()->sole();
        $this->publish($blog, 1);
        $this->r2->failWrites = true;

        DispatchEvents::dispatchSync($transport);
        DispatchEvents::dispatchSync($transport);

        $transport->refresh();
        $this->assertSame(TransportStatus::Suspended, $transport->status);
        $this->assertSame(0, $transport->last_dispatched_sequence);
        $this->assertSame(503, $transport->deliveries()->latest('id')->value('http_status'));

        // Back up: the probe resumes from the same event.
        $this->r2->failWrites = false;
        $this->artisan('events:probe')->expectsOutputToContain('Resumed 1 transport(s).');
        $this->assertSame(1, $transport->refresh()->last_dispatched_sequence);
    }

    public function test_kafka_produces_one_message_per_event_keyed_by_blog_in_order(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->kafkaSettings());
        $blog = Blog::query()->where('slug', 'news')->sole();
        $this->publish($blog, 3);

        DispatchEvents::dispatchSync($blog->eventTransports()->sole());

        $this->assertSame([1, 2, 3], array_map(fn (array $message) => json_decode($message['value'], true)['sequence'], $this->kafka->messages));
        $this->assertSame([$blog->id], array_values(array_unique(array_column($this->kafka->messages, 'key'))));
        $this->assertSame([
            'sbblog-blog' => $blog->id, 'sbblog-sequence' => '3', 'sbblog-type' => 'article.published', 'sbblog-schema-version' => '1',
        ], $this->kafka->messages[2]['headers']);
        $this->assertSame('kafka-secret', end($this->kafka->configs)['password']);
    }

    public function test_a_rejected_kafka_batch_keeps_the_position(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->kafkaSettings());
        $blog = Blog::query()->where('slug', 'news')->sole();
        $transport = $blog->eventTransports()->sole();
        $this->publish($blog, 1);
        $this->kafka->failWith = 'Kafka rejected a message: Broker: Message size too large';

        DispatchEvents::dispatchSync($transport);

        $transport->refresh();
        $this->assertSame([0, 1], [$transport->last_dispatched_sequence, $transport->failed_attempts]);
        $this->assertStringContainsString('too large', (string) $transport->last_error);
    }

    public function test_changing_delivery_keeps_the_same_destination_and_restarts_a_new_one(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->cloudflare());
        $blog = Blog::query()->where('slug', 'news')->sole();
        $url = "/{$workspace->slug}/{$blog->slug}/publishing/delivery";
        $this->publish($blog, 2);
        $original = $blog->eventTransports()->sole();
        DispatchEvents::dispatchSync($original);

        // Same bucket, new key, blank secret: kept in place, position and secret preserved.
        $this->actingAs($owner)->put($url, ['delivery' => $this->cloudflare(['access_key_id' => 'AKID2', 'secret_access_key' => ''])])
            ->assertSessionHasNoErrors();
        $same = $blog->eventTransports()->sole();
        $this->assertSame([$original->id, 2, 'AKID2', 'r2-secret'], [$same->id, $same->last_dispatched_sequence, $same->config['access_key_id'], $same->config['secret_access_key']]);

        // Kafka is a new destination: its secret is required, and it starts after the latest event.
        $this->actingAs($owner)->put($url, ['delivery' => $this->kafkaSettings(['password' => ''])])->assertSessionHasErrors('delivery.password');
        $this->publish($blog, 1);
        $this->actingAs($owner)->put($url, ['delivery' => $this->kafkaSettings()])->assertSessionHasNoErrors();
        $kafka = $blog->eventTransports()->sole();
        $this->assertSame([TransportDriver::Kafka, 3], [$kafka->driver, $kafka->last_dispatched_sequence]);
        $this->assertSame(DeliveryMode::Kafka, $blog->refresh()->delivery_mode);

        $this->actingAs($owner)->put($url, ['delivery' => ['mode' => 'pull']])->assertSessionHasNoErrors();
        $this->assertSame(0, $blog->eventTransports()->count());
        $this->assertSame(DeliveryMode::Pull, $blog->refresh()->delivery_mode);

        $editor = $this->member($workspace, WorkspaceRole::Member, $blog, 'editor');
        $this->actingAs($editor)->put($url, ['delivery' => ['mode' => 'pull']])->assertForbidden();
    }

    public function test_removing_the_primary_transport_falls_back_to_pull(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->kafkaSettings());
        $blog = Blog::query()->where('slug', 'news')->sole();
        $transport = $blog->eventTransports()->sole();

        $this->actingAs($owner)->delete("/{$workspace->slug}/{$blog->slug}/publishing/transports/{$transport->id}")->assertRedirect();

        $this->assertSame(DeliveryMode::Pull, $blog->refresh()->delivery_mode);
    }

    public function test_testing_a_stream_probes_it_without_writing_an_event(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->kafkaSettings());
        $blog = Blog::query()->where('slug', 'news')->sole();
        $transport = $blog->eventTransports()->sole();

        $this->actingAs($owner)->post("/{$workspace->slug}/{$blog->slug}/publishing/transports/{$transport->id}/test")->assertRedirect();

        $this->assertSame([], $this->kafka->messages);
    }

    public function test_the_console_tracks_whether_the_consumer_keeps_up(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->cloudflare());
        $blog = Blog::query()->where('slug', 'news')->sole();
        $transport = $blog->eventTransports()->sole();
        $this->publish($blog, 3);
        DispatchEvents::dispatchSync($transport);
        $applied = fn (int $sequence) => $this->r2->objects['blog-events']["blogs/{$blog->id}/applied.json"] = ['body' => json_encode(['sequence' => $sequence]), 'type' => 'application/json', 'encoding' => null];

        $applied(1);
        $this->artisan('events:probe');
        $this->assertSame([1, 2], [$transport->refresh()->consumer_position, $transport->consumer_lag]);
        $this->assertFalse($transport->consumerStalled());

        // Stuck at 1 for longer than the threshold.
        $this->travel(31)->minutes();
        $this->artisan('events:probe');
        $this->assertTrue($transport->refresh()->consumerStalled());
        $this->actingAs($owner)->get("/{$workspace->slug}/{$blog->slug}")->assertInertia(fn ($page) => $page->where('stalledConsumers', 1));

        $applied(3);
        $this->artisan('events:probe');
        $this->assertSame(0, $transport->refresh()->consumer_lag);
        $this->assertFalse($transport->consumerStalled());
    }

    public function test_kafka_consumer_lag_needs_a_consumer_group(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->kafkaSettings(['consumer_group' => '']));
        $blog = Blog::query()->where('slug', 'news')->sole();
        $transport = $blog->eventTransports()->sole();
        $this->kafka->progress = ['position' => 10, 'lag' => 4];

        $this->artisan('events:probe');

        $this->assertNull($transport->refresh()->consumer_lag);
        $this->assertNotNull($transport->consumer_checked_at);
    }

    public function test_secrets_never_reach_the_browser(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->kafkaSettings());
        $blog = Blog::query()->where('slug', 'news')->sole();

        $response = $this->actingAs($owner)->get("/{$workspace->slug}/{$blog->slug}/publishing");

        $response->assertInertia(fn ($page) => $page
            ->where('delivery.mode', 'kafka')
            ->where('delivery.config.topic', 'sbblog.news.events')
            ->where('delivery.has_secret', true)
            ->missing('delivery.config.password'));
        $this->assertStringNotContainsString('kafka-secret', (string) $response->getContent());
    }

    public function test_a_blog_has_at_most_one_primary_transport(): void
    {
        [, , $blog] = $this->tenant();
        EventTransport::factory()->for($blog)->create(['driver' => TransportDriver::Kafka]);

        $this->expectException(UniqueConstraintViolationException::class);
        EventTransport::factory()->for($blog)->create(['driver' => TransportDriver::Cloudflare]);
    }
}
