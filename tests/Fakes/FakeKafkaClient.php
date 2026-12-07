<?php

namespace Tests\Fakes;

use App\Publishing\Kafka\KafkaClient;
use App\Publishing\Transports\TransportFailed;

class FakeKafkaClient implements KafkaClient
{
    /** @var list<array{key: string, value: string, headers: array<string, string>}> */
    public array $messages = [];

    public bool $reachable = true;

    public ?string $failWith = null;

    /** @var array{position: int, lag: int}|null */
    public ?array $progress = null;

    /** @var list<array<string, mixed>> */
    public array $configs = [];

    public function produce(array $config, array $messages): void
    {
        $this->configs[] = $config;

        if ($this->failWith !== null) {
            throw new TransportFailed($this->failWith);
        }

        array_push($this->messages, ...$messages);
    }

    public function reachable(array $config): bool
    {
        $this->configs[] = $config;

        return $this->reachable;
    }

    public function consumerProgress(array $config): ?array
    {
        return ($config['consumer_group'] ?? null) === null ? null : $this->progress;
    }
}
