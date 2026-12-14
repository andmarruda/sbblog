<?php

namespace App\Security\Encryption;

/**
 * A model with columns encrypted with its blog's key. Implemented by EncryptsBlogSecrets.
 */
interface HasBlogSecrets
{
    /**
     * @param  array<string, mixed>  $value
     */
    public function queueBlogSecret(string $key, array $value): void;

    public function hasPendingBlogSecret(string $key): bool;

    /**
     * @return array<string, mixed>
     */
    public function pendingBlogSecret(string $key): array;

    public function forgetPendingBlogSecret(string $key): void;

    public function reencryptBlogSecret(string $key): bool;
}
