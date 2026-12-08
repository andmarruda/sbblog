<?php

namespace App\Actions\Blogs;

use App\Enums\CommentPolicy;
use App\Models\Blog;
use App\Models\User;
use App\Models\Workspace;
use App\Publishing\DeliverySetup;
use App\Security\Encryption\BlogKeyring;
use App\Support\AuditLogger;
use App\Support\Slug;
use Illuminate\Support\Facades\DB;

class CreateBlog
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ConfigureDelivery $configureDelivery,
        private readonly BlogKeyring $keyring,
    ) {}

    /**
     * @param  DeliverySetup|null  $delivery  Already validated and probed (ConfigureDelivery::prepare); null keeps pull-only.
     */
    public function handle(Workspace $workspace, User $creator, string $name, string $languageId, ?string $slug = null, ?DeliverySetup $delivery = null): Blog
    {
        return DB::transaction(function () use ($workspace, $creator, $name, $languageId, $slug, $delivery) {
            $blog = $workspace->blogs()->create([
                'name' => $name,
                'slug' => $slug ?? self::suggestSlug($workspace, $name),
                'title' => $name,
                'default_language_id' => $languageId,
                'comment_policy' => CommentPolicy::Moderated,
                'autoconvert_webp' => true,
            ]);

            $blog->languages()->attach($languageId);
            $this->keyring->create($blog->id);

            $this->audit->record('blog.created', $blog, blog: $blog, actor: $creator);

            if ($delivery !== null) {
                $this->configureDelivery->apply($blog, $delivery, $creator);
            }

            return $blog;
        });
    }

    public static function suggestSlug(Workspace $workspace, string $name): string
    {
        return Slug::unique(
            $name,
            fn (string $slug) => $workspace->blogs()->withTrashed()->where('slug', $slug)->exists(),
        );
    }
}
