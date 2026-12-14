# ADR 0003: Redis and Horizon for internal queues

- **Status:** Accepted (implemented)
- **Date:** 2026-12-07

## Context

- Queue, cache and sessions use the Postgres `database` driver.
- The ADR 0001 lock per transport works on the database cache, but adds load to the shared
  Postgres. So does the worker polling the `jobs` table every few seconds, and that database is
  shared with other Sysborg products.
- **Nobody can see the queues today.** Failed jobs are only visible with `queue:failed` on the
  VPS: there is no throughput, no wait time and no alert when the queue backs up. A queue panel
  is wanted in the console.
- The Sysborg VPS rule (skill `sysborg-vps-environment`): a project runs **its own** Redis on its
  `internal` network. The shared `redis_default` network is used only with explicit approval.
- The console already has an instance-administrator level: `users.is_admin`, the `admin` gate
  and the `/admin` area with password confirmation. Workspace owners and admins sit below it.

## Decision

### Redis

- Add a `sbblog-redis` container (`redis:7-alpine`) to `deploy/docker-compose.yml` and the local
  `docker-compose.yml`. It sits only on a new `internal` network, together with `sbblog-app`,
  `sbblog-queue` and `sbblog-scheduler`, and publishes no ports.
  - `appendonly yes` with `appendfsync everysec`, so queued jobs survive a restart.
  - `maxmemory 256mb` with `maxmemory-policy noeviction`. Jobs and Horizon's metrics must never
    be evicted silently: a full Redis fails loudly instead.
- Install the `redis` (phpredis) and `pcntl` extensions in both Dockerfiles, and set
  `REDIS_CLIENT=phpredis`. Horizon needs `pcntl`.
- `QUEUE_CONNECTION=redis` and `CACHE_STORE=redis`. Cache locks back the ADR 0001 lock,
  `withoutOverlapping()` and `onOneServer()`.
- Sessions stay on `database`. They hold sign-ins and trusted devices, and should survive losing
  Redis.
- `REDIS_QUEUE_RETRY_AFTER=180`.

### Horizon

- Add `laravel/horizon`. The `sbblog-queue` container runs `php artisan horizon` instead of
  `queue:work`.
- One supervisor on the `default` queue. Events, media and mail share it, because a post without
  its images is not worth publishing early.

  | Setting | Value | Why |
  | --- | --- | --- |
  | `balance` | `auto` | Scales processes with the backlog |
  | `minProcesses` / `maxProcesses` | 1 / 3 | Fits the shared VPS |
  | `timeout` | 150 | Above `DispatchEvents`' own 120 s and below `retry_after` (180) |
  | `tries` | 3 | `DispatchEvents` sets `$tries = 1` itself; the ADR 0001 policy owns its retries |
  | `memory` | 128 MB | Restarts a worker that leaks |

- **Retention:**
  - Recent and completed jobs: 60 minutes.
  - Failed jobs: 7 days.
  - Metrics snapshots: 24 hours.

  This keeps Redis small. Failed jobs are also kept durably in Postgres `failed_jobs`, through
  Horizon's failed-job provider.
- **Scheduler:** `horizon:snapshot` every 5 minutes, which feeds the throughput and runtime
  charts.
- **Deploy:** `deploy.sh` runs `php artisan horizon:terminate` after migrations. Running jobs
  finish, and the container restarts the workers on the new image. Without this, workers would
  keep running old code.
- **Alerts:** `waits` is set to 120 s for `redis:default`. A queue that backs up for longer sends
  Horizon's long-wait notification to `SBBLOG_ADMIN_ALERT_EMAIL`, through the existing mailer.

### Who can open the panel

- The panel lives at **`/admin/horizon`**, linked from the admin area.
- **Instance administrators only.** `HorizonServiceProvider` defines `viewHorizon` as the
  existing `admin` gate (`$user->is_admin`), in every environment including local.
- Horizon's route middleware matches the rest of `/admin`: `web`, `auth`, `auth.session`,
  `verified` and `password.confirm`. Opening the panel asks for the password again after the
  usual timeout.
- **Workspace owners and admins do not get access.** The queue is shared by every tenant, so job
  names, tags, payloads and failures cross workspaces. A tenant-level "my deliveries" view
  already exists for what a blog owner needs: the ADR 0001 delivery log and status in
  Publishing.
- **Rule for payloads:** jobs carry model IDs, never secrets or tokens. Horizon displays payloads
  to administrators, and this is the same rule as ADR 0005.
  - Today `WorkspaceInvitation` holds the plain invitation token, but it is sent synchronously, so
    it never reaches the queue.
  - If notifications become queued, the token must stay out of the payload. For example, the
    notification can carry the invitation ID and load the token only when sending.
- **CSP:** the console's CSP requires a nonce on every script. Horizon's dashboard must load
  under it.
  - If Horizon's layout doesn't carry the request nonce, only `/admin/horizon*` gets a relaxed
    `script-src` for Horizon's own published assets. No other route changes.
  - This is checked during implementation, in a real browser.

### What survives losing Redis

Redis only holds work in flight and Horizon's recent metrics. Durable state stays in Postgres:
the outbox, transport positions and suspension, media rows and failed jobs. Every kind of job can
be rebuilt:

| Job | How it comes back |
| --- | --- |
| `DispatchEvents` | `events:dispatch` requeues every transport that is behind, every minute |
| `BuildSnapshot` | `snapshots:build` daily |
| `ProcessMedia` | **new** `media:process-pending`, every 10 minutes, queues images that are still missing variants and are older than 10 minutes |
| Mail notifications | Lost. Only the transport-suspension notice matters, and the dashboard shows the suspension anyway |

## Consequences

- A queue panel with throughput, wait times, failed jobs with retry, and tags, for instance
  administrators.
- Alerts when the queue backs up, without any new monitoring stack.
- No more queue polling on the shared Postgres, and locks become cheap.
- One more container to run, and one more process to restart on deploy (`horizon:terminate`).
- CI and tests keep `QUEUE_CONNECTION=sync` and the `array` cache, so there is no Redis in the
  test pipeline. A test checks that only instance administrators can open `/admin/horizon`.
- `deploy.md` gains the Redis service, the env vars (`REDIS_HOST=sbblog-redis`,
  `SBBLOG_ADMIN_ALERT_EMAIL`) and the `horizon:terminate` step.

## Alternatives considered

| Option | Why not |
| --- | --- |
| **Keep the database queue** | No panel or alerts, and it keeps the polling and lock load on the shared Postgres. |
| **Redis with plain `queue:work`** (the first version of this ADR) | Fixes the load, but leaves the queue invisible. |
| **Open the panel to workspace admins** | The queue is shared by all tenants. They already have their own delivery view. |
| **A custom queue page in the console** | It would duplicate what Horizon already does well. |
| **The shared `redis_default`** | Not allowed without approval, and it would mix eviction policies with other products. |

## Implementation notes

- **Deploy:**
  - The plan was to run `horizon:terminate` in `deploy.sh`. But every deploy recreates
    `sbblog-queue`, because the image tag changes.
  - So Horizon is stopped by Docker's SIGTERM, with `stop_grace_period: 165s` (above the
    supervisor's 150 s timeout). Horizon finishes its running jobs on SIGTERM.
  - `deploy.sh` is unchanged.
  - **Both PHP-FPM base images stop containers with SIGQUIT**, which Horizon doesn't handle: it
    died on the spot and left the running job to be retried after `retry_after`. Both compose
    files set `stop_signal: SIGTERM` on the queue service.
  - Checked locally by stopping the container in the middle of a job: the job finished and
    Horizon exited with 0. Also checked that the production base image (s6 entrypoint) passes
    SIGTERM and gives the full grace period to an overridden command.
- **CSP:**
  - Horizon 5 accepts a nonce (`Horizon::cspNonce`). `SecurityHeaders` passes it the request's
    nonce on `/admin/horizon*`.
  - Horizon's bundled Vue compiles the dashboard's in-page templates at runtime (`new
    Function`), so those pages also get `'unsafe-eval'`, plus `https://fonts.bunny.net` for its
    font. No other route changes, and a test checks that.
  - The pages are admin-only and behind password confirmation.
- **Access:** `viewHorizon` uses the existing `admin` gate. Horizon's default free pass in
  `local` is removed.
- **Media sweep:** `ProcessMedia` now marks an image GD can't read as done (`variants = []`), so
  the sweep doesn't retry it forever. The sweep only looks at the last 7 days.
- **Code:**
  - `App\Providers\HorizonServiceProvider`
  - `config/horizon.php`
  - `App\Http\Middleware\SecurityHeaders`
  - `App\Console\Commands\ProcessPendingMedia`
- **Tests:** `tests/Feature/Admin/HorizonTest.php` and
  `tests/Feature/Content/PendingMediaTest.php`.
