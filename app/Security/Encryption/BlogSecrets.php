<?php

namespace App\Security\Encryption;

use App\Models\Blog;
use App\Models\EventTransport;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Every column encrypted with a blog's key, and the operations that walk them: migration from
 * APP_KEY, key rotation, and the check before retired keys are destroyed (ADR 0005).
 */
class BlogSecrets
{
    /**
     * Models with BlogEncryptedArray columns. A new per-blog secret column is added here.
     *
     * @var array<class-string<Model>, list<string>>
     */
    public const COLUMNS = [
        EventTransport::class => ['config'],
    ];

    public function __construct(private readonly BlogKeyring $keyring) {}

    /**
     * Give every blog a key and re-encrypt values still on APP_KEY.
     *
     * @return array{keys: int, migrated: int, legacy_left: int}
     */
    public function migrate(): array
    {
        $keys = 0;
        Blog::query()->withTrashed()->whereNotIn('id', DB::table('blog_keys')->select('blog_id'))->select('id')->each(function (Blog $blog) use (&$keys) {
            $this->keyring->create($blog->id);
            $keys++;
        });

        $migrated = 0;
        $this->each(function (Model $model, string $column, ?string $raw) use (&$migrated) {
            if ($raw !== null && BlogCipher::version($raw) === null && $model instanceof HasBlogSecrets) {
                $model->reencryptBlogSecret($column);
                $migrated++;
            }
        });

        return ['keys' => $keys, 'migrated' => $migrated, 'legacy_left' => $this->legacyCount()];
    }

    /**
     * Values not yet in the per-blog format.
     */
    public function legacyCount(): int
    {
        $count = 0;
        $this->each(function (Model $model, string $column, ?string $raw) use (&$count) {
            $count += $raw !== null && BlogCipher::version($raw) === null ? 1 : 0;
        });

        return $count;
    }

    /**
     * New key version, every value re-encrypted with it, older versions retired.
     *
     * @return array{version: int, reencrypted: int}
     */
    public function rotate(Blog $blog): array
    {
        return DB::transaction(function () use ($blog) {
            Blog::query()->withTrashed()->whereKey($blog->id)->lockForUpdate()->first();
            $version = $this->keyring->rotate($blog->id);

            $count = 0;
            $this->each(function (Model $model, string $column) use (&$count) {
                $count += $model instanceof HasBlogSecrets && $model->reencryptBlogSecret($column) ? 1 : 0;
            }, $blog->id);

            $this->keyring->retireAllBut($blog->id, $version);

            return ['version' => $version, 'reencrypted' => $count];
        });
    }

    /**
     * Destroy retired key versions that no stored value uses any more.
     *
     * @return array{destroyed: list<int>, in_use: list<int>}
     */
    public function destroyRetired(Blog $blog): array
    {
        $retired = $this->keyring->retiredVersions($blog->id);
        $used = [];
        $this->each(function (Model $model, string $column, ?string $raw) use (&$used) {
            $version = BlogCipher::version($raw);
            if ($version !== null) {
                $used[$version] = true;
            }
        }, $blog->id);

        $inUse = array_values(array_filter($retired, fn (int $version) => isset($used[$version])));
        $unused = array_values(array_diff($retired, $inUse));
        $this->keyring->destroy($blog->id, $unused);

        return ['destroyed' => $unused, 'in_use' => $inUse];
    }

    /**
     * @param  callable(Model, string, string|null): void  $callback  Model, column, raw stored value.
     */
    private function each(callable $callback, ?string $blogId = null): void
    {
        foreach (self::COLUMNS as $class => $columns) {
            $query = $class::query()->when($blogId !== null, fn ($query) => $query->where('blog_id', $blogId));

            if (method_exists($class, 'bootSoftDeletes')) {
                $query->withoutGlobalScopes();
            }

            $query->lazyById(200)->each(function (Model $model) use ($callback, $columns) {
                foreach ($columns as $column) {
                    $raw = $model->getRawOriginal($column);
                    $callback($model, $column, is_string($raw) ? $raw : null);
                }
            });
        }
    }
}
