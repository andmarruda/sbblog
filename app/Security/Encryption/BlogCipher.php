<?php

namespace App\Security\Encryption;

use SensitiveParameter;

/**
 * Encrypts a blog's secrets with the blog's own key (ADR 0005).
 *
 * Stored as `sbk1:{key version}:{base64(nonce ‖ ciphertext)}`, XChaCha20-Poly1305. The blog,
 * table, column and row are associated data: a value copied to another blog, row or column
 * fails to decrypt instead of being accepted.
 */
class BlogCipher
{
    public const PREFIX = 'sbk1';

    /** Held in an attribute until save() encrypts the real value; never written to the database. */
    public const PENDING = 'sbk1:pending';

    public function __construct(private readonly BlogKeyring $keyring) {}

    public function encrypt(string $blogId, string $table, string $column, string $rowId, #[SensitiveParameter] string $plaintext): string
    {
        [$version, $key] = $this->keyring->active($blogId);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $sealed = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $this->associatedData($blogId, $table, $column, $rowId, $version), $nonce, $key);

        return self::PREFIX.":{$version}:".base64_encode($nonce.$sealed);
    }

    /**
     * @throws EncryptionFailed
     */
    public function decrypt(string $blogId, string $table, string $column, string $rowId, string $stored): string
    {
        $version = self::version($stored);
        $raw = base64_decode((string) substr($stored, strpos($stored, ':', strlen(self::PREFIX) + 1) + 1), true);

        if ($version === null || $raw === false || strlen($raw) <= SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            throw new EncryptionFailed("{$table}.{$column} of {$rowId} is not a valid blog-encrypted value.");
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $sealed = substr($raw, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($sealed, $this->associatedData($blogId, $table, $column, $rowId, $version), $nonce, $this->keyring->key($blogId, $version));

        if ($plaintext === false) {
            throw new EncryptionFailed("{$table}.{$column} of {$rowId} failed to decrypt: it was altered or does not belong to this blog, row and column.");
        }

        return $plaintext;
    }

    /**
     * The key version of a stored value, or null when it isn't in this format (e.g. legacy APP_KEY).
     */
    public static function version(?string $stored): ?int
    {
        if ($stored === null || preg_match('/^'.self::PREFIX.':(\d{1,9}):/', $stored, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
    }

    private function associatedData(string $blogId, string $table, string $column, string $rowId, int $version): string
    {
        return implode("\x1f", [self::PREFIX, $blogId, $table, $column, $rowId, "v{$version}"]);
    }
}
