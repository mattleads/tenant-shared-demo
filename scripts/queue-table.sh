#!/usr/bin/env bash
# Part 4: the queue in each tenant's own database (tenant-doctrine://default) against the tenant streams on Redis
# (tenant-multi://). Five scenarios on the three tenants of one shared deployment, plus thirty more tenants for the
# polling one. Output in results/queue-table.txt. Needs Docker, PHP 8.4 and ab (Apache bench); about five minutes.
set -euo pipefail
cd "$(dirname "$0")/.."

A=11111111-1111-4111-8111-111111111111
B=22222222-2222-4222-8222-222222222222
C=33333333-3333-4333-8333-333333333333
export TZ=UTC TENANT_MODE=multi APP_ENV=prod
export DATABASE_URL='postgresql://app:app@127.0.0.1:55434/app?serverVersion=16&charset=utf8&tenantConnections=16'
REDIS_DSN='tenant-multi://127.0.0.1:56381?kind=main'
TABLE_DSN='tenant-doctrine://default?kind=main'
J='Content-Type: application/json'
S=http://127.0.0.1:8770
OUT=results/queue-table.txt
WEB_PID=
cleanup() { if [ -n "$WEB_PID" ]; then kill "$WEB_PID" 2>/dev/null || true; fi; }
trap cleanup EXIT

step() { printf '\n== %s\n' "$*" | tee -a "$OUT"; }
# SCENARIOS="1 4" scripts/queue-table.sh runs a subset
wanted() { [ -z "${SCENARIOS:-}" ] || [[ " $SCENARIOS " == *" $1 "* ]]; }
say() { printf '%s\n' "$*" | tee -a "$OUT"; }
now() { php -r 'echo microtime(true);'; }
redis() { docker compose exec -T redis redis-cli "$@"; }
psql_tenant() { docker compose exec -T database psql -U app -d "tenant_${1//-/_}" -Atc "$2"; }
psql_app() { docker compose exec -T database psql -U app -d app -Atc "$1"; }
post_note() { curl -s -o /dev/null -X POST -H "$J" -d "{\"body\":\"$2\"}" "$S/tenant_$1/notes"; }
clear_queues() {
    for k in $(redis --scan --pattern 'tenant-*'; redis --scan --pattern 'tenant:inflight:*'); do redis del "$k" >/dev/null; done
    for t in $(psql_app "select datname from pg_database where datname like 'tenant_%'"); do
        docker compose exec -T database psql -U app -d "$t" -Atc "delete from messenger_messages where queue_name in ('main', 'reports')" >/dev/null
    done
}
# web <dsn> [placement]: the shared web process on the given transport
web() {
    if [ -n "$WEB_PID" ]; then kill "$WEB_PID" 2>/dev/null || true; wait "$WEB_PID" 2>/dev/null || true; fi
    TENANT_PLACEMENT=${2:-shared-1} MESSENGER_TRANSPORT_DSN="$1" php -d variables_order=EGPCS -S 127.0.0.1:8770 -t public public/index.php >> var/log/web-queue-table.log 2>&1 &
    WEB_PID=$!
    until curl -s -o /dev/null "$S/health"; do php -r 'usleep(100000);'; done
}
# worker <dsn> <time-limit> <consume options...>; the caller waits on $W
worker() {
    local dsn=$1 limit=$2; shift 2
    : > var/log/handled.log
    MESSENGER_TRANSPORT_DSN="$dsn" MESSENGER_CONSUMER_NAME=shared-worker-1 bin/console messenger:consume async --keepalive=30 --time-limit="$limit" "$@" >> var/log/worker-queue-table.log 2>&1 &
    W=$!
}
handled() { sed 's/^/   /' var/log/handled.log | tee -a "$OUT"; }
xreadgroups() { redis info commandstats | tr -d '\r' | sed -n 's/^cmdstat_xreadgroup:calls=\([0-9]*\),.*/\1/p' | grep . || echo 0; }
failed_rows() { psql_tenant "$1" "select count(*) from messenger_messages where queue_name = 'failed'"; }
label() { case $1 in "$REDIS_DSN") echo "Redis streams";; "$TABLE_DSN") echo "queue table";; esac; }

[ -z "${SCENARIOS:-}" ] && : > "$OUT"
mkdir -p var/log
docker compose up -d --wait >/dev/null
composer install --no-interaction --quiet
for u in $A $B $C; do bin/console app:tenant:place "$u" shared-1 >/dev/null; done
bin/console app:tenants:migrate --concurrency=3 >/dev/null
bin/console cache:clear >/dev/null
clear_queues
say "symfony/messenger $(composer show symfony/messenger 2>/dev/null | awk '/^versions/{print $NF}'), PHP $(php -r 'echo PHP_VERSION;'), PostgreSQL $(psql_app 'show server_version'), $(date +%Y-%m-%d) UTC, APP_ENV=$APP_ENV"

if wanted 1; then
step "1. A request that crashes after dispatching: the note rolls back; does the message?"
for dsn in "$REDIS_DSN" "$TABLE_DSN"; do
    say "-- $(label "$dsn")"
    web "$dsn"
    before=$(failed_rows $A); notes=$(psql_tenant $A "select count(*) from note"); errors=$(grep -c 'not found' var/log/worker-queue-table.log || true)
    worker "$dsn" 12
    curl -s -o /dev/null -w "   POST /notes with crash:true -> HTTP %{http_code}\n" -X POST -H "$J" -d '{"body":"ghost","crash":true}' "$S/tenant_$A/notes" | tee -a "$OUT"
    php -r 'usleep(300000);'
    say "   queue right after the request: redis stream entries $(redis xlen tenant-$A 2>/dev/null || echo 0), table rows $(psql_tenant $A "select count(*) from messenger_messages where queue_name = 'main'")"
    wait $W
    say "   notes added: $(( $(psql_tenant $A "select count(*) from note") - notes )); messages that reached a handler:"; handled
    say "   worker log: $(( $(grep -c 'not found' var/log/worker-queue-table.log || true) - errors )) 'Note ... not found' errors (the handler, then two retries); failed rows in A's database: +$(( $(failed_rows $A) - before ))"
    clear_queues
done
fi

if wanted 2; then
step "2. What a POST /notes costs the request: two dispatches per note, no worker running (ab -n 200 -c 1, php -S)"
printf '{"body":"bench note"}' > var/bench-body.json
for dsn in "$REDIS_DSN" "$TABLE_DSN"; do
    web "$dsn"
    for i in 1 2 3 4 5; do post_note $A "warm"; done
    say "-- $(label "$dsn")"
    ab -q -n 200 -c 1 -p var/bench-body.json -T application/json "$S/tenant_$A/notes" 2>/dev/null | grep -E "Requests per second|Time per request:.*\(mean\)$|50%|99%" | sed 's/^/   /' | tee -a "$OUT"
    clear_queues
done
fi

if wanted 3; then
step "3. Sixty notes over three tenants queued, then one shared worker drains them: time from worker start to the last note processed"
run3() { # <dsn> <database url> <consume options...>
    local dsn=$1 url=$2; shift 2
    web "$dsn"
    for t in $A $B $C; do psql_tenant "$t" "delete from note where body like 'sixty%'" >/dev/null; done
    for i in $(seq 1 60); do case $(( (i - 1) % 3 )) in 0) t=$A;; 1) t=$B;; *) t=$C;; esac; post_note $t "sixty $i"; done
    local start; start=$(now)
    DATABASE_URL="$url" worker "$dsn" 60 "$@"
    while [ "$(psql_tenant $A "select count(*) from note where body like 'sixty%' and processed_at is null")$(psql_tenant $B "select count(*) from note where body like 'sixty%' and processed_at is null")$(psql_tenant $C "select count(*) from note where body like 'sixty%' and processed_at is null")" != "000" ]; do php -r 'usleep(50000);'; done
    local done_at; done_at=$(now)
    say "   all 60 notes processed $(php -r "printf('%.2f', $done_at - $start);") s after the worker was started (its boot included); handled.log spans $(head -1 var/log/handled.log | cut -c1-12) to $(tail -1 var/log/handled.log | cut -c1-12)"
    say "   backends on the tenant databases while handling: $(psql_app "select string_agg(datname || '=' || n, ', ' order by datname) from (select substr(datname, 8, 8) datname, count(*) n from pg_stat_activity where datname like 'tenant_%' group by 1) s")"
    kill $W 2>/dev/null || true; wait $W 2>/dev/null || true
    say "   last handled line: $(tail -1 var/log/handled.log)"
    clear_queues
}
say "-- Redis streams, tenantConnections=16"; run3 "$REDIS_DSN" "$DATABASE_URL"
say "-- queue table, tenantConnections=16"; run3 "$TABLE_DSN" "$DATABASE_URL"
say "-- queue table, tenantConnections=1 (a reconnect on every switch)"; run3 "$TABLE_DSN" 'postgresql://app:app@127.0.0.1:55434/app?serverVersion=16&charset=utf8'
say "-- Redis streams, tenantConnections=16, --concurrency=4"; run3 "$REDIS_DSN" "$DATABASE_URL" --concurrency=4
say "-- queue table, tenantConnections=16, --concurrency=4"; run3 "$TABLE_DSN" "$DATABASE_URL" --concurrency=4
fi

if wanted 4; then
step "4. An idle shared worker: what polling costs with 3 tenants and with 30, and how long the last tenant's note waits"
LAST=$(printf 'aaaaaaaa-0000-4000-8000-%012d' 30)
# idle <dsn> <placement> <tenantConnections>: 10 s of idle polling, then one note for the placement's last tenant
idle() {
    local dsn=$1 placement=$2 keep=$3 probe=$A
    [ "$placement" = shared-many ] && probe=$LAST
    web "$dsn" "$placement"
    TENANT_PLACEMENT=$placement DATABASE_URL="postgresql://app:app@127.0.0.1:55434/app?serverVersion=16&charset=utf8&tenantConnections=$keep" MESSENGER_TRANSPORT_DSN="$dsn" MESSENGER_CONSUMER_NAME=shared-worker-1 bin/console messenger:consume async --time-limit=45 >> var/log/worker-queue-table.log 2>&1 &
    local pid=$!
    php -r 'sleep(3);'
    psql_app "alter system set log_min_duration_statement = 0" >/dev/null; psql_app "select pg_reload_conf()" >/dev/null
    local since cmd0; since=$(date -u +%Y-%m-%dT%H:%M:%S); cmd0=$(xreadgroups)
    php -r 'sleep(10);'
    local cmd1 cpu until; cmd1=$(xreadgroups); cpu=$(ps -o cputime= -p $pid | tr -d ' '); until=$(date -u +%Y-%m-%dT%H:%M:%S)
    psql_app "alter system reset log_min_duration_statement" >/dev/null; psql_app "select pg_reload_conf()" >/dev/null
    local selects connects; selects=$(docker compose logs database --since "$since" --until "$until" 2>/dev/null | grep -c "execute <unnamed>: SELECT m.\* FROM messenger_messages" || true); connects=$(docker compose logs database --since "$since" --until "$until" 2>/dev/null | grep -c "statement: SET NAMES" || true)
    local t0 t1 waits=
    for n in 1 2 3 4 5; do
        psql_tenant "$probe" "delete from note where body = 'idle probe'" >/dev/null
        t0=$(now); post_note "$probe" "idle probe"
        while [ "$(psql_tenant "$probe" "select count(*) from note where body = 'idle probe' and processed_at is not null")" != "1" ]; do php -r 'usleep(20000);'; done
        t1=$(now); waits="$waits $(php -r "printf('%.2f', $t1 - $t0);")"
        php -r 'usleep(1300000);'
    done
    say "   $(label "$dsn"), $(TENANT_PLACEMENT=$placement bin/console app:tenants:list 2>/dev/null | grep -c 'served here' || true) tenants, tenantConnections=$keep: in 10 s idle, $(( cmd1 - cmd0 )) XREADGROUP calls, $selects queue SELECTs, $connects database connects, worker CPU time $cpu; five notes for the last tenant, 1.3 s apart, were processed after$waits s"
    kill $pid 2>/dev/null || true; wait $pid 2>/dev/null || true
}
for i in $(seq 1 30); do bin/console app:tenant:place "$(printf 'aaaaaaaa-0000-4000-8000-%012d' "$i")" shared-many >/dev/null; done
TENANT_PLACEMENT=shared-many bin/console app:tenants:migrate --concurrency=6 | tail -1 | sed 's/^/   /' | tee -a "$OUT"
say "   one XREADGROUP with BLOCK 1 on an empty stream takes: $(php -r '$r = new Redis(); $r->connect("127.0.0.1", 56381); $r->xgroup("CREATE", "probe-stream", "symfony", "0", true); $t = microtime(true); for ($i = 0; $i < 20; ++$i) { $r->xreadgroup("symfony", "c", ["probe-stream" => ">"], 1, 1); } printf("%.0f ms on average over 20 (redis hz=%s)", (microtime(true) - $t) * 50, $r->config("GET", "hz")["hz"]); $r->del("probe-stream");')"
for dsn in "$REDIS_DSN" "$TABLE_DSN"; do idle "$dsn" shared-1 16; idle "$dsn" shared-many 16; done
idle "$TABLE_DSN" shared-many 64
clear_queues
fi

say ""
say "done: $OUT"
