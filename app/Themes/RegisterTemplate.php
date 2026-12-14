<?php

namespace App\Themes;

use App\Models\Theme;
use App\Publishing\SchemaValidator;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Adds a template to the theme catalog, or a new version of one, from its manifest
 * (resources/schemas/template.schema.json, ADR 0004).
 *
 * A version is immutable: re-registering the same version may only change the name, description
 * and preview; changing the fields needs a higher version. Blogs move to it with "upgrade".
 */
class RegisterTemplate
{
    public const SCHEMA = 'template.schema.json';

    public function __construct(
        private readonly SchemaValidator $schemas,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<array-key, mixed>  $manifest
     * @return array{theme: Theme, outcome: 'created'|'updated'|'unchanged'}
     *
     * @throws InvalidArgumentException With every problem found, one per line.
     */
    public function register(array $manifest): array
    {
        $this->check($manifest);

        /** @var array{slug: string, name: string, package_name: string, version: string, fields: list<array<string, mixed>>, description?: string, preview_url?: string} $manifest */
        return DB::transaction(function () use ($manifest) {
            $theme = Theme::query()->where('slug', $manifest['slug'])->lockForUpdate()->first();
            $details = [
                'name' => $manifest['name'],
                'description' => $manifest['description'] ?? null,
                'preview_url' => $manifest['preview_url'] ?? null,
            ];

            if ($theme === null) {
                $theme = Theme::query()->create($details + [
                    'slug' => $manifest['slug'],
                    'package_name' => $manifest['package_name'],
                    'latest_version' => $manifest['version'],
                    'config_schema' => $manifest['fields'],
                    'is_premium' => false,
                    'price_cents' => 0,
                    'currency' => 'USD',
                ]);
                $this->audit->record('theme.registered', $theme, ['slug' => $theme->slug, 'version' => $manifest['version']]);

                return ['theme' => $theme, 'outcome' => 'created'];
            }

            if ($theme->package_name !== $manifest['package_name']) {
                throw new InvalidArgumentException("The slug \"{$theme->slug}\" belongs to {$theme->package_name}. Pick another slug.");
            }

            $comparison = version_compare($manifest['version'], (string) $theme->latest_version);

            if ($comparison < 0) {
                throw new InvalidArgumentException("Version {$manifest['version']} is older than the registered {$theme->latest_version}.");
            }

            if ($comparison === 0 && $theme->fields() != $manifest['fields']) {
                throw new InvalidArgumentException("Version {$theme->latest_version} is already registered with other fields. Raise the version to change them.");
            }

            $from = $theme->latest_version;
            $theme->fill($comparison === 0 ? $details : $details + ['latest_version' => $manifest['version'], 'config_schema' => $manifest['fields']]);

            if (! $theme->isDirty()) {
                return ['theme' => $theme, 'outcome' => 'unchanged'];
            }

            $theme->save();
            $this->audit->record('theme.registered', $theme, ['slug' => $theme->slug, 'from' => $from, 'version' => $manifest['version']]);

            return ['theme' => $theme, 'outcome' => 'updated'];
        });
    }

    /**
     * @param  array<array-key, mixed>  $manifest
     *
     * @throws InvalidArgumentException
     */
    private function check(array $manifest): void
    {
        $errors = $this->schemas->errors($manifest, self::SCHEMA);

        if ($errors === []) {
            /** @var list<array{key: string, type: string, default: mixed, options?: list<string>}> $fields */
            $fields = $manifest['fields'];
            $keys = array_column($fields, 'key');

            foreach (array_unique(array_diff_assoc($keys, array_unique($keys))) as $key) {
                $errors[] = "Field \"{$key}\" is declared more than once.";
            }

            foreach ($fields as $field) {
                if ($field['type'] === 'select' && ! in_array($field['default'], $field['options'] ?? [], true)) {
                    $errors[] = "The default of \"{$field['key']}\" is not one of its options.";
                }
            }
        }

        if ($errors !== []) {
            throw new InvalidArgumentException(implode("\n", $errors));
        }
    }
}
