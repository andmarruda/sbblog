#!/usr/bin/env bash
# Production-image smoke test. Builds (or takes) the real image and runs it the way
# deploy/deploy.sh does on the VPS, then checks the console end to end:
#
#   1. migrations in a throwaway container, then app + Horizon + scheduler start;
#   2. /up answers, security headers are there, a fresh install sends people to /setup;
#   3. Horizon and the scheduler are really running;
#   4. a published article travels scheduler → Redis → Horizon → webhook, signed;
#   5. a frontend pulls the same events over HTTP from /api/sync;
#   6. snapshots:build (deploy.sh's post-deploy step) works and the snapshot is downloadable.
#
# Usage: docker/ci/smoke.sh [image]   (without an image, builds ./Dockerfile as sbblog:smoke)
set -euo pipefail

cd "$(dirname "$0")"
ROOT="$(cd ../.. && pwd)"
export SMOKE_IMAGE="${1:-sbblog:smoke}"
WORK="$(mktemp -d)"
export SMOKE_ENV_FILE="$WORK/.env"
export SMOKE_MASTER_KEY_FILE="$WORK/master.key"
APP=http://127.0.0.1:18080
SINK=http://127.0.0.1:18081

compose() { docker compose -f smoke.compose.yml "$@"; }
step() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
fail() { printf '\n\033[1;31mSMOKE FAILED: %s\033[0m\n' "$*" >&2; exit 1; }

cleanup() {
  local status=$?
  if [[ $status -ne 0 ]]; then
    step "Logs (failure)"
    compose logs --no-color --tail=200 app queue scheduler || true
  fi
  compose down -v --remove-orphans >/dev/null 2>&1 || true
  rm -rf "$WORK"
  exit $status
}
trap cleanup EXIT

if [[ -z "${1:-}" ]]; then
  step "Building the production image"
  docker build -t "$SMOKE_IMAGE" "$ROOT"
fi

step "Production .env and master key (as in docs/v2/deploy.md)"
head -c 32 /dev/urandom | base64 > "$SMOKE_MASTER_KEY_FILE"
chmod 444 "$SMOKE_MASTER_KEY_FILE"
cat > "$SMOKE_ENV_FILE" <<EOF
APP_NAME=SBBlog
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
APP_URL=$APP
LOG_CHANNEL=stderr
DB_CONNECTION=pgsql
DB_HOST=pgsql
DB_PORT=5432
DB_DATABASE=sbblog
DB_USERNAME=sbblog
DB_PASSWORD=secret
SESSION_DRIVER=database
CACHE_STORE=redis
QUEUE_CONNECTION=redis
REDIS_CLIENT=phpredis
REDIS_HOST=redis
REDIS_PORT=6379
MAIL_MAILER=log
SBBLOG_ADMIN_ALERT_EMAIL=
# The receiver is a container on a private network.
SBBLOG_ALLOW_PRIVATE_WEBHOOKS=true
SMOKE_WEBHOOK_URL=http://webhook-sink:8080/hook
EOF

step "Databases"
compose up -d --wait pgsql redis webhook-sink

step "Migrations in a throwaway container (like deploy.sh)"
compose run --rm --no-deps -T app php artisan migrate --force
for seeder in LanguageSeeder PermissionSeeder RoleSeeder SocialNetworkSeeder ThemeSeeder; do
  compose run --rm --no-deps -T app php artisan db:seed --class="$seeder" --force
done

step "App, Horizon and scheduler"
compose up -d app queue scheduler

for i in $(seq 1 60); do
  if curl -fsS "$APP/up" >/dev/null 2>&1; then break; fi
  [[ $i == 60 ]] && fail "/up never answered"
  sleep 2
done
echo "/up is healthy"

step "HTTP checks"
# A fresh install sends everyone to /setup, so that is the page to inspect.
headers="$(curl -sS -D - -o /dev/null "$APP/setup")"
for header in content-security-policy x-content-type-options x-frame-options referrer-policy; do
  grep -qi "^$header:" <<<"$headers" || fail "missing $header on /setup"
done
if grep -qi '^x-powered-by' <<<"$headers"; then
  echo "::warning::X-Powered-By is sent; set expose_php=Off in the image"
fi
curl -fsS -o /dev/null -w '%{http_code}\n' "$APP/setup" | grep -q '^200$' || fail "/setup should open on a fresh install"
curl -sS -o /dev/null -w '%{http_code}' "$APP/dashboard" | grep -qE '^30[12]$' || fail "/dashboard must redirect guests"
curl -sS -o /dev/null -w '%{http_code}' "$APP/api/sync" | grep -q '^401$' || fail "/api/sync must refuse missing tokens"
if curl -fsS "$APP/.env" >/dev/null 2>&1; then fail ".env is served"; fi

step "Horizon and the scheduler are running"
for i in $(seq 1 30); do
  if compose exec -T app php artisan horizon:status 2>/dev/null | grep -qi running; then break; fi
  [[ $i == 30 ]] && fail "Horizon is not running"
  sleep 2
done
compose ps --status running --services | grep -qx scheduler || fail "scheduler is not running"
compose exec -T app php artisan migrate:status | grep -qi pending && fail "pending migrations after deploy"

step "Publish two articles (inside the production image)"
seed="$(compose exec -T -e SMOKE_WEBHOOK_URL=http://webhook-sink:8080/hook app php /smoke/seed.php | tail -n1)"
echo "$seed"
BLOG_ID="$(python3 -c 'import json,sys;print(json.loads(sys.argv[1])["blog_id"])' "$seed")"
TOKEN="$(python3 -c 'import json,sys;print(json.loads(sys.argv[1])["token"])' "$seed")"
[[ -n "$BLOG_ID" && -n "$TOKEN" ]] || fail "seed script did not return a blog and a token"

step "Scheduler → Redis → Horizon → webhook (waits for the next scheduler minute)"
delivered=""
for i in $(seq 1 75); do
  delivered="$(curl -fsS "$SINK/_requests")"
  if [[ "$delivered" != "[]" ]]; then break; fi
  [[ $i == 75 ]] && fail "the webhook never received the events (scheduler or Horizon not delivering)"
  sleep 2
done
python3 - "$delivered" "$BLOG_ID" <<'PY'
import hashlib, hmac, json, sys
requests, blog = json.loads(sys.argv[1]), sys.argv[2]
sequences = []
for r in requests:
    expected = "sha256=" + hmac.new(b"smoke-secret", r["body"].encode(), hashlib.sha256).hexdigest()
    assert r["headers"].get("x-sbblog-signature") == expected, "bad webhook signature"
    assert r["headers"].get("x-sbblog-blog") == blog, "webhook for the wrong blog"
    sequences += [e["sequence"] for e in json.loads(r["body"])["events"]]
assert sequences == sorted(set(sequences)) and len(sequences) >= 2, f"unexpected sequences {sequences}"
print(f"webhook delivered sequences {sequences}, signatures valid")
PY

step "Pull frontend over HTTP"
pulled="$(curl -fsS -H "Authorization: Bearer $TOKEN" "$APP/api/sync")"
python3 - "$pulled" "$BLOG_ID" <<'PY'
import json, sys
body, blog = json.loads(sys.argv[1]), sys.argv[2]
assert body["blog_id"] == blog
types = [e["type"] for e in body["events"]]
assert types.count("article.published") == 2, types
print(f"pulled {len(types)} events: {types}")
PY
curl -fsS -X POST -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"sequence": 1}' "$APP/api/sync/ack" | grep -q '"last_acked_sequence":1' || fail "ack did not move"

step "Post-deploy snapshot (deploy.sh's last step)"
compose exec -T app php artisan snapshots:build
for i in $(seq 1 30); do
  code="$(curl -sS -o "$WORK/snapshot.json.gz" -w '%{http_code}' -H "Authorization: Bearer $TOKEN" "$APP/api/sync/snapshot")"
  [[ "$code" == 200 ]] && break
  [[ $i == 30 ]] && fail "snapshot never became available (got $code)"
  sleep 2
done
gzip -t "$WORK/snapshot.json.gz" || fail "snapshot is not valid gzip"

step "Graceful stop of Horizon (SIGTERM, as on every deploy)"
compose stop -t 60 queue
compose ps -a queue --format '{{.State}} {{.ExitCode}}' | grep -q '^exited 0$' || fail "Horizon did not stop cleanly on SIGTERM"

printf '\n\033[1;32mSmoke test passed.\033[0m\n'
