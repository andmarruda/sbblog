<?php

namespace App\Publishing\Cloudflare;

use App\Publishing\Transports\TransportFailed;

/**
 * The few object operations the Cloudflare transport needs. Failures throw TransportFailed so
 * the delivery policy (ADR 0001) applies.
 */
interface R2Bucket
{
    /** @throws TransportFailed */
    public function exists(string $key): bool;

    /** @throws TransportFailed */
    public function put(string $key, string $body, string $contentType, ?string $contentEncoding = null): void;

    /** @throws TransportFailed */
    public function get(string $key): ?string;

    /** Whether the bucket exists and these credentials can reach it. */
    public function reachable(): bool;
}
