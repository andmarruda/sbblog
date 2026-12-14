# Conformance fixtures

These files let a frontend written in **any language** check that it applies the event log
correctly (ADR 0004). They follow the JSON Schemas in [`../schemas`](../schemas) and the rules in
[`docs/v2/events.md`](../../docs/v2/events.md).

| File            | What it is                                                                |
| --------------- | ------------------------------------------------------------------------- |
| `snapshot.json` | A blog snapshot, as `GET /api/sync/snapshot` returns it (un-gzipped)      |
| `events.json`   | Events as a frontend receives them after that snapshot, in delivery order |
| `expected.json` | The state a frontend must end with                                        |

## What the stream tests

- **Stale events.** The stream starts with two events the snapshot already covers
  (`sequence <= up_to_sequence`). Skip them.
- **A duplicate.** One event is delivered twice. Apply it once.
- **An unknown type** (`example.future`). Skip it, but move past its sequence.
- **Every kind of change:** upsert, delete, unpublish, comment removal, a theme settings change,
  an author-scoped integration list, a category rename and a blog rename.

## Run it

1. Start from an empty store.
2. Apply every event in `snapshot.json` in order, then set the last sequence to `up_to_sequence`.
3. For each event in `events.json`:
    - skip it if `sequence <= last sequence`;
    - otherwise it must be `last sequence + 1`, so stop if it isn't;
    - apply it (or skip an unknown type), then set the last sequence to its `sequence`.
4. Export your store in the shape below and compare it with `expected.json` as JSON values. Key
   order doesn't matter.

## The state shape

`expected.json` is a neutral view of a read store. Your store can look different inside: you only
need to be able to produce this view from it.

```json
{
    "last_sequence": 21,
    "blog": { "...": "blog.updated payload.blog" },
    "theme": { "...": "theme.updated payload.theme, or null" },
    "categories": { "<id>": { "...": "category.upserted payload.category" } },
    "tags": { "<id>": { "...": "tag.upserted payload.tag" } },
    "authors": { "<id>": { "...": "author.upserted payload.author" } },
    "articles": { "<id>": { "...": "article.published payload.article" } },
    "comments": { "<id>": { "...": "comment.approved payload.comment" } },
    "integrations": {
        "blog": ["..."],
        "author:<author_profile_id>": ["..."],
        "article:<article_id>": ["..."]
    }
}
```

- Payloads are stored exactly as received.
- `*.deleted`, `article.unpublished` and `comment.removed` remove the entry with that `id`.
- `integrations.updated` replaces the list for its scope. An empty list removes the scope's key.
- Records keep the copies of related data they arrived with, e.g. an article's `category`. When
  you read, ignore references to categories, tags or authors that no longer exist.

## Changes

The console's test suite builds these files from its real event classes and fails when they drift
(`tests/Feature/Publishing/ConformanceFixturesTest.php`). They change only when a payload changes.
A breaking change also raises that event's `schema_version`.
