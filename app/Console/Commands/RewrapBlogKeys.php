<?php

namespace App\Console\Commands;

use App\Security\Encryption\BlogKeyring;
use App\Security\Encryption\KeyWrapper;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sbblog:keys:rewrap')]
#[Description('Re-wrap every blog key with the current master key, after a master key rotation (ADR 0005)')]
class RewrapBlogKeys extends Command
{
    public function handle(BlogKeyring $keyring, KeyWrapper $wrapper): int
    {
        $count = $keyring->rewrap();

        $this->info("Blog keys re-wrapped with master key version {$wrapper->currentVersion()}: {$count}.");
        $this->line('Once this reports 0, remove SBBLOG_PREVIOUS_MASTER_KEY.');

        return self::SUCCESS;
    }
}
