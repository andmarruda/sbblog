#!/usr/bin/env bash
# Runs the real-world integration suite in Docker: PostgreSQL, Redis, Kafka, SeaweedFS (R2) and a
# webhook receiver. Exits with the suite's status and always cleans up.
#
#   docker/ci/integration.sh                  whole suite
#   docker/ci/integration.sh --filter=Kafka   extra arguments go to Pest
set -euo pipefail
cd "$(dirname "$0")"

compose() { docker compose -f compose.yml "$@"; }
trap 'compose down -v --remove-orphans >/dev/null 2>&1 || true' EXIT

compose build tests
compose up -d --wait pgsql redis kafka s3 webhook-sink
compose up --exit-code-from kafka-init kafka-init

REPORT="$(mktemp -d)"
chmod 777 "$REPORT"
status=0
compose run --rm -v "$REPORT:/report" tests \
  vendor/bin/pest --configuration=phpunit.integration.xml --colors=always --log-junit=/report/junit.xml "$@" || status=$?

# ext-rdkafka can segfault (139) while PHP shuts down, after every test has finished: librdkafka
# threads outlive the extension. The JUnit report decides in that case, and CI shows a warning.
if [[ $status -eq 139 && -s "$REPORT/junit.xml" ]]; then
  if python3 -c '
import sys, xml.etree.ElementTree as ET
root = ET.parse(sys.argv[1]).getroot()
suite = root if root.tag == "testsuite" else root.find("testsuite")
tests, failures, errors = (int(suite.get(k, 0)) for k in ("tests", "failures", "errors"))
print(f"JUnit: {tests} tests, {failures} failures, {errors} errors")
sys.exit(0 if tests > 0 and failures == 0 and errors == 0 else 1)
' "$REPORT/junit.xml"; then
    echo "::warning::PHP segfaulted at shutdown (ext-rdkafka) after all integration tests passed."
    status=0
  fi
fi
rm -rf "$REPORT"

if [[ $status -ne 0 ]]; then
  compose logs --no-color --tail=100 kafka s3 webhook-sink || true
fi
exit $status
