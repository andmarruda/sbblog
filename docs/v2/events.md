# SBBlog v2 — Publishing events

The console never renders public pages. Every change a reader can see is written to the blog's
**event log** (`outbox_events`), and frontends rebuild their own read store from it. This document
is the contract for any frontend, in any language (ADR 0004). `@sbblog/core` is the official
TypeScript implementation.

The JSON Schemas are the source of truth and live in this repo:

| File | What it describes |
|---|---|
| [`resources/schemas/body.schema.json`](../../resources/schemas/body.schema.json) | The article body: a Tiptap document limited to the nodes and marks below |
| [`resources/schemas/events/envelope.schema.json`](../../resources/schemas/events/envelope.schema.json) | One event as returned by the sync API |
| `resources/schemas/events/{type}.v{version}.schema.json` | The `payload` of each event type |
| [`resources/schemas/events/common.schema.json`](../../resources/schemas/events/common.schema.json) | Shared shapes: article, author, category, tag, media, blog, comment, integration |
| [`resources/schemas/template.schema.json`](../../resources/schemas/template.schema.json) | A template's manifest, `sbblog.template.json` (see Themes below) |
| [`resources/conformance/`](../../resources/conformance/README.md) | Conformance fixtures: a snapshot, a delivered stream and the state a frontend must end with |

Schema IDs are under `https://schemas.sbblog.dev/`. The console validates its own payloads against
these files in CI, so a schema change is always a visible diff. The GitHub Pages site publishes
them under `/schemas/` and the fixtures under `/conformance/`.

## The log

- **One log per blog.** `sequence` starts at 1 and has no gaps: the blog row is locked while the
  next number is taken, in the same transaction as the content write. A rolled-back write leaves
  no event behind.
- **Events are full snapshots**, never patches. `article.published` carries everything needed to
  render the page, so a frontend never calls the console back.
- **Apply in order, idempotently.** Applying the same event twice must give the same result; on
  restart, resume after the last sequence you stored.
- **Unknown types are skipped**, so the console can add types without breaking older frontends.
- **`schema_version`** changes only for breaking payload changes. A new version gets a new schema
  file; the old one stays.

## Envelope

```json
{
  "sequence": 42,
  "type": "article.published",
  "schema_version": 1,
  "aggregate_type": "article",
  "aggregate_id": "01a1…",
  "occurred_at": "2026-11-03T14:00:00+00:00",
  "payload": { "article": { … } }
}
```

## Event types (v1)

| Type | Payload | Frontend action |
|---|---|---|
| `article.published` | `{ article }` | Upsert the article (first publish or a new live revision) |
| `article.unpublished` | `{ id, translation_group_id }` | Remove the article from the public site (unpublished, archived, rescheduled or deleted) |
| `category.upserted` / `category.deleted` | `{ category }` / `{ id }` | Upsert / delete; articles of a deleted category lose it |
| `tag.upserted` / `tag.deleted` | `{ tag }` / `{ id }` | Upsert / delete |
| `author.upserted` / `author.deleted` | `{ author }` / `{ id }` | Upsert / delete (author pages) |
| `blog.updated` | `{ blog }` | Replace blog-level settings: title, languages, brand, social links, comment policy |
| `comment.approved` / `comment.removed` | `{ comment }` / `{ id, article_id }` | Show / hide a comment |
| `integrations.updated` | `{ scope, author_profile_id, article_id, integrations }` | Replace the integration list of that scope |
| `theme.updated` | `{ theme: { slug, package_name, version, config } \| null }` | Switch to that theme package and version with those settings; `null` means use your default |

**Integrations.** Combine blog, author and article lists for a page, keep the most specific scope
when two entries have the same provider and ID, and load GA4 and Google Ads through one gtag
loader. On article pages, send `article_id`, `author_profile_id` and `category_id` as gtag config
parameters (custom dimensions). Every snippet carries a consent category (`analytics`, `ads`,
`functional`): load it only after the reader consents to that category. The console's integrations
page previews the exact HTML.

**Embedded copies.** An article carries copies of its author, category and tags as they were when
it was last published. Keep authors, categories and tags in their own tables, updated by the
`*.upserted` events, and prefer those when rendering. Changing a media's alt text re-publishes the
live articles, authors and blog that use it.

Translations of an article share `translation_group_id`; build `hreflang` links from the articles
you hold with the same group. Media appear inside the payloads that use them (cover, body images,
avatars, brand), with absolute URLs and their variants (`webp`, `thumb`).

**Themes.** A blog has at most one active theme. `config` holds values for the fields the theme
declares (colors as `#rrggbb`, choices, switches, short texts); the console fills missing fields
with the theme's defaults, so a frontend can read every declared key. The event is sent when a
theme is activated, upgraded or reconfigured while active.

**Templates.** A template declares those fields in its `sbblog.template.json` (validated by
`template.schema.json`): slug, name, `package_name`, a semantic `version`, the runtimes it runs on
and its fields (`color`, `select`, `boolean` or `text`, each with a default). An instance
administrator adds it to the theme catalog with `php artisan themes:register path/to/sbblog.template.json`.
A version can't be changed once registered. To change the fields, raise the version; blogs move to
it with Upgrade, which keeps the values that still fit.

## Article body

`article.body` is a Tiptap (ProseMirror) JSON document. Allowed nodes: `paragraph`, `heading`
(levels 2–4), `bulletList`, `orderedList`, `listItem`, `blockquote`, `codeBlock`,
`horizontalRule`, `image` (by `mediaId`), `embed` (`youtube` or `vimeo` by `videoId`), `table`,
`tableRow`, `tableHeader`, `tableCell`, `text`, `hardBreak`. Allowed marks: `bold`, `italic`,
`underline`, `strike`, `code`, `subscript`, `superscript`, `link` (`http(s)`, `mailto`, relative
or `#` only).

Each `article` also carries `html`, rendered and escaped by the console, for frontends that don't
want to render the JSON themselves, plus `excerpt` (plain text) and `media` (every image the body
references).

## Comments

Frontends are read-only, so they `POST /api/comments` (same sync token) with `article_id`,
optional `parent_id`, `author_name`, optional `author_email`, `body`, and an empty `website` field
as a honeypot. Send the reader's IP in `X-SBBlog-Client-IP`; the console stores only a daily-salted
hash. The answer is `201 {id, status}`: `approved` on open blogs (a `comment.approved` event
follows), `pending` on moderated ones, `403` when comments are disabled, `429` when a reader posts
too often.

## Getting events

`GET /api/sync?after={sequence}` with the frontend's sync token. New frontends first load the
latest snapshot, then pull events after its `up_to_sequence`. Push transports deliver the same
envelopes: each blog picks **Cloudflare**, **Kafka** or **pull only** when it is created, and can
add webhooks ([ADR 0002](adr/0002-per-blog-event-delivery.md)).

### Cloudflare (R2 + Queues)

The console writes into the blog's R2 bucket. An R2 event notification
(`object-create`, prefix `blogs/`, suffix `.json`) puts the key on a Cloudflare Queue that the
blog's Worker consumes.

```
blogs/{blog_id}/events/{sequence:012d}.json      one envelope, immutable
blogs/{blog_id}/head.json                        {"sequence": N}: last event written
blogs/{blog_id}/snapshots/{up_to:012d}.json.gz   gzip (Content-Encoding: gzip)
blogs/{blog_id}/snapshots/latest.json            {"up_to_sequence": N, "key": "..."}
blogs/{blog_id}/applied.json                     written by the Worker: {"sequence": N, "at": "..."}
```

**What the Worker does:**

- Treat a notification as a nudge. Read your last applied sequence, then load
  `events/{last+1}`, `{last+2}`, … until one is missing, and apply them in order.
- Write `applied.json` afterwards. The console reads it every 5 minutes: it shows the lag, and it
  flags a consumer that is behind and hasn't moved for 30 minutes (`SBBLOG_CONSUMER_STALL_MINUTES`).
- A new Worker starts from `snapshots/latest.json`. The console uploads a snapshot as soon as the
  destination is configured, and after every scheduled snapshot.

### Kafka

- **One message per event**, with the envelope as JSON in the value.
- **The key is the blog ID**, so a blog's events stay in one partition, in order.
- **Headers:** `sbblog-blog`, `sbblog-sequence`, `sbblog-type` and `sbblog-schema-version`.
- **Producer:** idempotent, with `acks=all`. A batch counts as delivered only after the cluster
  confirms every message.
- **Size:** an event larger than the topic's `max.message.bytes` suspends the transport. It is
  never truncated or skipped.
- **New consumers** load `/api/sync/snapshot` with a frontend token, then consume from the
  matching sequence.
- **Lag:** with a consumer group configured, the console reads the group's committed offsets
  every 5 minutes and shows the lag.

## Push delivery

Push transports follow [ADR 0001](adr/0001-transport-delivery-policy.md):

- **At least once, in order.**
  - Batches go out in `sequence` order, and the console only moves a transport forward after the
    destination acknowledges a batch (for a webhook, any 2xx).
  - A crash between the acknowledgement and saving the position resends that batch. Deduplicate
    on `(X-SBBlog-Blog, sequence)`: keep the last applied sequence per blog and ignore anything
    at or below it.
- **Never two deliveries of one transport at a time**, so batches never interleave.
- **Bounded retries.**
  - A failed batch is retried after 1, 2, 4… minutes, up to the transport's attempts (default 2,
    `SBBLOG_TRANSPORT_MAX_ATTEMPTS`).
  - Then the transport is **suspended** and the workspace owners and admins get an email.
  - No event is skipped: delivery resumes from the same event.
- **Probing.**
  - Every 5 minutes the console checks whether a suspended destination answers again, and then
    resumes on its own.
  - A webhook can declare a `health_url` that must answer 2xx. Without one, any HTTP answer to a
    `HEAD` on the webhook URL counts.
  - The Publishing page has a **Resume** button and the last 50 delivery attempts.
  - Cloudflare transports probe with `HeadBucket`, Kafka transports with a metadata request for
    the topic.
