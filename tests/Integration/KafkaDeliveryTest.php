<?php

namespace Tests\Integration;

use App\Enums\DeliveryMode;
use App\Enums\TransportDriver;
use App\Jobs\DispatchEvents;
use App\Models\Blog;
use App\Models\EventTransport;
use App\Publishing\Kafka\KafkaClient;

/**
 * ADR 0002 against a real Kafka broker (apache/kafka, KRaft): the console's producer, a real
 * consumer on the frontend's side, PLAINTEXT and SASL.
 */
class KafkaDeliveryTest extends IntegrationTestCase
{
    public function test_a_blog_on_a_real_broker_receives_every_event_once_in_order(): void
    {
        [$owner, $workspace] = $this->tenant();
        $this->createBlog($workspace, $owner, $this->kafkaPlaintext(), 'Kafka News')->assertSessionHasNoErrors();
        $blog = $this->blog('kafka-news');
        $transport = $blog->eventTransports()->sole();
        $this->assertSame([DeliveryMode::Kafka, TransportDriver::Kafka], [$blog->delivery_mode, $transport->driver]);

        $this->publish($blog, 5);
        DispatchEvents::dispatchSync($transport);

        $this->assertSame(5, $transport->refresh()->last_dispatched_sequence);
        $this->assertSame(0, $transport->failed_attempts);

        $messages = $this->consumeKafka('sbblog.it.events', $blog->id, 5);

        $this->assertSame([1, 2, 3, 4, 5], array_map(fn (array $m) => $m['value']['sequence'], $messages), 'In order, no gaps, no duplicates.');
        $this->assertCount(1, array_unique(array_column($messages, 'partition')), 'Keyed by blog: one partition keeps the order.');

        $last = end($messages);
        $this->assertSame($blog->id, $last['headers']['sbblog-blog']);
        $this->assertSame('5', $last['headers']['sbblog-sequence']);
        $this->assertSame('article.published', $last['headers']['sbblog-type']);

        foreach ($messages as $message) {
            $this->assertValidEnvelope($message['value']);
        }
    }

    public function test_sasl_authentication_works_and_a_wrong_password_is_refused_before_saving(): void
    {
        [$owner, $workspace] = $this->tenant();

        $this->createBlog($workspace, $owner, $this->kafkaSasl(['password' => 'wrong']), 'Wrong Password')
            ->assertSessionHasErrors('delivery.bootstrap_servers');
        $this->assertSame(0, Blog::query()->where('slug', 'wrong-password')->count());

        $this->createBlog($workspace, $owner, $this->kafkaSasl(), 'Sasl News')->assertSessionHasNoErrors();
        $blog = $this->blog('sasl-news');
        $transport = $blog->eventTransports()->sole();

        // The password is stored encrypted with the blog's key (ADR 0005).
        $this->assertStringNotContainsString(self::env('IT_KAFKA_SASL_PASSWORD'), (string) $transport->getRawOriginal('config'));

        $this->publish($blog, 2);
        DispatchEvents::dispatchSync($transport);

        $this->assertSame(2, $transport->refresh()->last_dispatched_sequence);
        $this->assertSame([1, 2], array_map(fn (array $m) => $m['value']['sequence'], $this->consumeKafka('sbblog.it.sasl', $blog->id, 2)));
    }

    public function test_a_topic_that_does_not_exist_is_refused(): void
    {
        [$owner, $workspace] = $this->tenant();

        // The broker runs with auto.create.topics.enable=false, like managed providers.
        $this->createBlog($workspace, $owner, $this->kafkaPlaintext('sbblog.it.missing'), 'Missing Topic')
            ->assertSessionHasErrors('delivery.bootstrap_servers');
    }

    public function test_the_console_reads_the_frontends_consumer_lag(): void
    {
        [$owner, $workspace] = $this->tenant();
        $group = 'it-frontend-'.bin2hex(random_bytes(4));
        $this->createBlog($workspace, $owner, $this->kafkaPlaintext('sbblog.it.order', ['consumer_group' => $group]), 'Lag News')
            ->assertSessionHasNoErrors();
        $blog = $this->blog('lag-news');
        $transport = $blog->eventTransports()->sole();
        $this->publish($blog, 3);
        DispatchEvents::dispatchSync($transport);

        $client = app(KafkaClient::class);

        // The group has not read anything yet: everything on the topic is lag.
        $before = $client->consumerProgress($transport->config ?? []);
        $this->assertNotNull($before);
        $this->assertGreaterThanOrEqual(3, $before['lag']);

        // The frontend reads the topic and commits.
        $this->consumeKafka('sbblog.it.order', $blog->id, 3, $group, commit: true);

        $after = $client->consumerProgress($transport->config ?? []);
        $this->assertSame(0, $after['lag'] ?? null);

        $this->artisan('events:probe')->assertSuccessful();
        $this->assertSame(0, $transport->refresh()->consumer_lag);
    }

    public function test_an_unreachable_broker_keeps_the_position_and_records_the_error(): void
    {
        [, , $blog] = $this->tenant();
        $this->publish($blog, 1);

        // Saved directly: the console's probe would refuse this broker.
        $transport = EventTransport::factory()->for($blog)->create([
            'driver' => TransportDriver::Kafka,
            'config' => ['bootstrap_servers' => 'kafka:19999', 'security_protocol' => 'PLAINTEXT', 'topic' => 'sbblog.it.events'],
        ]);

        DispatchEvents::dispatchSync($transport);

        $transport->refresh();
        $this->assertSame(0, $transport->last_dispatched_sequence);
        $this->assertSame(1, $transport->failed_attempts);
        $this->assertNotEmpty($transport->last_error);
    }
}
