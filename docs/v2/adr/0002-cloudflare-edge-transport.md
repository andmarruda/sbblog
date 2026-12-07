# ADR 0002: Deliver events to Cloudflare through R2, not Kafka

- **Status:** Proposed
- **Date:** 2026-12-07

## Context

- Blog frontends will run on Cloudflare Workers (ADR 0004).
- The goal is that the backend stops serving reads. Once an event is handed to Cloudflare, the
  blog renders from Cloudflare storage.
- The original idea was Kafka from the backend to the Worker.

Facts checked on 2026-12-07:

- **Workers cannot consume a Kafka topic.**
  - Cloudflare has no Kafka trigger or binding.
  - The Kafka protocol needs a long-lived client that Workers do not offer. The only options are
    third-party shims, proof-of-concept projects or separate platforms (search: "Cloudflare
    Workers consume Kafka").
  - Cloudflare's own stream product, K2, is in public beta, pull-based and not
    Kafka-compatible (https://developers.cloudflare.com/k2/).
- **Cloudflare Queues** accept messages over a plain HTTP API, from outside Workers
  (https://developers.cloudflare.com/queues/examples/publish-to-a-queue-via-http/).
  - Consumers are Workers with configurable `max_retries` (default 3) and a dead-letter queue
    (https://developers.cloudflare.com/queues/configuration/batching-retries/).
  - **The maximum message size is 128 KB, and a batch is at most 256 KB**
    (https://developers.cloudflare.com/queues/platform/limits/). An `article.published` event
    carries the body JSON, the rendered HTML and the media, so a long article can exceed that.
- **R2 event notifications** send an `object-create` message to a Queue on every `PutObject`,
  with the object key in the body
  (https://developers.cloudflare.com/r2/buckets/event-notifications/).
- Queues and event notifications need the Workers Paid plan.
- The console already supports R2 as a media disk (`MediaDisk::R2`, the `r2` filesystem disk).

## Decision

**A new `r2` transport driver writes each event as an object in an R2 bucket. An R2 event
notification pushes the key to a Cloudflare Queue, and the blog's Worker consumes it.** There is
no Kafka anywhere.

```
console ──PutObject──▶ R2 bucket ──object-create──▶ Queue ──▶ blog Worker ──▶ D1 (read store)
   │                      ▲                                       │
   └── HeadBucket probe   └────────── applied.json ◀──────────────┘
```

### Bucket layout (the contract with `@sbblog/core`)

```
blogs/{blog_id}/events/{sequence:012d}.json        one envelope (events.md), immutable
blogs/{blog_id}/head.json                          {"sequence": N} — last event written
blogs/{blog_id}/snapshots/{up_to_sequence:012d}.json.gz
blogs/{blog_id}/snapshots/latest.json              {"up_to_sequence": N, "key": "..."}
blogs/{blog_id}/applied.json                       written by the Worker: {"sequence": N, "at": "..."}
media/...                                          media disk, served through a custom domain (CDN)
```

The notification rule filters on the prefix `blogs/` and the suffix `.json` under `events/`.
Only event objects are sent to the Queue.

### Console side

- `R2Transport::send()` writes the batch's objects in sequence order, then writes `head.json`. It
  throws on the first failure. The ADR 0001 policy applies: 2 attempts by default,
  configurable, then suspension and a `HeadBucket` probe.
- **Duplicates are avoided at the source.** The key is deterministic and the object never
  changes, so a retried batch rewrites identical content.
  - The writer first checks whether the object exists (`HeadObject`) and skips it if so. This
    avoids a second notification.
  - If R2 conditional writes (`If-None-Match: *`) are available, the writer uses them instead.
- `BuildSnapshot` also uploads the snapshot and `latest.json` to every R2 transport of the blog.
  A new Worker bootstraps from R2 and never calls the backend.
- Credentials are per transport, encrypted in `config`: account ID, bucket, access key ID,
  secret, and an optional jurisdiction. A blog can use the Sysborg Cloudflare account or its
  owner's account.
- **Consumer lag.**
  - `events:probe` reads `applied.json` for active R2 transports.
  - The dashboard's "frontends behind" item shows `head − applied`, and how long the lag has
    lasted.
  - A lag older than a configurable threshold (default 30 min) is reported as "the Worker is not
    consuming". This is the signal that the consumer is alive, which no broker can give a
    producer.

### Worker side (implemented in `@sbblog/core`, ADR 0004)

- **The notification is a nudge, not the data.**
  - On any message, the Worker reads its last applied sequence from D1.
  - It then loads `events/{last+1}`, `{last+2}`, … from R2 until an object is missing, applies
    them in order and writes `applied.json`.
  - Queues do not guarantee order, and this loop makes ordering and duplicates irrelevant.
- **Retries on the consumer side:** the Queue's `max_retries`, configured per Worker (default 2,
  to match the console), plus a dead-letter queue. Nothing is lost: a message in the dead-letter
  queue only means a nudge was missed, and the next nudge, or a cron trigger, catches up from R2.

### Clean-up

- Remove `TransportDriver::Kafka`, `Nats`, `Redis` and `HttpPull`, and `UnavailableTransport`.
  They are unimplemented and unreachable from the UI.
- The pull API (`/api/sync`) and webhooks stay for frontends outside Cloudflare.

## Consequences

- No broker to run. The VPS gains no Kafka or ZooKeeper/KRaft process, and no `rdkafka`
  extension.
- No size limit on events: R2 objects carry any payload, and the Queue message only carries the
  key.
- R2 becomes the durable, replayable copy of each blog's log. It covers ordering, replay and
  bootstrap, which is why Kafka was wanted in the first place.
- Cost per event: 1–2 R2 class A writes, about 3 Queue operations and 1 class B read. That is
  negligible for blog volumes. The Workers Paid plan is required.
- The console now depends on the S3 SDK (`league/flysystem-aws-s3-v3`, already needed by the
  `r2` media disk).
- Events are kept in R2 forever unless a lifecycle rule expires `events/` older than the
  snapshot retention. Snapshots make old events unnecessary.

## Alternatives considered

| Option | Why not |
| --- | --- |
| **Kafka on the VPS** | Workers can't consume it. It would need a broker on the VPS, the `rdkafka` extension, *and* a bridge service that reads Kafka and pushes to Cloudflare anyway. That is three moving parts to do what one `PutObject` does. |
| **Push straight to Cloudflare Queues over HTTP** | 128 KB per message. Large articles would need the payload in R2 anyway (claim check), which is this design with an extra API. |
| **Webhook to a Worker that writes to D1** | Works, and is kept. But the Worker must be up when the console sends, and there is no replayable copy at the edge for bootstrap. |
| **Cloudflare K2** | Public beta, not Kafka-compatible, no proven Worker consumer yet. It can be revisited later as one more driver. |
