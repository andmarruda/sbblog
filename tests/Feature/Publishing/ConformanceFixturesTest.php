<?php

namespace Tests\Feature\Publishing;

use App\Enums\IntegrationScope;
use App\Models\Article;
use App\Models\AuthorProfile;
use App\Models\Blog;
use App\Models\BlogTheme;
use App\Models\Category;
use App\Models\Comment;
use App\Models\Integration;
use App\Models\Tag;
use App\Publishing\BlogState;
use App\Publishing\EventRecorder;
use App\Publishing\Events;
use App\Publishing\Events\PublishableEvent;
use App\Publishing\SchemaValidator;
use Faker\Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

/**
 * The conformance fixtures in resources/conformance (ADR 0004): a snapshot, the events delivered
 * after it (with a stale event, a duplicate and an unknown type) and the state a frontend must
 * end with. They are built from the real event classes, so they can't drift from the schemas.
 *
 * Regenerate after a payload change: SBBLOG_REGENERATE_CONFORMANCE=1 ./docker/test.sh --filter=ConformanceFixturesTest
 */
class ConformanceFixturesTest extends TestCase
{
    use RefreshDatabase;

    private const UNKNOWN_TYPE = 'example.future';

    private int $ids = 0;

    protected function tearDown(): void
    {
        Str::createUuidsNormally();
        Str::createRandomStringsNormally();
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_fixtures_are_current(): void
    {
        $generated = $this->generate();

        if (getenv('SBBLOG_REGENERATE_CONFORMANCE')) {
            foreach ($generated as $file => $data) {
                file_put_contents($this->path($file), $this->encode($data));
            }
        }

        foreach ($generated as $file => $data) {
            $this->assertSame(
                $this->encode($data),
                (string) file_get_contents($this->path($file)),
                "{$file} is out of date. Regenerate it (see this test's docblock) and review the diff.",
            );
        }
    }

    public function test_fixtures_match_the_schemas(): void
    {
        $validator = app(SchemaValidator::class);

        $this->assertSame([], $validator->errors($this->read('snapshot.json'), 'events/snapshot.schema.json'));

        foreach ($this->read('events.json') as $event) {
            if ($event->type === self::UNKNOWN_TYPE) {
                continue;
            }

            $this->assertSame([], $validator->errors($event, 'events/envelope.schema.json'), "event {$event->sequence}");
            $schema = "events/{$event->type}.v{$event->schema_version}.schema.json";
            $this->assertSame([], $validator->errors($event->payload, $schema), "event {$event->sequence}");
        }
    }

    public function test_expected_state_follows_the_rules(): void
    {
        $snapshot = $this->read('snapshot.json');
        $events = $this->read('events.json');
        $expected = $this->read('expected.json');

        $this->assertEquals($expected, $this->apply($snapshot, $events));

        // The stream really exercises every rule.
        $sequences = array_column($events, 'sequence');
        $this->assertLessThanOrEqual($snapshot->up_to_sequence, $sequences[0], 'starts inside the snapshot');
        $this->assertNotSame(array_values(array_unique($sequences)), $sequences, 'has a duplicate');
        $this->assertContains(self::UNKNOWN_TYPE, array_column($events, 'type'));
        $this->assertSame(max($sequences), $expected->last_sequence);

        $this->assertCount(2, array_filter($snapshot->events, fn (object $event) => $event->type === 'article.published'));
        $this->assertCount(2, (array) $expected->articles, 'one unpublished, one new');
        $this->assertCount(1, (array) $expected->tags, 'one deleted');
        $this->assertCount(1, (array) $expected->comments, 'one removed, one approved, the duplicate applied once');
        $this->assertSame('Renamed blog', $expected->blog->name);
        $this->assertSame('#112233', $expected->theme->config->primary_color);
        $this->assertSame('Latest news', current(array_filter((array) $expected->categories, fn (object $c) => $c->slug === 'news'))->name);
        $this->assertCount(2, (array) $expected->integrations, 'blog and one author scope');
    }

    /**
     * The reference applier: the rules in docs/v2/events.md, in their simplest form. Payloads are
     * kept exactly as received.
     *
     * @param  list<object>  $events
     */
    private function apply(object $snapshot, array $events): object
    {
        $state = ['last_sequence' => 0, 'blog' => null, 'theme' => null, 'categories' => [], 'tags' => [], 'authors' => [], 'articles' => [], 'comments' => [], 'integrations' => []];

        foreach ($snapshot->events as $event) {
            $state = $this->applyOne($state, $event);
        }
        $state['last_sequence'] = $snapshot->up_to_sequence;

        foreach ($events as $event) {
            if ($event->sequence <= $state['last_sequence']) {
                continue;
            }

            $this->assertSame($state['last_sequence'] + 1, $event->sequence, 'no gaps');
            $state = $this->applyOne($state, $event);
            $state['last_sequence'] = $event->sequence;
        }

        foreach (['categories', 'tags', 'authors', 'articles', 'comments', 'integrations'] as $map) {
            ksort($state[$map]);
            $state[$map] = (object) $state[$map];
        }

        return (object) $state;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function applyOne(array $state, object $event): array
    {
        $payload = $event->payload;

        switch ($event->type) {
            case 'blog.updated': $state['blog'] = $payload->blog;
                break;
            case 'theme.updated': $state['theme'] = $payload->theme;
                break;
            case 'category.upserted': $state['categories'][$payload->category->id] = $payload->category;
                break;
            case 'category.deleted': unset($state['categories'][$payload->id]);
                break;
            case 'tag.upserted': $state['tags'][$payload->tag->id] = $payload->tag;
                break;
            case 'tag.deleted': unset($state['tags'][$payload->id]);
                break;
            case 'author.upserted': $state['authors'][$payload->author->id] = $payload->author;
                break;
            case 'author.deleted': unset($state['authors'][$payload->id]);
                break;
            case 'article.published': $state['articles'][$payload->article->id] = $payload->article;
                break;
            case 'article.unpublished': unset($state['articles'][$payload->id]);
                break;
            case 'comment.approved': $state['comments'][$payload->comment->id] = $payload->comment;
                break;
            case 'comment.removed': unset($state['comments'][$payload->id]);
                break;
            case 'integrations.updated':
                $key = match ($payload->scope) {
                    'author' => 'author:'.$payload->author_profile_id,
                    'article' => 'article:'.$payload->article_id,
                    default => 'blog',
                };
                if ($payload->integrations === []) {
                    unset($state['integrations'][$key]);
                } else {
                    $state['integrations'][$key] = $payload->integrations;
                }
                break;
            default: // Unknown types are skipped.
        }

        return $state;
    }

    /**
     * Build the scenario with fixed ids, random strings and clock, so the output is stable.
     *
     * @return array{'snapshot.json': object, 'events.json': list<object>, 'expected.json': object}
     */
    private function generate(): array
    {
        Str::createUuidsUsing(fn () => Uuid::fromString(sprintf('00000000-0000-7000-8000-%012x', ++$this->ids)));
        Str::createRandomStringsUsing(fn (int $length) => str_repeat('x', $length));
        // The fixtures were generated in pt_BR; don't depend on the environment's .env.
        config(['app.faker_locale' => 'pt_BR']);
        $this->app->forgetInstance(Generator::class);
        fake()->seed(4004);
        Carbon::setTestNow('2026-01-01T09:00:00Z');

        $blog = Blog::factory()->create(['name' => 'Conformance blog', 'slug' => 'conformance']);
        $theme = BlogTheme::factory()->active()->for($blog)->create(['config' => ['primary_color' => '#2563eb', 'show_author' => true]]);
        $news = Category::factory()->for($blog)->create(['name' => 'News', 'slug' => 'news']);
        Category::factory()->for($blog)->create(['name' => 'Guides', 'slug' => 'guides']);
        $kept = Tag::factory()->for($blog)->create(['name' => 'php', 'slug' => 'php']);
        $dropped = Tag::factory()->for($blog)->create(['name' => 'old', 'slug' => 'old']);
        $author = AuthorProfile::factory()->for($blog)->create();
        $first = $this->article($blog, $author, $news, [$kept]);
        $second = $this->article($blog, $author, null, [$dropped]);
        $removed = $this->comment($first);
        Integration::factory()->for($blog)->create();

        // The log before the snapshot, then the snapshot itself.
        $this->record($blog, BlogState::events($blog));
        $upTo = (int) $blog->event_sequence;
        $snapshot = [
            'blog_id' => $blog->id,
            'up_to_sequence' => $upTo,
            'created_at' => now()->toIso8601String(),
            'events' => array_map(fn (PublishableEvent $event) => [
                'type' => $event::type(),
                'schema_version' => $event::schemaVersion(),
                'aggregate_type' => $event->aggregateType(),
                'aggregate_id' => $event->aggregateId(),
                'payload' => $event->payload(),
            ], BlogState::events($blog->fresh() ?? $blog)),
        ];

        // What happened after it.
        $third = $this->article($blog, $author, $news, [$kept]);
        $approved = $this->comment($first);
        $this->tick();
        $news->update(['name' => 'Latest news']);
        $blog->update(['name' => 'Renamed blog']);
        $theme->update(['config' => ['primary_color' => '#112233', 'show_author' => true]]);
        $this->record($blog, [
            new Events\ArticlePublished($third->refresh()),
            new Events\CommentApproved($approved),
            new Events\TagDeleted($dropped->id),
            new Events\ArticleUnpublished($second),
            new Events\CommentRemoved($removed),
            new Events\ThemeUpdated($blog->id, $theme->refresh()),
            new Events\IntegrationsUpdated($blog->id, IntegrationScope::Author, $author->id, collect([Integration::factory()->forAuthor($author)->create()])),
            new Events\CategoryUpserted($news->refresh()),
            new Events\BlogUpdated($blog->refresh()),
        ]);

        // As GET /api/sync returns them: payloads passed through as stored, so `{}` stays an object.
        $log = DB::table('outbox_events')->where('blog_id', $blog->id)->orderBy('sequence')
            ->get(['sequence', 'type', 'schema_version', 'aggregate_type', 'aggregate_id', 'occurred_at', DB::raw('payload::text as payload')])
            ->map(fn (object $row) => (object) [
                'sequence' => (int) $row->sequence,
                'type' => $row->type,
                'schema_version' => (int) $row->schema_version,
                'aggregate_type' => $row->aggregate_type,
                'aggregate_id' => $row->aggregate_id,
                'occurred_at' => now()->parse($row->occurred_at)->toIso8601String(),
                'payload' => json_decode((string) $row->payload),
            ])->all();

        // Delivered: the last two events the snapshot covers, then the rest with an unknown type
        // in the middle (renumbering what follows) and one event delivered twice.
        $after = array_slice($log, $upTo);
        array_splice($after, 4, 0, [(object) [
            'sequence' => 0,
            'type' => self::UNKNOWN_TYPE,
            'schema_version' => 1,
            'aggregate_type' => 'example',
            'aggregate_id' => $blog->id,
            'occurred_at' => now()->toIso8601String(),
            'payload' => ['note' => 'A type added by a newer console. Skip it, but advance past its sequence.'],
        ]]);
        foreach ($after as $i => $event) {
            $event->sequence = $upTo + $i + 1;
        }
        array_splice($after, 2, 0, [$after[1]]);

        $events = array_merge(array_slice($log, $upTo - 2, 2), $after);
        $snapshot = $this->normalize($snapshot);
        $events = $this->normalize(array_values($events));

        return [
            'snapshot.json' => $snapshot,
            'events.json' => $events,
            'expected.json' => $this->apply($snapshot, $events),
        ];
    }

    /**
     * @param  list<Tag>  $tags
     */
    private function article(Blog $blog, AuthorProfile $author, ?Category $category, array $tags): Article
    {
        $this->tick();
        $article = Article::factory()->published()->for($blog)->create([
            'author_profile_id' => $author->id,
            'category_id' => $category?->id,
            'published_at' => now(),
        ]);
        $article->tags()->attach(array_map(fn (Tag $tag) => $tag->id, $tags));

        return $article;
    }

    private function comment(Article $article): Comment
    {
        $this->tick();

        return Comment::factory()->approved()->for($article)->create(['blog_id' => $article->blog_id]);
    }

    /**
     * @param  list<PublishableEvent>  $events
     */
    private function record(Blog $blog, array $events): void
    {
        DB::transaction(function () use ($blog, $events) {
            foreach ($events as $event) {
                $this->tick();
                app(EventRecorder::class)->record($blog, $event);
            }
        });
    }

    private function tick(): void
    {
        Carbon::setTestNow(now()->addMinute());
    }

    /**
     * Round-trip through JSON, as a frontend would receive it.
     */
    private function normalize(mixed $data): mixed
    {
        return json_decode((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function encode(mixed $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }

    private function path(string $file): string
    {
        return resource_path("conformance/{$file}");
    }

    private function read(string $file): mixed
    {
        return json_decode((string) file_get_contents($this->path($file)));
    }
}
