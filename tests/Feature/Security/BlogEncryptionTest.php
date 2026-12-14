<?php

namespace Tests\Feature\Security;

use App\Actions\Blogs\CreateBlog;
use App\Models\Blog;
use App\Models\EventTransport;
use App\Models\Language;
use App\Models\User;
use App\Models\Workspace;
use App\Security\Encryption\BlogCipher;
use App\Security\Encryption\BlogKeyring;
use App\Security\Encryption\BlogSecrets;
use App\Security\Encryption\EncryptionFailed;
use App\Security\Encryption\KeyWrapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use ReflectionProperty;
use Tests\TestCase;

/**
 * ADR 0005: blog secrets are encrypted with a key per blog, wrapped by a master key that is not
 * APP_KEY, and bound to the blog, table, column and row they were written for.
 */
class BlogEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private function raw(EventTransport $transport): string
    {
        return (string) DB::table('event_transports')->where('id', $transport->id)->value('config');
    }

    private function forgetKeys(): void
    {
        app(BlogKeyring::class)->flush();
    }

    public function test_secrets_are_stored_with_the_blog_key_and_read_back(): void
    {
        $transport = EventTransport::factory()->create(['config' => ['url' => 'https://example.com/hook', 'secret' => 'shh']]);

        $raw = $this->raw($transport);
        $this->assertStringStartsWith('sbk1:1:', $raw);
        $this->assertStringNotContainsString('shh', $raw);
        $this->assertNull(rescue(fn () => Crypt::decryptString($raw), report: false), 'APP_KEY cannot read it');

        $this->forgetKeys();
        $this->assertSame('shh', EventTransport::query()->findOrFail($transport->id)->config['secret'] ?? null);
        $this->assertSame(1, DB::table('blog_keys')->where('blog_id', $transport->blog_id)->count());
    }

    public function test_save_quietly_and_updates_encrypt_too(): void
    {
        $transport = EventTransport::factory()->create();
        $transport->config = ['secret' => 'quiet'];
        $transport->saveQuietly();
        $this->assertStringStartsWith('sbk1:', $this->raw($transport));

        $transport->update(['config' => ['secret' => 'updated']]);
        $this->assertSame('updated', $transport->fresh()?->config['secret'] ?? null);
        $this->assertStringNotContainsString(BlogCipher::PENDING, $this->raw($transport));
    }

    public function test_a_value_moved_to_another_row_or_blog_does_not_decrypt(): void
    {
        $a = EventTransport::factory()->create(['config' => ['secret' => 'a']]);
        $sameBlog = EventTransport::factory()->create(['blog_id' => $a->blog_id]);
        $otherBlog = EventTransport::factory()->create();

        foreach ([$sameBlog, $otherBlog] as $target) {
            DB::table('event_transports')->where('id', $target->id)->update(['config' => $this->raw($a)]);
            $this->forgetKeys();

            $this->expectExceptionThrown(fn () => EventTransport::query()->findOrFail($target->id)->config);
        }
    }

    public function test_new_blogs_get_their_key_at_creation(): void
    {
        $owner = User::factory()->create();
        $workspace = Workspace::factory()->for($owner, 'owner')->create();
        $blog = app(CreateBlog::class)->handle($workspace, $owner, 'Keys', Language::factory()->create()->id);

        $row = DB::table('blog_keys')->where('blog_id', $blog->id)->sole();
        $this->assertSame(1, (int) $row->version);
        $this->assertSame(1, (int) $row->kek_version);
        $this->assertNull($row->retired_at);
    }

    public function test_migrate_moves_app_key_values_and_creates_missing_keys(): void
    {
        $transport = EventTransport::factory()->create();
        DB::table('blog_keys')->delete();
        DB::table('event_transports')->where('id', $transport->id)->update(['config' => Crypt::encryptString((string) json_encode(['secret' => 'legacy']))]);
        $this->forgetKeys();

        $this->assertSame('legacy', EventTransport::query()->findOrFail($transport->id)->config['secret'] ?? null, 'still readable before migrating');

        $this->artisan('sbblog:keys:migrate')
            ->expectsOutputToContain('Values moved off APP_KEY: 1. Values left on APP_KEY: 0.')
            ->assertSuccessful();

        $this->assertStringStartsWith('sbk1:1:', $this->raw($transport));
        $this->forgetKeys();
        $this->assertSame('legacy', EventTransport::query()->findOrFail($transport->id)->config['secret'] ?? null);
        $this->artisan('sbblog:keys:migrate')->expectsOutputToContain('Blog keys created: 0. Values moved off APP_KEY: 0.')->assertSuccessful();
    }

    public function test_rotation_reencrypts_retires_and_destroys_the_old_key(): void
    {
        $transport = EventTransport::factory()->create(['config' => ['secret' => 'rotate-me']]);
        $blog = Blog::query()->findOrFail($transport->blog_id);
        $before = $this->raw($transport);

        $this->artisan('sbblog:keys:rotate', ['blog' => $blog->id, '--destroy-retired' => true])
            ->expectsOutputToContain('key version 2 is active. Values re-encrypted: 1.')
            ->expectsOutputToContain('Destroyed versions: 1.')
            ->assertSuccessful();

        $this->assertStringStartsWith('sbk1:2:', $this->raw($transport));
        $this->assertSame([2], DB::table('blog_keys')->where('blog_id', $blog->id)->pluck('version')->map(fn ($v) => (int) $v)->all());

        $this->forgetKeys();
        $this->assertSame('rotate-me', EventTransport::query()->findOrFail($transport->id)->config['secret'] ?? null);

        // The old ciphertext (e.g. in a backup) can no longer be read.
        DB::table('event_transports')->where('id', $transport->id)->update(['config' => $before]);
        $this->expectExceptionThrown(fn () => EventTransport::query()->findOrFail($transport->id)->config);
    }

    public function test_a_retired_key_still_in_use_is_kept(): void
    {
        $transport = EventTransport::factory()->create(['config' => ['secret' => 'x']]);
        $blog = Blog::query()->findOrFail($transport->blog_id);
        $old = $this->raw($transport);
        $secrets = app(BlogSecrets::class);

        $secrets->rotate($blog);
        // A write with the old key that landed between rotation and cleanup.
        DB::table('event_transports')->where('id', $transport->id)->update(['config' => $old]);

        $this->assertSame(['destroyed' => [], 'in_use' => [1]], $secrets->destroyRetired($blog));
        $this->forgetKeys();
        $this->assertSame('x', EventTransport::query()->findOrFail($transport->id)->config['secret'] ?? null);
    }

    public function test_master_key_rotation_rewraps_blog_keys(): void
    {
        $transport = EventTransport::factory()->create(['config' => ['secret' => 'kek']]);
        $old = config('sbblog.encryption.master_key');

        config([
            'sbblog.encryption.master_key' => base64_encode(random_bytes(32)),
            'sbblog.encryption.master_key_version' => 2,
            'sbblog.encryption.previous_master_key' => $old,
            'sbblog.encryption.previous_master_key_version' => 1,
        ]);
        $this->forgetKeys();

        $this->artisan('sbblog:keys:rewrap')->expectsOutputToContain('master key version 2: 1.')->assertSuccessful();
        $this->assertSame(2, (int) DB::table('blog_keys')->where('blog_id', $transport->blog_id)->value('kek_version'));

        config(['sbblog.encryption.previous_master_key' => null, 'sbblog.encryption.previous_master_key_version' => 0]);
        $this->forgetKeys();
        $this->assertSame('kek', EventTransport::query()->findOrFail($transport->id)->config['secret'] ?? null);
    }

    public function test_a_wrapped_key_moved_to_another_blog_does_not_unwrap(): void
    {
        $a = EventTransport::factory()->create();
        $b = EventTransport::factory()->create();
        $wrapped = DB::table('blog_keys')->where('blog_id', $a->blog_id)->value('wrapped_key');
        DB::table('blog_keys')->where('blog_id', $b->blog_id)->update(['wrapped_key' => $wrapped]);
        $this->forgetKeys();

        $this->expectExceptionThrown(fn () => EventTransport::query()->findOrFail($b->id)->config);
    }

    public function test_the_master_key_is_required_and_is_not_app_key(): void
    {
        config(['sbblog.encryption.master_key' => null, 'sbblog.encryption.master_key_file' => null]);
        $this->forgetKeys();

        try {
            EventTransport::factory()->create();
            $this->fail('Expected EncryptionFailed.');
        } catch (EncryptionFailed $e) {
            $this->assertStringContainsString('SBBLOG_MASTER_KEY', $e->getMessage());
        }

        config(['sbblog.encryption.master_key' => 'too-short']);
        $this->forgetKeys();
        $this->expectExceptionThrown(fn () => app(KeyWrapper::class)->wrap('x', 'y'));
    }

    public function test_the_master_key_can_come_from_a_file(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'kek');
        file_put_contents($file, config('sbblog.encryption.master_key')."\n");
        config(['sbblog.encryption.master_key' => null, 'sbblog.encryption.master_key_file' => $file]);
        $this->forgetKeys();

        $transport = EventTransport::factory()->create(['config' => ['secret' => 'file']]);
        $this->forgetKeys();
        $this->assertSame('file', EventTransport::query()->findOrFail($transport->id)->config['secret'] ?? null);
        unlink($file);
    }

    public function test_deleting_the_blog_row_destroys_its_keys(): void
    {
        $transport = EventTransport::factory()->create();
        $blog = Blog::query()->findOrFail($transport->blog_id);

        $blog->delete();
        $this->assertTrue(DB::table('blog_keys')->where('blog_id', $blog->id)->exists(), 'soft delete keeps them for restore');

        $blog->forceDelete();
        $this->assertFalse(DB::table('blog_keys')->where('blog_id', $blog->id)->exists());
    }

    public function test_keys_are_wiped_from_memory_after_each_job(): void
    {
        $transport = EventTransport::factory()->create();
        $keyring = app(BlogKeyring::class);
        $keyring->key($transport->blog_id, 1);
        $keys = new ReflectionProperty(BlogKeyring::class, 'keys');
        $this->assertNotEmpty($keys->getValue($keyring));

        event(new JobProcessed('sync', new SyncJob(app(), '{}', 'sync', 'default')));

        $this->assertSame([], $keys->getValue($keyring));
    }

    private function expectExceptionThrown(callable $callback): void
    {
        try {
            $callback();
        } catch (EncryptionFailed) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected EncryptionFailed.');
    }
}
