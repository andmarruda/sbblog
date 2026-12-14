<?php

namespace App\Publishing;

use App\Enums\DeliveryMode;

/**
 * A validated, probed delivery choice, ready to be stored on a blog (ADR 0002).
 */
final readonly class DeliverySetup
{
    /**
     * @param  array<string, string|null>  $config
     */
    public function __construct(
        public DeliveryMode $mode,
        public array $config = [],
    ) {}

    public static function pull(): self
    {
        return new self(DeliveryMode::Pull);
    }
}
