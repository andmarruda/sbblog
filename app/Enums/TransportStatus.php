<?php

namespace App\Enums;

enum TransportStatus: string
{
    case Active = 'active';

    /** Out of attempts: only probed until the destination answers again (ADR 0001). */
    case Suspended = 'suspended';
}
