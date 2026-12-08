<?php

namespace App\Console\Commands;

use App\Models\Blog;
use App\Security\Encryption\BlogSecrets;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('sbblog:keys:rotate {blog : Blog id, or workspace-slug/blog-slug} {--destroy-retired : Then delete the old key versions no value uses}')]
#[Description('Give a blog a new encryption key and re-encrypt its secrets with it (ADR 0005)')]
class RotateBlogKey extends Command
{
    public function handle(BlogSecrets $secrets): int
    {
        $blog = $this->blog((string) $this->argument('blog'));

        if ($blog === null) {
            $this->error('No blog matches '.$this->argument('blog').'.');

            return self::FAILURE;
        }

        ['version' => $version, 'reencrypted' => $count] = $secrets->rotate($blog);
        $this->info("{$blog->name}: key version {$version} is active. Values re-encrypted: {$count}.");

        if ($this->option('destroy-retired')) {
            ['destroyed' => $destroyed, 'in_use' => $inUse] = $secrets->destroyRetired($blog);
            $this->info('Destroyed versions: '.($destroyed === [] ? 'none' : implode(', ', $destroyed)).'.');

            if ($inUse !== []) {
                $this->warn('Kept, still in use: '.implode(', ', $inUse).'. Run the command again.');
            }
        }

        return self::SUCCESS;
    }

    private function blog(string $reference): ?Blog
    {
        if (Str::isUuid($reference)) {
            return Blog::query()->withTrashed()->find($reference);
        }

        [$workspace, $slug] = array_pad(explode('/', $reference, 2), 2, '');

        return Blog::query()->withTrashed()->where('slug', $slug)->whereHas('workspace', fn ($query) => $query->where('slug', $workspace))->first();
    }
}
