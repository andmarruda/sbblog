# ADR 0002: Per-blog event delivery: Cloudflare Queues or Kafka

- **Status:** Accepted (implemented)
- **Date:** 2026-12-07

## Context

- Each blog's frontend rebuilds its read store from the blog's event log. The backend's job is to
  hand the events off, not to serve reads.
- Frontends are not all alike:
  - A blog served by **Cloudflare Workers** wants its events inside Cloudflare (Queues and R2).
  - A blog served anywhere else wants them in **Kafka**: Node, Next.js on Vercel, a container,
    or a static-site builder.
  - The pull API and webhooks stay for simple cases.
- The choice belongs to each blog and is made when the blog is created.

Facts checked on 2026-12-07:

- **Workers cannot consume a Kafka topic.**
  - Cloudflare has no Kafka trigger or binding, and the Kafka protocol needs a long-lived client
    that Workers do not offer.
  - Cloudflare's stream product, K2, is in beta, pull-based and not Kafka-compatible
    (https://developers.cloudflare.com/k2/).
  - So Kafka cannot serve Cloudflare-hosted blogs, which is why the destination has to be
    configurable.
- **Cloudflare Queues:**
  - A consumer Worker gets configurable `max_retries` and a dead-letter queue
    (https://developers.cloudflare.com/queues/configuration/batching-retries/).
  - Messages are limited to **128 KB** (https://developers.cloudflare.com/queues/platform/limits/).
    An `article.published` event carries the body JSON, the HTML and the media, so it can be
    larger.
- **R2 event notifications** send an `object-create` message to a Queue on every `PutObject`
  (https://developers.cloudflare.com/r2/buckets/event-notifications/). Queues and notifications
  need the Workers Paid plan.
- **Kafka:**
  - PHP produces through `ext-rdkafka` (librdkafka).
  - Message order is guaranteed within a partition, and an idempotent producer
    (`enable.idempotence=true`, `acks=all`) does not write duplicates when it retries.
  - The default maximum message size is about 1 MB.

## Decision

### One delivery destination per blog, chosen at creation

Creating a blog asks how its frontend receives events, and the answer is stored with the blog:

| Option | For | Stored as |
| --- | --- | --- |
| **Cloudflare** | Frontends on Workers (ADR 0004) | `event_transports` row with driver `cloudflare` |
| **Kafka** | Frontends anywhere else | `event_transports` row with driver `kafka` |
| **Pull only** | Frontends that call `/api/sync` | No push transport |

- The blog stores `delivery_mode`: `cloudflare`, `kafka` or `pull`.
- The **primary transport** is created in the same transaction as the blog, with credentials
  checked by a probe before saving.
- The choice can be changed later in Publishing. The new transport starts from the latest
  snapshot, like a new frontend.
- Webhooks stay available as additional transports on any blog.
- Credentials are encrypted with the **blog's own key** (ADR 0005), never with the shared
  `APP_KEY`.
- Every driver follows the ADR 0001 delivery policy: 2 attempts by default, configurable, then
  suspension, a probe every 5 minutes and resumption from the same event.

### Driver `cloudflare`: R2 as the log, Queues as the trigger

```
console ──PutObject──▶ R2 bucket ──object-create──▶ Cloudflare Queue ──▶ blog Worker ──▶ D1
   │                      ▲                                                  │
   └── probe: HeadBucket  └──────────────── applied.json ◀───────────────────┘
```

- **Why the event goes into R2 instead of being pushed straight to the Queue:**
  - Events can exceed the 128 KB message limit; only the R2 key goes through the Queue.
  - R2 keeps a replayable copy that a new Worker can bootstrap from without calling the backend.
- **Bucket layout** (the contract with `@sbblog/core`):

  ```
  blogs/{blog_id}/events/{sequence:012d}.json      one envelope (events.md), immutable
  blogs/{blog_id}/head.json                        {"sequence": N}
  blogs/{blog_id}/snapshots/{up_to_sequence:012d}.json.gz
  blogs/{blog_id}/snapshots/latest.json            {"up_to_sequence": N, "key": "..."}
  blogs/{blog_id}/applied.json                     written by the Worker: {"sequence": N, "at": "..."}
  ```

- **Avoiding duplicates at the source:**
  - Keys are deterministic and objects never change.
  - The writer checks whether an object exists (`HeadObject`) before writing it, or uses
    `If-None-Match: *` if R2 supports it. A retried batch therefore produces no second
    notification.
- **On the Worker** (`@sbblog/core`):
  - The notification is only a nudge. The Worker applies `events/{last+1}…` from R2 in order
    until an object is missing, so out-of-order or repeated notifications have no effect.
  - The Queue's `max_retries` (default 2, to match the console) and a dead-letter queue handle
    failures on the Worker side. A missed nudge is caught up by the next one, or by a cron
    trigger.
- **Probe:** `HeadBucket`.
- **Consumer lag:** read from `applied.json`. A lag older than a configurable threshold (default
  30 min) shows as "the Worker is not consuming".
- **Config** (encrypted per blog): account ID, bucket, R2 access key ID and secret, and an
  optional jurisdiction.

### Driver `kafka`: one ordered stream per blog

- **Topic:**
  - One topic per blog (`{prefix}.{blog_slug}.events`), or a shared topic.
  - The **message key is always `blog_id`**, so a blog's events stay in one partition, in order.
  - An article belongs to exactly one blog, so the key never mixes two blogs' histories.
- **Message:**
  - Value: one envelope (events.md).
  - Headers: `sbblog-blog`, `sbblog-sequence`, `sbblog-type`, `sbblog-schema-version`.
  - Consumers deduplicate on `(blog, sequence)`, as with every other transport.
- **Producer:**
  - `enable.idempotence=true`, `acks=all`, `max.in.flight.requests.per.connection=5`. Ordering
    is preserved and retries do not duplicate.
  - A batch counts as delivered only after `flush()` confirms every message. Then the position
    moves forward.
- **Size:** envelopes above the cluster's `max.message.bytes` fail. That failure suspends the
  transport and shows the reason; the event is never truncated or skipped. Managed clusters
  allow raising the limit.
- **Probe:** a metadata request for the topic, with a 5 s timeout.
- **Consumer lag:** optional. When a `consumer_group` is configured, the probe reads that group's
  committed offset and shows the lag, the Kafka equivalent of `applied.json`.
- **Config** (encrypted per blog): bootstrap servers, security protocol (`SASL_SSL` only outside
  local development), SASL mechanism (`SCRAM-SHA-512`, `SCRAM-SHA-256` or `PLAIN`), username,
  password, topic, and an optional consumer group.
- **Runtime:** add `ext-rdkafka` (PECL, with `librdkafka`) to the Dockerfile. The cluster itself
  is the blog owner's or Sysborg's managed cluster, never a broker on the VPS.

### Clean-up

- Remove `TransportDriver::Nats`, `Redis` and `HttpPull` and `UnavailableTransport`: they are
  unimplemented.
- `Kafka` stays and becomes real. `Cloudflare` is added.

## Consequences

- Each blog gets the delivery that fits its frontend, and neither option forces the other's
  infrastructure on it.
- Blog creation gains a required step. Existing blogs, including the v1 import, start as
  `pull`.
- Two SDKs in the console: the S3 SDK (`league/flysystem-aws-s3-v3`, already needed by the `r2`
  media disk) and `ext-rdkafka`.
- Cost per event:
  - Cloudflare: about 1–2 R2 writes, 3 Queue operations and 1 read, plus the Workers Paid plan.
  - Kafka: one message.
- Snapshots: `BuildSnapshot` uploads to R2 for `cloudflare` blogs. Kafka consumers bootstrap
  from the snapshot API, or from a compacted topic if a later ADR adds one.

## Alternatives considered

| Option | Why not |
| --- | --- |
| **Kafka for every blog** | Workers can't consume it, so Cloudflare blogs would need a bridge service anyway. |
| **Cloudflare Queues for every blog** | Ties non-Cloudflare frontends to a Cloudflare account. Consumers outside Workers would have to use HTTP pull. |
| **Push straight to Cloudflare Queues** | The 128 KB limit forces a claim check in R2 for large articles anyway, and there would be no replayable copy for bootstrap. |
| **Cloudflare K2** | Beta, not Kafka-compatible, no proven Worker consumer. It can be revisited later as one more driver. |

## Implementation notes

- **Credentials:**
  - Encrypted with the blog's own key (ADR 0005, `BlogEncryptedArray`). Values written with
    `APP_KEY` before that are moved by `sbblog:keys:migrate`.
  - Secrets are never sent to the browser, and leaving one blank keeps the stored value.
- **Changing the destination:**
  - The same destination keeps its position. That is the same R2 account and bucket, or the same
    Kafka brokers and topic.
  - Any other destination replaces the transport and starts after the latest event. A partial
    unique index allows only one Cloudflare or Kafka transport per blog.
- **Probe:** `events:probe` resumes suspended transports, then reads consumer progress for active
  ones.
- **"Send test":** for Cloudflare and Kafka it only probes, because a test event would land in the
  real stream.
- **Code:**
  - `App\Actions\Blogs\ConfigureDelivery`
  - `App\Publishing\Transports\{CloudflareTransport,KafkaTransport}`
  - `App\Publishing\Cloudflare\*`
  - `App\Publishing\Kafka\*`
- **Tests:**
  - `tests/Feature/Publishing/DeliveryModesTest.php`, with in-memory R2 and Kafka fakes.
  - `RdKafkaClient` was smoke-tested against a local Kafka 3.9 broker: produce, metadata probe,
    consumer-group lag, oversized messages and an unreachable broker.
- **Runtime:** `ext-rdkafka` is installed in both images. The S3 SDK is
  `league/flysystem-aws-s3-v3`, which also makes the existing `r2` media disk usable.
