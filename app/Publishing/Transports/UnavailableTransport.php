<?php

namespace App\Publishing\Transports;

use App\Models\EventTransport;

/**
 * Kafka, NATS and Redis need client libraries this installation doesn't ship yet.
 */
class UnavailableTransport implements Transport
{
    public function send(EventTransport $transport, array $envelopes): ?int
    {
        throw new TransportFailed("The {$transport->driver->value} driver is not available in this installation yet.");
    }

    public function probe(EventTransport $transport): bool
    {
        return false;
    }
}
