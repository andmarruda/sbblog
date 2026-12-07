<?php

namespace App\Console\Commands;

use App\Themes\RegisterTemplate;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('themes:register {manifest : Path to a template\'s sbblog.template.json}')]
#[Description('Add a template to the theme catalog, or a new version of it, from its manifest')]
class RegisterTheme extends Command
{
    private const MAX_BYTES = 262144;

    public function handle(RegisterTemplate $register): int
    {
        $path = (string) $this->argument('manifest');

        if (! is_file($path) || ! is_readable($path)) {
            $this->error("Cannot read {$path}.");

            return self::FAILURE;
        }

        if (filesize($path) > self::MAX_BYTES) {
            $this->error('The manifest is larger than 256 KB.');

            return self::FAILURE;
        }

        $manifest = json_decode((string) file_get_contents($path), true);

        if (! is_array($manifest)) {
            $this->error('The manifest is not a JSON object.');

            return self::FAILURE;
        }

        try {
            ['theme' => $theme, 'outcome' => $outcome] = $register->register($manifest);
        } catch (InvalidArgumentException $e) {
            $this->error('The manifest was not registered:');
            $this->line($e->getMessage());

            return self::FAILURE;
        }

        $this->info(match ($outcome) {
            'created' => "Registered {$theme->slug} {$theme->latest_version}.",
            'updated' => "Updated {$theme->slug} to {$theme->latest_version}. Blogs move to it with Upgrade.",
            'unchanged' => "{$theme->slug} {$theme->latest_version} is already registered.",
        });

        return self::SUCCESS;
    }
}
