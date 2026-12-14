<?php

namespace App\Publishing\Transports;

use App\Models\EventTransport;
use App\Publishing\Kafka\KafkaClient;

/**
 * One message per event, keyed by the blog so a blog's events share a partition and stay in
 * order (ADR 0002). Consumers deduplicate on the sbblog-blog and sbblog-sequence headers.
 */
class KafkaTransport implements TracksConsumer, Transport
{
    public function __construct(private readonly KafkaClient $client) {}

    public function send(EventTransport $transport, array $envelopes): ?int
    {
        $messages = array_map(fn (array $envelope) => [
            'key' => $transport->blog_id,
            'value' => (string) json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'headers' => [
                'sbblog-blog' => $transport->blog_id,
                'sbblog-sequence' => (string) $envelope['sequence'],
                'sbblog-type' => (string) $envelope['type'],
                'sbblog-schema-version' => (string) $envelope['schema_version'],
            ],
        ], $envelopes);

        $this->client->produce($transport->config ?? [], $messages);

        return null;
    }

    public function probe(EventTransport $transport): bool
    {
        return $this->client->reachable($transport->config ?? []);
    }

    public function consumerProgress(EventTransport $transport): ?array
    {
        return $this->client->consumerProgress($transport->config ?? []);
    }
}
