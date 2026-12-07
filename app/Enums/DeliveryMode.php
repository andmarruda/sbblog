<?php

namespace App\Enums;

/**
 * How a blog's frontend receives its events, chosen when the blog is created (ADR 0002).
 */
enum DeliveryMode: string
{
    case Cloudflare = 'cloudflare';
    case Kafka = 'kafka';

    /** No push transport: the frontend calls /api/sync. */
    case Pull = 'pull';

    /**
     * The driver of the blog's primary transport, if it has one.
     */
    public function driver(): ?TransportDriver
    {
        return match ($this) {
            self::Cloudflare => TransportDriver::Cloudflare,
            self::Kafka => TransportDriver::Kafka,
            self::Pull => null,
        };
    }
}
