#!/usr/bin/env bash
# Phase 15: runs one race scenario with independent PHP processes (see race.php).
#   DB_DATABASE=sms_saas_p12b_testing tests/Concurrency/run.sh <scenario> [workers] [output dir]
set -euo pipefail
cd "$(dirname "$0")/../.."

scenario=$1
workers=${2:-8}
out=${3:-$(mktemp -d)}
mkdir -p "$out"

php tests/Concurrency/race.php reset > "$out/$scenario-reset.txt"
php tests/Concurrency/race.php setup "$scenario" > "$out/$scenario-setup.txt"

# Every worker boots the application first and then waits for the same moment.
start=$(php -r 'printf("%.3f", microtime(true) + 12);')
for i in $(seq 0 $((workers - 1))); do
    php tests/Concurrency/race.php work "$scenario" "$i" "$start" > "$out/$scenario-worker-$i.txt" 2>&1 &
done
wait

echo "== $scenario: setup"; cat "$out/$scenario-setup.txt"
echo "== $scenario: workers ($workers processes)"; cat "$out/$scenario"-worker-*.txt
echo "== $scenario: check"; php tests/Concurrency/race.php check "$scenario"
