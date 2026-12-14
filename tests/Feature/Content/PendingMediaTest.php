<?php

namespace Tests\Feature\Content;

use App\Jobs\ProcessMedia;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * ADR 0003: an image whose job was lost with Redis gets its variants on the next sweep.
 */
class PendingMediaTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedReferenceData();
    }

    public function test_the_sweep_requeues_recent_images_without_variants(): void
    {
        Queue::fake();
        [, , $blog] = $this->tenant();
        [, , $noConvert] = $this->tenant();
        $noConvert->update(['autoconvert_webp' => false]);
        $media = fn (array $attributes, $owner = null) => Media::factory()->for($owner ?? $blog)->create($attributes);

        $lost = $media(['created_at' => now()->subMinutes(30)]);
        $media(['created_at' => now()->subMinutes(2)]);                                    // its own job may still run
        $media(['created_at' => now()->subDays(8)]);                                       // too old to retry
        $media(['created_at' => now()->subMinutes(30), 'variants' => ['webp' => 'x.webp']]); // done
        $media(['created_at' => now()->subMinutes(30), 'variants' => []]);                 // unreadable, given up
        $media(['created_at' => now()->subMinutes(30), 'mime_type' => 'image/gif']);      // never converted
        $media(['created_at' => now()->subMinutes(30)], $noConvert);                       // blog opted out

        $this->artisan('media:process-pending')->expectsOutput('Queued 1 image(s).');

        Queue::assertPushed(ProcessMedia::class, 1);
        Queue::assertPushed(ProcessMedia::class, fn (ProcessMedia $job) => $job->media->is($lost));
    }

    public function test_an_unreadable_image_is_marked_done_so_it_is_not_retried(): void
    {
        Storage::fake('public');
        [, , $blog] = $this->tenant();
        $media = Media::factory()->for($blog)->create();
        Storage::disk('public')->put($media->path, 'not an image');

        ProcessMedia::dispatchSync($media);

        $this->assertSame([], $media->refresh()->variants);
    }
}
