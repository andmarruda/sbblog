<?php

namespace App\Casts;

use App\Security\Encryption\BlogCipher;
use App\Security\Encryption\HasBlogSecrets;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use LogicException;

/**
 * An array encrypted with its blog's key (ADR 0005). The model must implement HasBlogSecrets (with
 * the EncryptsBlogSecrets trait) and have a `blog_id`.
 *
 * Encryption happens when the model is saved: only then are its id and blog known. Values
 * written with APP_KEY before this cast existed are still read (see sbblog:keys:migrate).
 *
 * @implements CastsAttributes<array<string, mixed>|null, array<string, mixed>|null>
 */
class BlogEncryptedArray implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        $model = $this->guard($model);

        if ($model->hasPendingBlogSecret($key)) {
            return $model->pendingBlogSecret($key);
        }

        if ($value === null) {
            return null;
        }

        $json = BlogCipher::version((string) $value) === null
            ? Crypt::decryptString((string) $value)
            : app(BlogCipher::class)->decrypt((string) ($attributes['blog_id'] ?? ''), $model->getTable(), $key, (string) $model->getKey(), (string) $value);

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, string|null>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        $model = $this->guard($model);

        if ($value === null) {
            $model->forgetPendingBlogSecret($key);

            return [$key => null];
        }

        $model->queueBlogSecret($key, $value);

        return [$key => BlogCipher::PENDING];
    }

    private function guard(Model $model): Model&HasBlogSecrets
    {
        if (! $model instanceof HasBlogSecrets) {
            throw new LogicException($model::class.' must implement '.HasBlogSecrets::class.' to use '.self::class.'.');
        }

        return $model;
    }
}
