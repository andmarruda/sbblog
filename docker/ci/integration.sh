#!/usr/bin/env bash
# Runs the real-world integration suite in Docker: PostgreSQL, Redis, Kafka, MinIO (R2) and a
# webhook receiver. Exits with the suite's status and always cleans up.
#
#   docker/ci/integration.sh                  whole suite
#   docker/ci/integration.sh --filter=Kafka   extra arguments go to Pest
set -euo pipefail
cd "$(dirname "$0")"

compose() { docker compose -f compose.yml "$@"; }
trap 'compose down -v --remove-orphans >/dev/null 2>&1 || true' EXIT

compose build tests
compose up -d --wait pgsql redis kafka minio webhook-sink
compose up --exit-code-from kafka-init kafka-init
compose up --exit-code-from minio-init minio-init

status=0
compose run --rm tests vendor/bin/pest --configuration=phpunit.integration.xml --colors=always "$@" || status=$?

if [[ $status -ne 0 ]]; then
  compose logs --no-color --tail=100 kafka minio webhook-sink || true
fi
exit $status
