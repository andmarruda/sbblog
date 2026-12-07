# ADR 0003: Redis for internal queues and locks

- **Status:** Proposed
- **Date:** 2026-12-07

## Context

- Queue, cache and sessions use the Postgres `database` driver.
- ADR 0001 needs a reliable lock per transport, and the database cache lock works but adds load
  to the shared Postgres.
- Polling the `jobs` table every few seconds from the worker is wasted load on a database
  shared with other Sysborg products.
- The Sysborg VPS rule (skill `sysborg-vps-environment`): a project runs **its own** Redis on
  its `internal` network. The shared `redis_default` network is used only with explicit
  approval.

## Decision

- Add a `sbblog-redis` container (`redis:7-alpine`) to `deploy/docker-compose.yml` and the local
  `docker-compose.yml`. It sits only on a new `internal` network, together with `sbblog-app`,
  `sbblog-queue` and `sbblog-scheduler`, and publishes no ports.
  - `appendonly yes` with `appendfsync everysec`, so queued jobs survive a restart.
  - `maxmemory 128mb` with `maxmemory-policy noeviction`. Jobs must never be evicted silently: a
    full Redis fails loudly instead.
- Install the `phpredis` extension in the `Dockerfile` (PECL) and set `REDIS_CLIENT=phpredis`.
- `QUEUE_CONNECTION=redis` and `CACHE_STORE=redis`. Cache locks back `Cache::lock()`, the
  scheduler's `withoutOverlapping()` and `onOneServer()`.
- Sessions stay on `database`. They hold sign-ins and trusted devices, and should survive losing
  Redis.
- `REDIS_QUEUE_RETRY_AFTER=180`, above the 120 s job timeout from ADR 0001.
- **One queue (`default`)** for events, media and mail. A post without its images is not worth
  publishing early, so there is no reason to prioritise events over media.
- The worker keeps `queue:work --tries=3 --max-time=3600`. Failed jobs stay in the Postgres
  `failed_jobs` table, where they are durable and visible.
- **No Horizon** for now. One worker on one queue doesn't need it. It can be added later without
  other changes.

### What survives losing Redis

Redis only holds work in flight. Durable state stays in Postgres: the outbox, transport
positions and suspension, media rows and failed jobs. Every kind of job can be rebuilt:

| Job | How it comes back |
| --- | --- |
| `DispatchEvents` | `events:dispatch` requeues every transport that is behind, every minute |
| `BuildSnapshot` | `snapshots:build` daily |
| `ProcessMedia` | **new** `media:process-pending`, every 10 minutes, queues images that are still missing variants and are older than 10 minutes |
| Mail notifications | Lost. Only the transport-suspension notice and invitations matter, and both are visible in the console anyway |

## Consequences

- No more queue polling on the shared Postgres, and locks become cheap.
- One more container to run, but it holds no data that needs a backup.
- CI and tests keep `QUEUE_CONNECTION=sync` and the `array` cache, so no Redis in the test
  pipeline.
- `deploy.md` gains the Redis service and its env vars. `.env` on the VPS needs `REDIS_HOST=sbblog-redis`.

## Alternatives considered

- **Keep the database queue:** it works at this scale. Rejected for the reasons above, and
  because ADR 0001's locks would add more database chatter.
- **The shared `redis_default`:** not allowed without approval, and it mixes eviction policies
  with other products.
- **Redis as the event transport to frontends:** not needed. ADR 0002 covers Cloudflare.
