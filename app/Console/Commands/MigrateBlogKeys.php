<?php

namespace App\Console\Commands;

use App\Security\Encryption\BlogSecrets;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sbblog:keys:migrate')]
#[Description('Give every blog its encryption key and move secrets still encrypted with APP_KEY to it (ADR 0005)')]
class MigrateBlogKeys extends Command
{
    public function handle(BlogSecrets $secrets): int
    {
        ['keys' => $keys, 'migrated' => $migrated, 'legacy_left' => $left] = $secrets->migrate();

        $this->info("Blog keys created: {$keys}. Values moved off APP_KEY: {$migrated}. Values left on APP_KEY: {$left}.");

        if ($left > 0) {
            $this->error('Some values could not be moved. Run the command again and check the log.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
