<?php

namespace App\Security\Encryption;

/**
 * Wraps and unwraps blog data keys with the master key (the KEK). A KMS can implement this later
 * without schema changes (ADR 0005).
 */
interface KeyWrapper
{
    /**
     * Version of the key new wraps use.
     */
    public function currentVersion(): int;

    /**
     * @param  string  $context  Binds the wrapped key to its owner, e.g. blog and key version.
     */
    public function wrap(string $key, string $context): string;

    /**
     * @throws EncryptionFailed When the key version is unknown or the wrapped key was altered.
     */
    public function unwrap(string $wrapped, int $version, string $context): string;

    /**
     * Wipe anything held in memory.
     */
    public function forget(): void;
}
