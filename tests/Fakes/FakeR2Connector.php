<?php

namespace Tests\Fakes;

use App\Publishing\Cloudflare\R2Bucket;
use App\Publishing\Cloudflare\R2Connector;
use App\Publishing\Transports\TransportFailed;

/**
 * An in-memory R2: one bucket per bucket name, with switches for reachability and failures.
 */
class FakeR2Connector extends R2Connector
{
    /** @var array<string, array<string, array{body: string, type: string, encoding: string|null}>> */
    public array $objects = [];

    public int $puts = 0;

    public bool $reachable = true;

    public bool $failWrites = false;

    /** @var list<array<string, mixed>> */
    public array $configs = [];

    public function bucket(array $config): R2Bucket
    {
        $this->configs[] = $config;
        $name = (string) ($config['bucket'] ?? '');
        $fake = $this;

        return new class($fake, $name) implements R2Bucket
        {
            public function __construct(private readonly FakeR2Connector $fake, private readonly string $name) {}

            public function exists(string $key): bool
            {
                return isset($this->fake->objects[$this->name][$key]);
            }

            public function put(string $key, string $body, string $contentType, ?string $contentEncoding = null): void
            {
                if ($this->fake->failWrites) {
                    throw new TransportFailed('R2 answered 503: unavailable', 503);
                }

                $this->fake->puts++;
                $this->fake->objects[$this->name][$key] = ['body' => $body, 'type' => $contentType, 'encoding' => $contentEncoding];
            }

            public function get(string $key): ?string
            {
                return $this->fake->objects[$this->name][$key]['body'] ?? null;
            }

            public function reachable(): bool
            {
                return $this->fake->reachable;
            }
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    public function json(string $bucket, string $key): ?array
    {
        $body = $this->objects[$bucket][$key]['body'] ?? null;

        return $body === null ? null : json_decode($body, true);
    }
}
