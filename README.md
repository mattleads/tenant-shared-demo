# tenant-shared-demo

One Symfony codebase (8.1 in parts 1 and 2, 8.2 in part 3) that runs two ways:

- **dedicated** (`TENANT_MODE=single`): one deployment per tenant, as most database-per-tenant apps run today;
- **shared** (`TENANT_MODE=multi`): one deployment serves every tenant placed on it, each request and each queued
  message naming its own tenant.

Every tenant keeps its own PostgreSQL database and its own Redis stream in both modes. Only the processes are shared.
Nothing in the controllers, handlers or repositories knows about tenants: the tenant is resolved once per request or
message, and a DBAL connection wrapper, a cache decorator and a Messenger transport follow it.

This is the companion repository of the article *"Database per Tenant, Process per Nobody: Running Many Symfony
Tenants in One Deployment"*. It is a demo, not a library: copy what you need.

## Run it

Requires PHP 8.4, Composer and Docker.

```bash
composer install
scripts/demo.sh        # the whole scenario, about a minute
```

The script starts Postgres (port 55434) and Redis (port 56381), places tenants `1111…`, `2222…` and `3333…` on the
shared deployment `shared-1` and tenant `4444…` on a dedicated one, migrates every tenant database in parallel, starts
one shared web process, two shared workers and the dedicated tenant's web process, then walks through the checks
below. Stop with Ctrl-C; `docker compose down` removes the containers (`-v` also removes the data).

## What it shows

**The same process, a different database per path prefix.**

```
GET /tenant_11111111-…/whoami
{"tenant":"11111111-…","database":"tenant_11111111_1111_4111_8111_111111111111","basePath":"/tenant_11111111-…","notesUrl":"/tenant_11111111-…/notes"}
GET /tenant_22222222-…/whoami
{"tenant":"22222222-…","database":"tenant_22222222_2222_4222_8222_222222222222", …}
```

The prefix becomes the request's base path (`Kernel::handle` + `TenantPathPrefix`), so routes have no prefix and
generated URLs keep it. A path without a prefix, or with a tenant placed elsewhere, is a 404 on the shared deployment;
only `/health` is open.

**The same worker, each message in its tenant's database.** Two notes posted for A and B one after the other are
both handled by worker pid 95790, and each `processedBy` stamp lands in the right database:

```
A sees: [{"id":2,"body":"hello from A","processedBy":"MacBookPro16.local:95790", …}]
B sees: [{"id":1,"body":"hello from B","processedBy":"MacBookPro16.local:95790", …}]
```

**One cache pool, a namespace per tenant.** `/notes/stats` is cached for 60 s; A and B get their own entry.

**Fair use.** With `TENANT_INFLIGHT_CAP=1`, tenant A queues four 4-second jobs and tenant B posts a note half a
second later. B's note is processed in the same second by the second worker, while A's jobs run one at a time:

```
B note created 20:37:28, processed 20:37:28 by MacBookPro16.local:95981
in flight for A right now: 1
[20:37:32] slow job A-1 for tenant 11111111 done by pid 95790
[20:37:36] slow job A-2 …   [20:37:40] slow job A-3 …   [20:37:44] slow job A-4 …
```

**Failures stay in the tenant.** The failure transport is `doctrine://default`, and the tenant is still set when the
failure is sent, so a failing job of B ends in B's own `messenger_messages` table (`queue_name = failed`), never in a
shared one. `bin/console app:tenant:failed <uuid> show|retry|remove` runs Symfony's own command inside that tenant.

**What a tenant switch costs** (`app:bench:switch`, Postgres in Docker on a laptop):

```
300 queries on one tenant:            0.199 ms per query
300 queries switching tenant each time: 6.474 ms per query (299 reconnects)
cost of a tenant switch: 6.27 ms
```

A switch is a reconnect. Workers read tenants in rotation, so a busy shared worker pays this per message; see the
article for when that matters and what to do about it.

**Process memory** (RSS, PHP 8.4, dev mode): a worker 49 to 65 MB, a web process 42 to 55 MB. A dedicated deployment
needs its own copies of these per tenant; the shared one needs one set per placement.

## Where to look

| Concern | Class |
|---|---|
| Who the request or message is for | `src/Tenant/TenantContext.php`, `Tenant.php` |
| Prefix → base path | `src/Tenant/TenantPathPrefix.php`, `src/Kernel.php` |
| Request → tenant, 404 rules | `src/Tenant/TenantRequestListener.php`, `TenantResolver/*` |
| Which tenants this deployment serves | `src/Tenant/PlacementReader.php` (Redis hash `tenant:placement`) |
| Database follows the tenant | `src/Tenant/TenantConnection.php` (DBAL `wrapper_class`) |
| Cache follows the tenant | `src/Tenant/TenantAwareCache.php` (decorates `cache.app`) |
| Workers read every tenant's stream | `src/Tenant/Messenger/MultiTenantTransport.php`, `…Factory.php` |
| Workers read every tenant's queue table (part 4) | `src/Tenant/Messenger/MultiTenantDoctrineTransport.php`, `…Factory.php` |
| Worker sets and clears the tenant | `src/Tenant/Messenger/TenantWorkerListener.php`, `TenantStamp.php` |
| Per-tenant in-flight cap | `src/Tenant/Messenger/FairUse.php` |
| Migrate every tenant, one process each | `src/Command/TenantsMigrateCommand.php` |
| Tests against two real tenants | `tests/TwoTenantIsolationTest.php`, `tests/TenantQueueTableTest.php` (`bin/phpunit`, after `scripts/demo.sh` placed and migrated the tenants) |

## Notes

- The PHP built-in server does not copy process environment variables into `$_SERVER` unless `variables_order`
  contains `E`; the scripts pass `-d variables_order=EGPCS`. php-fpm and FrankenPHP need nothing special.
- A worker that dies mid-message leaves its tenant's in-flight slot taken until the key's TTL (3 minutes) expires;
  `--keepalive` refreshes it while a long message is handled. That is the trade-off for a cap that costs one Redis
  `GET` per poll.
- `migrations/` is generated against tenant `1111…` in single mode and applied to every tenant by
  `app:tenants:migrate`, each in its own process with `TENANT_MODE=single TENANT_UUID=<uuid>`.

## Part 2: FrankenPHP worker mode and kept connections

The companion of the second article, *"One Kernel for Every Tenant: FrankenPHP Worker Mode for Database-per-Tenant
Symfony 8.1"*. The same code runs under FrankenPHP (`docker/frankenphp/Dockerfile`, classic or worker mode by
`FRANKENPHP_CONFIG`), with php-fpm behind nginx as the baseline (`docker/fpm`, `docker/nginx`). `symfony/runtime` 8.1
detects worker mode on its own; no extra package.

`DATABASE_URL=...&tenantConnections=16` makes `TenantConnection` keep up to 16 open connections, one per tenant
database, instead of closing on every switch. It only pays in a process that lives across requests (FrankenPHP
worker, Messenger worker); the default of 1 is right for php-fpm.

```
scripts/bench.sh                      # four deployments, wrk rotating three tenants, results in bench/
PG_SSLMODE=disable scripts/bench.sh   # same without SSL negotiation on connect
```

`/whoami` reports `runtime` (`web=1` or `web=1&worker=1`), `connects` (driver connections this thread opened) and
`open` (databases with an open connection). `tests/TenantConnectionKeepTest.php` covers the kept connections and the
transaction guard. Results of the run used in the article: `bench/results-2026-11-12-sslmode-prefer.md`.

State that must not outlive a request is cleared on `kernel.terminate`: the tenant context, and a transaction a controller left open by throwing between `beginTransaction()` and `commit()`. Doctrine's reset recreates the entity manager but keeps the connection, so without the rollback the worker's next request would run inside that transaction, or hit the transaction guard when it is for another tenant. The rollback logs a warning; `TwoTenantIsolationTest` covers it with one kernel serving two requests.

## Part 3: one parallel worker for every tenant (Symfony 8.2)

The companion of the third article, on `messenger:consume --concurrency`, which Symfony 8.2 added. The parent process
fetches, acks and retries; the handlers run in child processes booted through `bin/console`. Three things followed
for a shared deployment, each with a scenario in `scripts/concurrency.sh` (about three minutes, output in
`results/concurrency.txt`):

- **The tenant must travel with the envelope.** `TenantWorkerListener` sets the tenant on `WorkerMessageReceivedEvent`,
  which fires in the parent, so the handlers in the children saw no tenant and every message retried
  (`results/concurrency-without-middleware.txt`). `TenantMiddleware` sets it again from the `TenantStamp`, in the
  process that runs the handlers; the listener stays for the retry and failure sends, which happen in the parent.
- **A tenant's slow first message holds the other tenants.** The worker runs the first message of each class alone,
  as a probe, and holds the next messages of that class until it returns. The affinity key is bus, transport and
  class; it knows nothing about tenants. On a cold worker, tenant A's 20 s job held B's and C's 1 s jobs for 21 s
  and, through the in-flight cap, B's note for 23 s. Warm, the same load ran at once.
- **A batch can cross tenants.** A batching class is pinned to one child, so one batch holds messages of several
  tenants, and the flush is dispatched with the envelope of one of them. The first `IndexNotesHandler` marked rows
  of other tenants' ids in that tenant's database (`results/concurrency-naive-batch.txt`). The handler now
  remembers the tenant each message arrived for and flushes one UPDATE per tenant. A batched message is exempt from
  the in-flight cap (`TENANT_INFLIGHT_EXEMPT`): it is acked only when the batch flushes, and the parent's idle flush
  waits 30 s.

The per-message service reset in a child clears the entity manager and keeps the DBAL connection, so
`tenantConnections=16` still pays: six notes over three tenants in one child opened three connections, not six.

## Part 4: the queue in each tenant's own database

The companion of the fourth article. Every tenant already has its own PostgreSQL database; with Symfony's Doctrine
transport the queue can live there too, as the `messenger_messages` table that the failure transport has used since
part 1. `MESSENGER_TRANSPORT_DSN=doctrine://default?queue_name=main` does it on a dedicated deployment, and
`tenant-doctrine://default?kind=main` (`MultiTenantDoctrineTransport`) on a shared one: one Doctrine transport over the
one `TenantConnection`, with the tenant set around every fetch, ack and send, polling the placed tenants in rotation as
the Redis `tenant-multi://` transport does. Broker-specific transport options moved from `messenger.yaml` into the
DSNs, so one config serves both brokers.

`scripts/queue-table.sh` compares the two on the three tenants of `shared-1`, plus thirty more on `shared-many`
(about five minutes, output in `results/queue-table.txt`; `SCENARIOS="1 4"` runs a subset):

- **A request that crashes after dispatching.** `POST /notes` now writes the note and dispatches its two messages in
  one transaction (`crash: true` throws after the dispatch). On Redis the stream entry survives the rollback: the
  worker handles a note that does not exist, retries it twice and parks it in the failed queue. On the queue table
  the messages roll back with the note.
- **What the dispatch costs the request**, `ab` against `php -S`, two inserts in the request's transaction against
  two `XADD`s.
- **Sixty notes over three tenants drained by one worker**, with kept connections, with a reconnect on every switch
  (`tenantConnections=1`: 147 connects for 60 notes), and with `--concurrency=4`.
- **An idle worker polling 3 and 30 tenants.** `XREADGROUP ... BLOCK 1` on an empty stream returns after about
  100 ms, not 1 ms, because Redis checks blocked clients' timeouts at `hz` (10 per second), so a pass over thirty
  tenants takes three seconds and a message for the last tenant waits that long. The queue table polls thirty tenants
  in a quarter of a second, but only if the worker keeps a connection per tenant (`tenantConnections` at least the
  number of tenants it serves); below that, every poll is a reconnect.

Also fixed in this part: `TenantMiddleware` now puts back the tenant it found instead of clearing it. On a plain worker
(no `--concurrency`) the listener and the middleware run in the same process, and clearing left the failure-transport
send of a failed message without a tenant.
