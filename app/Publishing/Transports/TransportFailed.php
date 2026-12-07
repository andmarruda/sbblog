<?php

namespace App\Publishing\Transports;

use RuntimeException;

class TransportFailed extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
