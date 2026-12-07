<?php

namespace Tests\Feature\Themes;

use App\Models\AuditLog;
use App\Models\Theme;
use App\Publishing\SchemaValidator;
use App\Themes\RegisterTemplate;
use Database\Seeders\ThemeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegisterTemplateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function manifest(array $overrides = []): array
    {
        return array_merge([
            '$schema' => 'https://schemas.sbblog.dev/template.schema.json',
            'manifest_version' => 1,
            'slug' => 'paper',
            'name' => 'Paper',
            'description' => 'A quiet serif layout.',
            'package_name' => '@acme/sbblog-theme-paper',
            'version' => '1.0.0',
            'runtimes' => ['cloudflare-workers', 'node'],
            'core' => '^1.0.0',
            'fields' => [
                ['key' => 'primary_color', 'type' => 'color', 'label' => 'Primary color', 'default' => '#111111'],
                ['key' => 'layout', 'type' => 'select', 'label' => 'Layout', 'options' => ['list', 'grid'], 'default' => 'list'],
                ['key' => 'show_author', 'type' => 'boolean', 'label' => 'Show author', 'default' => true],
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function file(array $manifest): string
    {
        $path = tempnam(sys_get_temp_dir(), 'manifest');
        file_put_contents($path, json_encode($manifest));

        return $path;
    }

    public function test_registers_a_new_template(): void
    {
        $this->artisan('themes:register', ['manifest' => $this->file($this->manifest())])
            ->expectsOutputToContain('Registered paper 1.0.0.')
            ->assertSuccessful();

        $theme = Theme::query()->where('slug', 'paper')->sole();
        $this->assertSame('@acme/sbblog-theme-paper', $theme->package_name);
        $this->assertSame('1.0.0', $theme->latest_version);
        $this->assertCount(3, $theme->fields());
        $this->assertFalse($theme->is_premium);
        $this->assertTrue(AuditLog::query()->where('action', 'theme.registered')->exists());
    }

    public function test_a_higher_version_replaces_the_fields(): void
    {
        $register = app(RegisterTemplate::class);
        $register->register($this->manifest());

        $result = $register->register($this->manifest([
            'version' => '1.1.0',
            'fields' => [['key' => 'footer_text', 'type' => 'text', 'label' => 'Footer', 'default' => '']],
        ]));

        $this->assertSame('updated', $result['outcome']);
        $this->assertSame('1.1.0', $result['theme']->latest_version);
        $this->assertSame(['footer_text'], array_column($result['theme']->fields(), 'key'));
    }

    public function test_the_same_version_is_idempotent_but_immutable(): void
    {
        $register = app(RegisterTemplate::class);
        $register->register($this->manifest());

        $this->assertSame('unchanged', $register->register($this->manifest())['outcome']);
        $this->assertSame('updated', $register->register($this->manifest(['name' => 'Paper II']))['outcome']);

        $this->artisan('themes:register', ['manifest' => $this->file($this->manifest(['fields' => []]))])
            ->expectsOutputToContain('Raise the version')
            ->assertFailed();
    }

    public function test_refuses_an_older_version_or_another_package(): void
    {
        app(RegisterTemplate::class)->register($this->manifest(['version' => '2.0.0']));

        $this->artisan('themes:register', ['manifest' => $this->file($this->manifest(['version' => '1.9.9']))])
            ->expectsOutputToContain('older than the registered 2.0.0')
            ->assertFailed();

        $this->artisan('themes:register', ['manifest' => $this->file($this->manifest(['version' => '3.0.0', 'package_name' => '@evil/paper']))])
            ->expectsOutputToContain('belongs to @acme/sbblog-theme-paper')
            ->assertFailed();

        $this->assertSame('2.0.0', Theme::query()->where('slug', 'paper')->value('latest_version'));
    }

    public function test_rejects_invalid_manifests(): void
    {
        $invalid = [
            $this->manifest(['slug' => 'Not A Slug']),
            $this->manifest(['version' => 'latest']),
            $this->manifest(['runtimes' => []]),
            $this->manifest(['preview_url' => 'http://insecure.example']),
            $this->manifest(['fields' => [['key' => 'c', 'type' => 'color', 'label' => 'C', 'default' => 'red']]]),
            $this->manifest(['fields' => [['key' => 'x', 'type' => 'script', 'label' => 'X', 'default' => '']]]),
            $this->manifest(['fields' => [['key' => 's', 'type' => 'select', 'label' => 'S', 'options' => ['a'], 'default' => 'b']]]),
            $this->manifest(['fields' => [
                ['key' => 'd', 'type' => 'boolean', 'label' => 'D', 'default' => true],
                ['key' => 'd', 'type' => 'boolean', 'label' => 'D', 'default' => false],
            ]]),
            $this->manifest(['unexpected' => true]),
        ];

        foreach ($invalid as $i => $manifest) {
            $this->artisan('themes:register', ['manifest' => $this->file($manifest)])->assertFailed();
            $this->assertSame(0, Theme::query()->count(), "manifest #{$i}");
        }

        $this->artisan('themes:register', ['manifest' => '/nonexistent.json'])->assertFailed();
    }

    public function test_the_default_theme_fields_fit_the_manifest_schema(): void
    {
        $manifest = $this->manifest(['slug' => 'default', 'package_name' => '@sbblog/theme-default', 'fields' => ThemeSeeder::DEFAULT_FIELDS]);

        $this->assertSame([], app(SchemaValidator::class)->errors($manifest, RegisterTemplate::SCHEMA));
    }
}
