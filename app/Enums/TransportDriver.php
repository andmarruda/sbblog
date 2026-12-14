<?php

namespace App\Enums;

enum TransportDriver: string
{
    case Webhook = 'webhook';

    /** R2 objects + Cloudflare Queue notifications, for Workers frontends (ADR 0002). */
    case Cloudflare = 'cloudflare';

    /** One ordered stream per blog, for frontends anywhere else (ADR 0002). */
    case Kafka = 'kafka';
}
