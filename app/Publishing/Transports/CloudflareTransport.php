<?php

namespace App\Publishing\Transports;

use App\Models\EventTransport;
use App\Publishing\Cloudflare\R2Bucket;
use App\Publishing\Cloudflare\R2Connector;

/**
 * Writes each event as an immutable R2 object; an R2 event notification puts the key on a
 * Cloudflare Queue for the blog's Worker (ADR 0002). Bucket layout:
 *
 *   blogs/{blog_id}/events/{sequence:012d}.json   one envelope
 *   blogs/{blog_id}/head.json                     {"sequence": N}
 *   blogs/{blog_id}/snapshots/{up_to:012d}.json.gz
 *   blogs/{blog_id}/snapshots/latest.json         {"up_to_sequence": N, "key": "..."}
 *   blogs/{blog_id}/applied.json                  written by the Worker
 */
class CloudflareTransport implements TracksConsumer, Transport
{
    public function __construct(private readonly R2Connector $connector) {}

    public static function eventKey(string $blogId, int $sequence): string
    {
        return sprintf('blogs/%s/events/%012d.json', $blogId, $sequence);
    }

    public function send(EventTransport $transport, array $envelopes): ?int
    {
        $bucket = $this->bucket($transport);
        $last = null;

        foreach ($envelopes as $envelope) {
            $key = self::eventKey($transport->blog_id, (int) $envelope['sequence']);

            // Objects never change: a retried batch skips what is already there, so the
            // Worker gets no second notification for it.
            if (! $bucket->exists($key)) {
                $bucket->put($key, self::json($envelope), 'application/json');
            }

            $last = (int) $envelope['sequence'];
        }

        if ($last !== null) {
            $bucket->put("blogs/{$transport->blog_id}/head.json", self::json(['sequence' => $last]), 'application/json');
        }

        return null;
    }

    public function probe(EventTransport $transport): bool
    {
        return $this->bucket($transport)->reachable();
    }

    public function consumerProgress(EventTransport $transport): ?array
    {
        try {
            $applied = $this->bucket($transport)->get("blogs/{$transport->blog_id}/applied.json");
        } catch (TransportFailed) {
            return null;
        }

        $position = $applied === null ? 0 : (int) (json_decode($applied, true)['sequence'] ?? 0);

        return ['position' => $position, 'lag' => max(0, $transport->last_dispatched_sequence - $position)];
    }

    /**
     * Lets a new Worker bootstrap from R2 without calling the console.
     *
     * @throws TransportFailed
     */
    public function mirrorSnapshot(EventTransport $transport, int $upToSequence, string $gzippedJson): void
    {
        $bucket = $this->bucket($transport);
        $key = sprintf('blogs/%s/snapshots/%012d.json.gz', $transport->blog_id, $upToSequence);

        $bucket->put($key, $gzippedJson, 'application/json', 'gzip');
        $bucket->put("blogs/{$transport->blog_id}/snapshots/latest.json", self::json(['up_to_sequence' => $upToSequence, 'key' => $key]), 'application/json');
    }

    private function bucket(EventTransport $transport): R2Bucket
    {
        return $this->connector->bucket($transport->config ?? []);
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
