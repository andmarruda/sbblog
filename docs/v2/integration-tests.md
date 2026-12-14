# SBBlog v2: real-world tests in Docker

The normal suite (`phpunit.xml`, `tests/Unit` and `tests/Feature`) uses fakes for Kafka and R2.
It proves the logic, but not that the console works against real services. Two more checks run
in CI on every pull request and every push to `main`
([`.github/workflows/integration.yml`](../../.github/workflows/integration.yml)). The deploy
workflow calls them, and nothing is deployed unless both pass.

## 1. Integration suite: `docker/ci/integration.sh`

The console, with no fakes, against the services in `docker/ci/compose.yml`:

| Service | Stands for |
| --- | --- |
| `postgres:17-alpine` | The production database |
| `redis:7-alpine` | Queues and Horizon (ADR 0003) |
| `apache/kafka:3.9.1` (KRaft, one node) | A Kafka provider. Port 9092 is `PLAINTEXT`; port 9094 is `SASL_PLAINTEXT` with `PLAIN`. Topics are not auto-created, as on managed providers. |
| `chrislusf/seaweedfs` | Cloudflare R2: the same S3 API and the same `aws-sdk-php` client |
| `webhook-sink` (`docker/ci/webhook-sink.php`) | A webhook receiver that records requests and can be told to fail |

Tests live in `tests/Integration` and run with `phpunit.integration.xml`. They skip themselves
unless `SBBLOG_INTEGRATION=1`, so they never run by accident outside Docker.

| Test | What it proves |
| --- | --- |
| `KafkaDeliveryTest` | Blog creation probes a real broker. Events arrive once, in order, on one partition, with the headers and a valid envelope. SASL works and a wrong password or missing topic is refused before saving. The console reads a real consumer group's lag. An unreachable broker keeps the position. |
| `CloudflareR2DeliveryTest` | The probe refuses bad keys and a missing bucket. A new blog gets a gzipped snapshot. Events are immutable objects with `head.json`, and a retry rewrites nothing. `applied.json` drives the consumer lag. Revoked keys suspend the transport under the ADR 0001 policy. |
| `WebhookDeliveryTest` | Signed batches that a receiver can verify. A failing receiver is suspended, and the probe resumes it without losing events. |
| `QueueAndMultiBlogTest` | `events:dispatch` queues on Redis and a worker delivers, as in production. **Five blogs in five places from one console** (Kafka, Kafka with SASL, R2, webhook and pull) each get only their own events. |

Run it locally (Docker required):

```
docker/ci/integration.sh
docker/ci/integration.sh --filter=Kafka
```

### The R2 test endpoint

`R2Connector` builds the endpoint from the account ID, so users can't point the console at other
hosts. For the suite, `SBBLOG_R2_ENDPOINT` replaces it with the SeaweedFS address. That variable is
**ignored when `APP_ENV=production`** (`tests/Unit/Publishing/R2ConnectorTest.php`).

## 2. Production image smoke test: `docker/ci/smoke.sh`

This builds the real `Dockerfile` and runs it as `deploy/docker-compose.yml` and `deploy.sh` do
on the VPS: `APP_ENV=production`, the master key as a Docker secret, and migrations in a
throwaway container. It then checks:

1. `/up` answers. The security headers (CSP, `X-Frame-Options`, `X-Content-Type-Options` and
   `Referrer-Policy`) are present. A fresh install opens `/setup`, guests are redirected, and
   `/.env` is not served.
2. Horizon reports `running`, the scheduler is up and there are no pending migrations.
3. Two articles published inside the image travel scheduler → Redis → Horizon → webhook, with
   valid signatures.
4. A pull frontend reads the same events from `/api/sync` over HTTP and its ack moves.
5. `snapshots:build` (deploy.sh's post-deploy step) produces a downloadable gzip snapshot.
6. Horizon stops cleanly on `SIGTERM`, as on every deploy.

```
docker/ci/smoke.sh                # builds ./Dockerfile
docker/ci/smoke.sh ghcr.io/andmarruda/sbblog:<sha>   # or tests an existing image
```

## What these tests don't cover

- **Cloudflare itself:** the R2 → Queue notification and the Worker that consumes it only exist
  inside Cloudflare. These need a test against a real account, with a test bucket and queue,
  once `@sbblog/core` exists.
- **Managed Kafka over TLS** (`SASL_SSL`, the only protocol allowed in production): the suite
  uses `SASL_PLAINTEXT`. The client code is the same, and TLS adds only librdkafka's OpenSSL.
- **The v1 import** against a copy of the real v1 database (`sbblog:import-v1 --dry-run`).
