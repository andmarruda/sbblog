<?php

namespace App\Publishing\Transports;

use App\Models\EventTransport;

/**
 * Pushes envelopes (resources/schemas/events/envelope.schema.json) somewhere. Must throw on failure
 * so the dispatcher keeps its position and retries (ADR 0001).
 */
interface Transport
{
    /**
     * @param  list<array<string, mixed>>  $envelopes
     * @return int|null The destination's status code, when it has one (HTTP).
     *
     * @throws TransportFailed
     */
    public function send(EventTransport $transport, array $envelopes): ?int;

    /**
     * Whether the destination accepts writes right now, without sending any event. Used to
     * resume a suspended transport.
     */
    public function probe(EventTransport $transport): bool;
}
