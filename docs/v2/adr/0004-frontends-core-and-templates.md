# ADR 0004: Frontends in any language: an open contract, a TypeScript + Sass core and starter templates

- **Status:** Accepted (implemented)
- **Date:** 2026-12-07

## Context

- The console is the write side and never renders public pages (`events.md`).
- A blog's frontend is the owner's code. **It can be written in any language and hosted
  anywhere:** Cloudflare Workers, a Node or PHP server, Go, Python, a static site on a CDN, and so
  on.
- Sysborg ships an official core and a few templates to start from. Users change a template by
  writing code, not through a page builder.
- ADR 0002 delivers events through Cloudflare (R2 + Queues), Kafka, webhooks or the pull API,
  chosen per blog. The console already records each frontend's store adapter: `sqlite`,
  `sqlcipher`, `d1`, `r2` or `custom`.

## Decision

### 1. The contract is the product, not the SDK

Everything a frontend needs is a language-neutral, versioned contract. Any language that reads
JSON can implement a frontend without our code:

| Contract | Where |
| --- | --- |
| Event envelope and payloads | `resources/schemas/events/*.schema.json` (JSON Schema), `events.md` |
| Article body (Tiptap JSON), with pre-rendered HTML as a fallback | `resources/schemas/body.schema.json` |
| Snapshot format | `resources/schemas/events/snapshot.schema.json` |
| Delivery: R2 bucket layout, Kafka message format, webhook signature, pull API | `events.md`, ADR 0002, `docs/v2/api/` |
| Comments API | `events.md` |
| Template manifest (below) | `resources/schemas/template.schema.json` (new) |

Rules for any frontend:

- Apply events in `sequence` order and idempotently.
- Skip unknown event types.
- Deduplicate on `(blog, sequence)`.
- Bootstrap from the latest snapshot.

These are already written down. A conformance fixture set makes them testable in any language:
a snapshot, an event stream with duplicates and an unknown type, and the expected final state.

### 2. The official core: TypeScript + Sass

`@sbblog/core` is a separate repository and npm package. Everything below is TypeScript, except
the styles.

- **Event sources** read any ADR 0002 delivery:
  - the R2 + Queue notification;
  - a Kafka consumer;
  - a webhook receiver with signature check;
  - the `/api/sync` poller.

  All of them feed one applier that keeps the ordering and deduplication rules.
- **Stores** are adapters with one interface. They match the console's store adapters: D1,
  SQLite/SQLCipher (Node, Bun), R2 (JSON objects), and a custom adapter interface for anything
  else (Postgres, KV, files…). Each adapter owns its schema migrations.
- **Query API:**
  - `getArticle(slug, lang)`, `listArticles({ category, tag, author, lang, page })`,
    `getAuthor`, `getBlog`;
  - `alternates(translationGroupId)` for hreflang;
  - `integrations(page)` with consent categories;
  - feed and sitemap builders.

  The query API never assumes a web framework.
- **Rendering helpers:** a Tiptap-JSON-to-HTML renderer, with the same escaping rules as the
  console, so templates don't depend on the pre-rendered `html`. Also `postComment()` and the
  consent loader for integrations.
- **Styles: `@sbblog/core/sass`**
  - Sass partials: reset, typography and article content for every body node, plus mixins and
    breakpoints.
  - **Theme settings are applied at runtime, not compiled.** `theme.updated` values become CSS
    custom properties (`--sbblog-color-primary`, …) emitted by the core. Templates use them in
    their Sass (`color: var(--sbblog-color-primary)`).
  - So changing a color in the console never needs a rebuild. Sass holds the structure and CSS
    variables hold the settings.
- **Versioning:** the core states which event `schema_version`s it reads, and it is tested
  against the conformance fixtures.

### 3. Templates are starter projects you own

- A template is a **repository you copy and then edit**, not a locked theme. It depends on
  `@sbblog/core`, and its styles are Sass on top of `@sbblog/core/sass`.
- `npm create sbblog@latest` asks for a template and a runtime, then writes a project you own.
  Updates come from bumping `@sbblog/core`. Template code is never overwritten.
- **Starter templates at launch:** 2–3 visual designs, each available for:

  | Runtime | Delivery | Store |
  | --- | --- | --- |
  | Cloudflare Workers (Hono + JSX) | Cloudflare (R2 + Queue) | D1 |
  | Node (Hono + JSX, any host or container) | Kafka, webhook or pull | SQLite or a custom store |
  | Static build (prebuilt HTML on any CDN) | Pull at build time, rebuild on webhook | Build-time only |

  One rendering approach across the three (Hono + JSX, server-side, no client framework) keeps a
  design portable between runtimes. A user can still swap in Astro, Next.js or anything else,
  because only the core is required.
- **Template manifest:** each template has an `sbblog.template.json` file with its name,
  `package_name`, version, runtimes and **config fields** (type, default, label). It is
  validated by `template.schema.json`.
  - The console's theme catalog reads the same shape (`package_name`, `config_schema`).
  - A user who changes a template's fields publishes a new version of their own manifest.

### 4. Any other language

- Sysborg maintains only the TypeScript core. Other languages implement the contract directly,
  using the JSON Schemas and the conformance fixtures.
- A community library in another language can claim conformance by passing the same fixtures.

## Consequences

- The console's job ends at the contract: no reads, no rendering, no lock-in to Cloudflare or to
  TypeScript.
- Everything in section 1 is a public, versioned API. Breaking changes need a new
  `schema_version` (events) or a new major version (manifest and bucket layout).
- One SDK to maintain (TypeScript), one style base (Sass), and a small, fixed set of starter
  templates.
- Templates being user-owned code means Sysborg can't push design fixes into them. Only core
  updates reach users, which is why rendering logic lives in the core and templates stay thin.
- **Not part of the backend release.** The backend's remaining work for this ADR is small:
  - publish the JSON Schemas and conformance fixtures;
  - add `template.schema.json`;
  - make the theme catalog accept a manifest.

## Alternatives considered

| Option | Why not |
| --- | --- |
| **Cloudflare-only frontends** (first version of this ADR) | Excludes owners who host elsewhere. ADR 0002 already supports Kafka, webhooks and pull. |
| **Official SDKs in several languages** | Too much to maintain for the team's size. An open contract with conformance fixtures gives the same freedom. |
| **Themes as locked packages configured only from the console** | Users want to change templates by coding. Starters they own fit that, and console config still works through the manifest fields. |
| **Tailwind or CSS-in-JS for the base styles** | Sass was chosen for the core. It keeps templates free of a build-time CSS framework, and CSS custom properties cover runtime settings. |
| **Compile theme settings into Sass** | Every color change would need a rebuild and redeploy. CSS variables apply instantly. |

## Implementation notes

This covers the backend's part. The core and the templates are built in their own repositories.

- **Contract published:**
  - The JSON Schemas (`resources/schemas`) and the conformance fixtures (`resources/conformance`)
    are copied into the GitHub Pages site by `.github/workflows/pages.yml`, under `/schemas/`
    and `/conformance/`.
  - The schema `$id`s stay under `https://schemas.sbblog.dev/`. Pointing that host at the Pages
    site is a DNS step, not done here.
- **Conformance fixtures:**
  - A snapshot, the stream delivered after it and the expected state. The stream starts inside
    the snapshot, delivers one event twice and includes an unknown type.
  - `resources/conformance/README.md` gives the procedure and the neutral state shape to compare
    against.
  - `ConformanceFixturesTest` builds the files from the real event classes, with fixed IDs, clock
    and random data. It fails when they drift from the code, validates them against the schemas
    and runs a reference applier over them.
  - Regenerate with `SBBLOG_REGENERATE_CONFORMANCE=1 ./docker/test.sh --filter=ConformanceFixturesTest`.
- **Template manifest:**
  - `resources/schemas/template.schema.json` covers `manifest_version`, slug, name,
    `package_name`, semantic version, runtimes, `core` range and the fields.
  - The fields are the same four types `ThemeConfig` already handles: `color`, `select`,
    `boolean` and `text`.
- **Theme catalog:**
  - `php artisan themes:register <manifest>` (`App\Themes\RegisterTemplate`).
  - A new slug is created as a free theme. A higher version replaces the fields. The same
    version may only change the name, description and preview.
  - Refused: an older version, a slug owned by another package, duplicate field keys, and a
    select default that isn't one of its options.
  - Every registration is audited. There's no console screen for it: adding catalog entries is
    an instance-operator task.
- **Tests:** `tests/Feature/Publishing/ConformanceFixturesTest.php` and
  `tests/Feature/Themes/RegisterTemplateTest.php`.
