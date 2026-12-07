# Architecture decision records

Each record states one decision, why it was taken, and what it costs. A record is never
rewritten after it is accepted: a later record supersedes it.

| ADR | Title | Status |
| --- | --- | --- |
| [0001](0001-transport-delivery-policy.md) | Transport delivery policy: bounded retries, suspension and no concurrent delivery | Accepted |
| [0002](0002-cloudflare-edge-transport.md) | Deliver events to Cloudflare through R2, not Kafka | Proposed |
| [0003](0003-redis-internal-queues.md) | Redis for internal queues and locks | Proposed |
| [0004](0004-edge-frontends-core-and-templates.md) | Blog frontends on Cloudflare Workers: `@sbblog/core` and templates | Proposed |

## Implementation order (once accepted)

1. **ADR 0003:** add the `sbblog-redis` container, the `phpredis` extension, and switch the queue
   and cache. Add a sweep that requeues media without variants.
2. **ADR 0001:** add the delivery columns and the `transport_deliveries` table. Rewrite
   `DispatchEvents` with a lock, a time budget and the retry and suspension rules. Add
   `events:probe`, the "Resume" action and the suspension notice, plus tests.
3. **ADR 0002:**
   - Add the `r2` driver and the R2 transport form.
   - Mirror snapshots to R2.
   - Read `applied.json` and show the lag on the dashboard.
   - Remove the Kafka, NATS and Redis stubs.
   - Document the bucket layout in `events.md`.
4. **ADR 0004:** separate repository, outside the backend release. It starts with the bucket
   layout and the D1 schema fixed by 0002.
