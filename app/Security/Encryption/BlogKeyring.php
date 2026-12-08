<?php

namespace App\Security\Encryption;

use Illuminate\Support\Facades\DB;

/**
 * Each blog's data keys (DEKs), stored only wrapped in `blog_keys` (ADR 0005).
 *
 * Unwrapped keys stay in this process's memory only: never in cache, Redis, logs or jobs. They
 * are wiped when the request or job ends (see AppServiceProvider). The active version is read
 * from the database on every encryption, so a rotation in another process is seen at once.
 */
class BlogKeyring
{
    public const KEY_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;

    /** @var array<string, string> Unwrapped keys by "blog:version". */
    private array $keys = [];

    public function __construct(private readonly KeyWrapper $wrapper) {}

    /**
     * The blog's active key, created on first use.
     *
     * @return array{int, string} Version and key.
     */
    public function active(string $blogId): array
    {
        $version = $this->activeVersion($blogId) ?? $this->create($blogId);

        return [$version, $this->key($blogId, $version)];
    }

    /**
     * A key by version, active or retired.
     *
     * @throws EncryptionFailed When the version doesn't exist (destroyed or never made).
     */
    public function key(string $blogId, int $version): string
    {
        $slot = "{$blogId}:{$version}";

        if (isset($this->keys[$slot])) {
            return $this->keys[$slot];
        }

        $row = DB::table('blog_keys')->where('blog_id', $blogId)->where('version', $version)->first(['wrapped_key', 'kek_version']);

        if ($row === null) {
            throw new EncryptionFailed("Key version {$version} of blog {$blogId} does not exist. It was destroyed or never created.");
        }

        return $this->keys[$slot] = $this->wrapper->unwrap((string) $row->wrapped_key, (int) $row->kek_version, $this->context($blogId, $version));
    }

    /**
     * Give the blog its first key if it has none.
     *
     * @return int The active version.
     */
    public function create(string $blogId): int
    {
        $this->insert($blogId, 1, ignoreExisting: true);

        return $this->activeVersion($blogId) ?? throw new EncryptionFailed("Blog {$blogId} has keys but none is active.");
    }

    /**
     * Add a new active version. The caller re-encrypts the blog's values, then retires the others.
     */
    public function rotate(string $blogId): int
    {
        $version = (int) DB::table('blog_keys')->where('blog_id', $blogId)->max('version') + 1;
        $this->insert($blogId, $version);

        return $version;
    }

    /**
     * Retire every version except the given one. Retired keys still decrypt until destroyed.
     */
    public function retireAllBut(string $blogId, int $version): int
    {
        return DB::table('blog_keys')->where('blog_id', $blogId)->where('version', '!=', $version)->whereNull('retired_at')->update(['retired_at' => now()]);
    }

    /**
     * Delete retired versions. Values still encrypted with them can never be read again.
     *
     * @param  list<int>  $versions
     */
    public function destroy(string $blogId, array $versions): int
    {
        foreach ($versions as $version) {
            $this->wipe("{$blogId}:{$version}");
        }

        return DB::table('blog_keys')->where('blog_id', $blogId)->whereIn('version', $versions)->whereNotNull('retired_at')->delete();
    }

    /**
     * @return list<int>
     */
    public function retiredVersions(string $blogId): array
    {
        return array_values(DB::table('blog_keys')->where('blog_id', $blogId)->whereNotNull('retired_at')->orderBy('version')->pluck('version')->map(fn ($v) => (int) $v)->all());
    }

    /**
     * Re-wrap every key still wrapped with an older master key version.
     */
    public function rewrap(): int
    {
        $current = $this->wrapper->currentVersion();
        $count = 0;

        DB::table('blog_keys')->where('kek_version', '!=', $current)->orderBy('id')->chunkById(200, function ($rows) use (&$count) {
            foreach ($rows as $row) {
                $context = $this->context((string) $row->blog_id, (int) $row->version);
                $key = $this->wrapper->unwrap((string) $row->wrapped_key, (int) $row->kek_version, $context);

                DB::table('blog_keys')->where('id', $row->id)->update([
                    'wrapped_key' => $this->wrapper->wrap($key, $context),
                    'kek_version' => $this->wrapper->currentVersion(),
                ]);
                sodium_memzero($key);
                $count++;
            }
        });

        return $count;
    }

    /**
     * Wipe every unwrapped key and the master key from memory.
     */
    public function flush(): void
    {
        foreach (array_keys($this->keys) as $slot) {
            $this->wipe($slot);
        }

        $this->wrapper->forget();
    }

    private function activeVersion(string $blogId): ?int
    {
        $version = DB::table('blog_keys')->where('blog_id', $blogId)->whereNull('retired_at')->max('version');

        return $version === null ? null : (int) $version;
    }

    private function insert(string $blogId, int $version, bool $ignoreExisting = false): void
    {
        $key = random_bytes(self::KEY_BYTES);
        $row = [
            'blog_id' => $blogId,
            'version' => $version,
            'wrapped_key' => $this->wrapper->wrap($key, $this->context($blogId, $version)),
            'kek_version' => $this->wrapper->currentVersion(),
            'created_at' => now(),
        ];
        sodium_memzero($key);

        $ignoreExisting ? DB::table('blog_keys')->insertOrIgnore($row) : DB::table('blog_keys')->insert($row);
    }

    private function context(string $blogId, int $version): string
    {
        return "{$blogId}\x1fv{$version}";
    }

    private function wipe(string $slot): void
    {
        if (isset($this->keys[$slot])) {
            // Detach first so the string has a single owner; sodium_memzero only wipes those.
            $key = $this->keys[$slot];
            unset($this->keys[$slot]);
            sodium_memzero($key);
        }
    }
}
