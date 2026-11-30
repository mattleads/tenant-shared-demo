#!/usr/bin/env bash
# Part 3: the shared deployment's workers on Symfony 8.2 with messenger:consume --concurrency.
# Four scenarios on three tenants of one shared deployment; each writes var/log/handled.log, one line per handled
# message (UTC time, child pid, tenant, what, connects so far in that process, databases kept open), and the whole
# run is copied to results/concurrency.txt. Needs Docker and PHP 8.4; about three minutes.
set -euo pipefail
cd "$(dirname "$0")/.."

A=11111111-1111-4111-8111-111111111111
B=22222222-2222-4222-8222-222222222222
C=33333333-3333-4333-8333-333333333333
export TZ=UTC TENANT_MODE=multi MESSENGER_TRANSPORT_DSN='tenant-multi://127.0.0.1:56381?kind=main'
export DATABASE_URL='postgresql://app:app@127.0.0.1:55434/app?serverVersion=16&charset=utf8&tenantConnections=16'
J='Content-Type: application/json'
S=http://127.0.0.1:8770
OUT=results/concurrency.txt
WEB_PID=
cleanup() { if [ -n "$WEB_PID" ]; then kill "$WEB_PID" 2>/dev/null || true; fi; }
trap cleanup EXIT

step() { printf '\n== %s\n' "$*" | tee -a "$OUT"; }
say() { printf '%s\n' "$*" | tee -a "$OUT"; }
now() { date +%H:%M:%S; }
post_note() { curl -s -o /dev/null -X POST -H "$J" -d "{\"body\":\"$2\"}" "$S/tenant_$1/notes"; }
post_job() { curl -s -o /dev/null -X POST -H "$J" -d "{\"seconds\":$2,\"label\":\"$3\"}" "$S/tenant_$1/jobs"; }
redis() { docker compose exec -T redis redis-cli "$@"; }
psql_tenant() { docker compose exec -T database psql -U app -d "tenant_${1//-/_}" -Atc "$2"; }
clear_streams() {
    for k in $(redis --scan --pattern 'tenant-*'; redis --scan --pattern 'tenant:inflight:*'); do
        redis del "$k" >/dev/null
    done
}
# worker <time-limit> <consume options...>: a shared worker that stops after the time limit; the caller waits on $W
worker() {
    local limit=$1; shift
    : > var/log/handled.log
    MESSENGER_CONSUMER_NAME=shared-worker-1 bin/console messenger:consume async --keepalive=30 --time-limit="$limit" "$@" >> var/log/worker-concurrency.log 2>&1 &
    W=$!
}
handled() { sed 's/^/   /' var/log/handled.log | tee -a "$OUT"; }
indexed() {
    for t in $A $B $C; do
        say "   tenant ${t:0:8}: $(psql_tenant "$t" "select string_agg(id || ' ' || body || (case when indexed_at is null then '' else ' INDEXED' end), ' | ' order by id) from note where body like '$1%'")"
    done
}

: > "$OUT"
mkdir -p var/log
docker compose up -d --wait >/dev/null
composer install --no-interaction --quiet
for u in $A $B $C; do bin/console app:tenant:place "$u" shared-1 >/dev/null; done
bin/console app:tenants:migrate --concurrency=3 >/dev/null
clear_streams
php -d variables_order=EGPCS -S 127.0.0.1:8770 -t public public/index.php >/dev/null 2>&1 &
WEB_PID=$!
until curl -s -o /dev/null "$S/health"; do php -r 'usleep(200000);'; done
say "symfony/messenger $(composer show symfony/messenger 2>/dev/null | awk '/^versions/{print $NF}'), PHP $(php -r 'echo PHP_VERSION;'), $(date +%Y-%m-%d) UTC"

step "1. Two notes, a plain worker and then a --concurrency=2 worker: each note in its own tenant's database"
worker 6; post_note $A "plain A"; post_note $B "plain B"; wait $W; handled
worker 6 --concurrency=2; post_note $A "parallel A"; post_note $B "parallel B"; wait $W; handled

step "2. Six notes over three tenants in one child: the per-message reset keeps the parked connections"
worker 6 --concurrency=1; for t in $A $B $C $A $B $A; do post_note $t "park"; done; wait $W; handled
say "   the same without tenantConnections=16 (every switch reconnects):"
DATABASE_URL='postgresql://app:app@127.0.0.1:55434/app?serverVersion=16&charset=utf8' worker 6 --concurrency=1
for t in $A $B $C $A $B $A; do post_note $t "park"; done; wait $W; handled

step "3. A 20 s job of tenant A, then 1 s jobs of B and C and a note of B: cold --concurrency=4 worker, then the same load warm"
worker 55 --concurrency=4
for round in cold warm; do
    post_job $A 20 "A-20-$round"; post_job $B 1 "B-1-$round"; post_job $C 1 "C-1-$round"; post_note $B "note during $round A-20"
    say "   posted the $round round at $(now)"
    php -r 'sleep(25);'
done
wait $W; handled

step "4. Ten notes over three tenants, IndexNote batched ten at a time on a --concurrency=2 worker: one UPDATE per tenant"
for t in $A $B $C; do psql_tenant "$t" "update note set indexed_at = null" >/dev/null; done
worker 8 --concurrency=2
for i in $(seq 1 10); do
    case $(( (i - 1) % 3 )) in 0) t=$A;; 1) t=$B;; *) t=$C;; esac
    post_note $t "batch $i"
done
say "   posted ten notes at $(now)"
wait $W; handled; indexed "batch "

say ""
say "done: results/concurrency.txt"
