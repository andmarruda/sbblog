<?php

namespace App\Publishing\Kafka;

use App\Publishing\Transports\TransportFailed;

/**
 * The Kafka operations the transport needs, behind an interface so tests don't need a broker.
 */
interface KafkaClient
{
    /**
     * Produces the messages in order and returns only once the cluster confirmed every one.
     *
     * @param  array<string, mixed>  $config
     * @param  list<array{key: string, value: string, headers: array<string, string>}>  $messages
     *
     * @throws TransportFailed
     */
    public function produce(array $config, array $messages): void;

    /**
     * Whether the cluster answers and the topic exists.
     *
     * @param  array<string, mixed>  $config
     */
    public function reachable(array $config): bool;

    /**
     * The configured consumer group's committed position and lag over the topic, or null when
     * no group is configured or it can't be read.
     *
     * @param  array<string, mixed>  $config
     * @return array{position: int, lag: int}|null
     */
    public function consumerProgress(array $config): ?array;
}
