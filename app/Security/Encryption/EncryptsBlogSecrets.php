<?php

namespace App\Security\Encryption;

use App\Casts\BlogEncryptedArray;
use LogicException;

/**
 * For models with BlogEncryptedArray columns: holds new values in memory and encrypts them with
 * the blog's key right before the row is written, once its id and blog_id are set.
 *
 * Hooked into save() rather than the `saving` event so saveQuietly() is covered too.
 *
 * @see BlogEncryptedArray
 */
trait EncryptsBlogSecrets
{
    /** @var array<string, array<string, mixed>> */
    private array $pendingBlogSecrets = [];

    /**
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        $this->encryptPendingBlogSecrets();

        return parent::save($options);
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public function queueBlogSecret(string $key, array $value): void
    {
        $this->pendingBlogSecrets[$key] = $value;
    }

    public function hasPendingBlogSecret(string $key): bool
    {
        return array_key_exists($key, $this->pendingBlogSecrets);
    }

    /**
     * @return array<string, mixed>
     */
    public function pendingBlogSecret(string $key): array
    {
        return $this->pendingBlogSecrets[$key];
    }

    public function forgetPendingBlogSecret(string $key): void
    {
        unset($this->pendingBlogSecrets[$key]);
    }

    /**
     * Write the column again with the blog's active key, even if the value didn't change (an
     * unchanged value isn't dirty, so save() would skip it). Used by rotation and migration.
     *
     * @return bool Whether there was a value to re-encrypt.
     */
    public function reencryptBlogSecret(string $key): bool
    {
        $value = $this->getAttribute($key);

        if ($value === null) {
            return false;
        }

        $stored = app(BlogCipher::class)->encrypt((string) $this->getAttribute('blog_id'), $this->getTable(), $key, (string) $this->getKey(), (string) json_encode($value));
        $this->newQueryWithoutScopes()->whereKey($this->getKey())->toBase()->update([$key => $stored]);
        $this->attributes[$key] = $stored;
        $this->syncOriginalAttribute($key);

        return true;
    }

    private function encryptPendingBlogSecrets(): void
    {
        if ($this->pendingBlogSecrets === []) {
            return;
        }

        if ($this->getKey() === null) {
            $this->setAttribute($this->getKeyName(), $this->newUniqueId());
        }

        $blogId = $this->getAttribute('blog_id');

        if (! is_string($blogId) || $blogId === '') {
            throw new LogicException(static::class.' needs a blog_id before its secrets can be encrypted.');
        }

        $cipher = app(BlogCipher::class);

        foreach ($this->pendingBlogSecrets as $key => $value) {
            $this->attributes[$key] = $cipher->encrypt($blogId, $this->getTable(), $key, (string) $this->getKey(), (string) json_encode($value));
        }

        $this->pendingBlogSecrets = [];
    }
}
