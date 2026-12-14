<?php

namespace App\Publishing\Transports;

use App\Models\EventTransport;

/**
 * Transports that can tell whether the consumer behind them keeps up: the signal a producer
 * otherwise never gets from a queue or a stream (ADR 0002).
 */
interface TracksConsumer
{
    /**
     * @return array{position: int, lag: int}|null Null when it can't be read.
     */
    public function consumerProgress(EventTransport $transport): ?array;
}
