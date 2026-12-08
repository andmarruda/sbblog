<?php

namespace App\Security\Encryption;

use SensitiveParameter;

/**
 * Wraps blog keys with the master key from config('sbblog.encryption'), separate from APP_KEY.
 * XChaCha20-Poly1305 with a random nonce; the context and the master key version are the
 * associated data, so a wrapped key only unwraps for the blog and version it was made for.
 */
class MasterKeyWrapper implements KeyWrapper
{
    /** @var array<int, string> Loaded master keys by version. */
    private array $keys = [];

    public function currentVersion(): int
    {
        return max(1, (int) config('sbblog.encryption.master_key_version', 1));
    }

    public function wrap(#[SensitiveParameter] string $key, string $context): string
    {
        $version = $this->currentVersion();
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $sealed = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($key, $this->associatedData($context, $version), $nonce, $this->key($version));

        return base64_encode($nonce.$sealed);
    }

    public function unwrap(string $wrapped, int $version, string $context): string
    {
        $raw = base64_decode($wrapped, true);

        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            throw new EncryptionFailed('A wrapped blog key is malformed.');
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $sealed = substr($raw, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $key = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($sealed, $this->associatedData($context, $version), $nonce, $this->key($version));

        if ($key === false) {
            throw new EncryptionFailed("A blog key could not be unwrapped with master key version {$version}.");
        }

        return $key;
    }

    public function forget(): void
    {
        foreach ($this->keys as &$key) {
            sodium_memzero($key);
        }
        unset($key);
        $this->keys = [];
    }

    private function associatedData(string $context, int $version): string
    {
        return "sbblog-dek\x1f{$context}\x1fkek{$version}";
    }

    private function key(int $version): string
    {
        if (isset($this->keys[$version])) {
            return $this->keys[$version];
        }

        $slot = match ($version) {
            $this->currentVersion() => '',
            (int) config('sbblog.encryption.previous_master_key_version') => 'previous_',
            default => throw new EncryptionFailed("Master key version {$version} is not configured. Set it as SBBLOG_PREVIOUS_MASTER_KEY to read it."),
        };

        return $this->keys[$version] = $this->load($slot);
    }

    private function load(string $slot): string
    {
        $value = config("sbblog.encryption.{$slot}master_key");
        $file = config("sbblog.encryption.{$slot}master_key_file");

        if (is_string($file) && $file !== '') {
            if (! is_readable($file)) {
                throw new EncryptionFailed("The master key file {$file} can't be read.");
            }
            $value = file_get_contents($file);
        }

        $encoded = trim((string) $value);
        $key = base64_decode(str_starts_with($encoded, 'base64:') ? substr($encoded, 7) : $encoded, true);

        if ($encoded === '' || $key === false || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            $name = 'SBBLOG_'.strtoupper($slot).'MASTER_KEY';

            throw new EncryptionFailed("{$name} (or {$name}_FILE) must hold 32 random bytes in base64. Generate one with: openssl rand -base64 32");
        }

        return $key;
    }
}
