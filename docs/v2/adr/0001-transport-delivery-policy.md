# ADR 0001: Transport delivery policy

- **Status:** Accepted (implemented)
- **Date:** 2026-12-07

## Context

`DispatchEvents` pushes a blog's events to each enabled transport, in order, from the
`outbox_events` log. The position (`last_dispatched_sequence`) only moves after a successful
send. Two defects:

1. **Endless retries.**
   - A failing destination is retried every minute forever. A receiver that rejects one event
     (a 4xx) blocks the transport permanently.
   - There is no attempt counter, no backoff, no suspension, no alert, and no record of what was
     tried.
2. **Concurrent delivery of the same transport.**
   - One run may take up to 20 batches × 10 s = 200 s.
   - The queue's `retry_after` is 90 s, and the job sets no `$timeout`.
   - With a slow receiver, a second worker can pick up the same job while the first is still
     sending. The result is duplicated, interleaved deliveries.

Constraints from the product:

- The receiver is responsible for handling duplicates. The backend should still avoid them
  where it can.
- An article belongs to exactly one blog. Duplicating an article into another blog creates a
  new article with a new ID. A delivery key made of the blog and the sequence is therefore
  globally unique and never collides across blogs.
- Latency is not a goal. The backend's job is to hand the data off, not to serve it.
- Retries: 2 by default, configurable. Only retry while the destination is reachable.

## Decision

### Retry, backoff and suspension

New columns on `event_transports`:

| Column | Meaning |
| --- | --- |
| `status` | `active` or `suspended` |
| `max_attempts` | Consecutive failures allowed before suspending. Default from `sbblog.publishing.transport_max_attempts` (env `SBBLOG_TRANSPORT_MAX_ATTEMPTS`, default **2**). Editable per transport. |
| `failed_attempts` | Consecutive failures so far; reset to 0 on any success |
| `next_attempt_at` | No delivery before this time |
| `suspended_at` | When the transport was suspended |

The dispatcher works as follows:

- `events:dispatch` only queues transports that are `enabled`, `active` and past
  `next_attempt_at`.
- On a failure:
  - Increment `failed_attempts`.
  - If the count is still below `max_attempts`, set `next_attempt_at` to
    `now + backoff × 2^(failed_attempts − 1)`. The base backoff is 1 minute, configurable.
  - Otherwise, set `status = suspended` and notify the blog's owners and admins once, by mail
    and on the home dashboard.
- On a success: `failed_attempts = 0` and the position moves forward.

### Only retry while the destination is reachable

- Every driver implements `probe(EventTransport): bool`. It is a cheap reachability check that
  sends no events:
  - Webhook: an optional health URL, otherwise a `HEAD` on the endpoint where any HTTP answer
    counts.
  - R2: `HeadBucket` (ADR 0002).
- `events:probe` runs every 5 minutes. For each suspended transport, a probe that passes sets
  `status = active` and `failed_attempts = 0`, and delivery resumes from the stored position.
- A suspended transport costs one probe every 5 minutes and nothing more.
- The console has a **Resume** action that runs the probe immediately.

**What "the destination is active" can mean.**
- A producer cannot tell whether a *consumer* is alive behind a broker. Kafka, Cloudflare Queues
  and R2 all accept writes with no consumer running, by design.
- So "reachable" means the destination accepts writes.
- Whether the consumer keeps up is a separate signal. ADR 0002 provides it: the Worker writes the
  last sequence it applied, and the console shows the lag.

### Never skip an event

- The position never moves past an event that was not acknowledged.
- A permanently rejected event suspends the transport instead of being skipped. Skipping would
  break the gapless guarantee that frontends rely on.
- The fix belongs on the receiver. Once it is fixed, Resume continues from the same event.

### No concurrent delivery

- `DispatchEvents` takes a lock named `transport:{id}` (Redis, ADR 0003) for the whole run, with
  a TTL of 300 s. A second job for the same transport exits immediately.
- `$timeout = 120` on the job, and `retry_after = 180` on the queue connection. A job is always
  killed before it can be handed to another worker.
- Time budget instead of a fixed batch count: no new batch starts after 60 s of running. The rest
  is picked up on the next minute.
- `ShouldBeUnique` gets `uniqueFor = 300`, so a crashed worker cannot leave a lock behind
  forever.

### Idempotency keys

- The delivery key of an event is `(blog_id, sequence)`. Every transport carries it:
  - Webhook: `X-SBBlog-Blog` and each envelope's `sequence`.
  - R2: the object key, see ADR 0002.
- Receivers keep the last applied sequence per blog and ignore anything at or below it.
- Payloads are full snapshots, so applying the same event twice gives the same result.
- `events.md` already states both rules; they become a tested contract.

### Delivery log

- New `transport_deliveries` table with: transport, first and last sequence, attempt number,
  outcome, HTTP status or error (truncated to 1000 characters), duration, and time.
- The console's Publishing page shows the last 50 attempts.
- `events:prune` deletes rows older than 14 days.

## Consequences

- A broken destination produces at most `max_attempts` failed sends, then one probe every
  5 minutes. A failed destination no longer floods the log or the queue.
- Delivery stays at-least-once. Duplicates are limited to a crash between a successful send and
  saving the position, and receivers absorb them through the delivery key.
- Owners learn about a suspended transport instead of discovering a stale blog.
- Cost: two schema changes, a new command, a new notification, and the Redis lock, which
  depends on ADR 0003.

## Alternatives considered

- **Skip poison events after N attempts:** rejected, because it breaks gapless ordering and
  silently loses content.
- **Laravel's job-level `$tries` and `backoff` only:** rejected. Job retries are lost when Redis
  restarts and are invisible in the console. The state has to live in `event_transports`.

## Implementation notes

- The lock uses the configured cache store (`Cache::lock`). Today that is the database store,
  which supports atomic locks. It moves to Redis with ADR 0003 without code changes.
- Code:
  - `App\Publishing\DeliveryPolicy`
  - `App\Jobs\DispatchEvents`
  - the `events:probe` command
  - `App\Notifications\TransportSuspended`
- Tests: `tests/Feature/Publishing/DeliveryPolicyTest.php`.
