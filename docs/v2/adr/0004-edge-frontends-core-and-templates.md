# ADR 0004: Blog frontends on Cloudflare Workers: `@sbblog/core` and templates

- **Status:** Proposed
- **Date:** 2026-12-07

## Context

- The console is the write side and never renders public pages (`events.md`).
- The product offers the blog engine (the core), a few ready-made templates, and lets users
  build their own templates on top of the core.
- ADR 0002 puts every blog's log, snapshots and media in R2.

## Decision

### Runtime

- Each blog is served by a Cloudflare Worker deployed from a template, with these bindings:
  - **R2:** the bucket from ADR 0002, read-only except `applied.json`.
  - **D1:** the blog's read store.
  - **Queue consumer:** the bucket's event notifications, plus a **cron trigger** every
    15 minutes as a catch-up.
- **D1 is the read store** because listings need SQL: by category, tag, author and language,
  with pagination and hreflang groups. R2 holds the raw log, snapshots and media. Rendered pages
  are cached with the Workers Cache API and purged when the events that affect them are applied.
- **Bootstrap:** an empty D1 loads `snapshots/latest.json`, applies the snapshot, then follows
  `events/` from its `up_to_sequence`. The backend is never called for reads.
- **Comments** are the only write. The Worker posts them to the console's `/api/comments`
  (existing). Approved comments come back as `comment.approved` events.

### `@sbblog/core` (TypeScript, npm, separate repository)

- **Applier:** the queue and cron handlers from ADR 0002, the D1 schema and its migrations, and
  the handlers for every event type. Unknown types are skipped.
- **Query API:**
  - `getArticle(slug, lang)`, `listArticles({category, tag, author, lang, page})`,
    `getAuthor`, `getBlog`;
  - `alternates(translationGroupId)` for hreflang;
  - `integrations(page)` with consent categories.
- **Theme config:** reads `theme.updated`. Values are already filled with the theme's defaults.
- **Helpers:** `postComment()`, sitemap and RSS builders from D1, and the cache-purge rules.
- The core is versioned with the event `schema_version`. A core release says which schema
  versions it reads.

### Templates

- A template is a package that depends on `@sbblog/core` and renders pages. The default stack is
  Hono with JSX on Workers: small, and no build-time data.
- A template declares its config fields, which match the console's theme catalog
  (`package_name`, `version`, fields and defaults).
- Sysborg ships 2–3 templates. Users fork a template, or start from the core alone.
- **Template scaffold:** `npm create sbblog-template`, with `wrangler.toml` already holding the
  R2, D1, Queue and cron bindings.

## Consequences

- The backend can be down without taking any blog offline. Only comments and new publishing
  stop.
- Read traffic, caching and TLS for public blogs move to Cloudflare, and the VPS only serves the
  console.
- The bucket layout (ADR 0002) and the D1 schema become public contracts. Changing them needs a
  new schema version, just like events.
- **Not part of the backend release.** It starts after ADR 0002's bucket layout is fixed and
  documented.

## Alternatives considered

- **R2 only, no D1** (pre-built JSON indexes per listing): every event would have to rewrite many
  index files. D1 queries are simpler and cheap.
- **KV as the read store:** eventually consistent and not queryable. It fits caching, not
  listings.
- **One multi-tenant Worker for all blogs, routed by hostname:** cheaper to operate for Sysborg's
  own hosting, but templates per blog become plugins in one deployment. That can be added later
  as a hosting option without changing the core.
