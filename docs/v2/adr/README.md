# Architecture decision records

Each record states one decision, why it was taken, and what it costs. A record is never
rewritten after it is accepted: a later record supersedes it.

| ADR | Title | Status |
| --- | --- | --- |
| [0001](0001-transport-delivery-policy.md) | Transport delivery policy: bounded retries, suspension and no concurrent delivery | Accepted |
| [0002](0002-per-blog-event-delivery.md) | Per-blog event delivery: Cloudflare Queues or Kafka | Accepted |
| [0003](0003-redis-internal-queues.md) | Redis and Horizon for internal queues | Accepted |
| [0004](0004-frontends-core-and-templates.md) | Frontends in any language: open contract, TypeScript + Sass core, starter templates | Accepted |
| [0005](0005-per-blog-encryption-keys.md) | Per-blog encryption keys | Accepted |

## Implementation order (once accepted)

1. **ADR 0001:** done.
2. **ADR 0003 (done):**
   - Add `sbblog-redis`, the `redis` and `pcntl` extensions and Horizon at `/admin/horizon` for
     instance admins, and switch the queue and cache.
   - Add `horizon:terminate` on deploy and the long-wait alerts.
   - Add a sweep that requeues media without variants.
3. **ADR 0005 (done):**
   - Add the master key, `blog_keys`, `BlogKeyring` and the `BlogEncryptedArray` cast.
   - Generate a key in `CreateBlog`.
   - Migrate `event_transports.config` to the blog key, and add the rotate and rewrap commands.
4. **ADR 0002 (done):**
   - Add `blogs.delivery_mode` and the delivery step in blog creation.
   - Add the `cloudflare` driver (R2 objects, snapshot mirror, `applied.json` lag) and the
     `kafka` driver (`ext-rdkafka`, idempotent producer, optional consumer-group lag).
   - Remove the NATS, Redis and HTTP-pull stubs.
   - Document the bucket layout and Kafka message format in `events.md`.
5. **ADR 0004:**
   - In this repository: publish the JSON Schemas with conformance fixtures, add
     `template.schema.json`, and let the theme catalog accept a template manifest.
   - The TypeScript + Sass core and the starter templates live in separate repositories,
     outside the backend release.
