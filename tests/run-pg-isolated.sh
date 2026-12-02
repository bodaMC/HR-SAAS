#!/usr/bin/env bash
# Phase 4.1: run the PostgreSQL suite in isolated processes and disposable databases.
#
# Why: ApprovalLifecycleConcurrencyTest uses DatabaseTruncation and commits its fixtures, which then leak into later
# RefreshDatabase tests that share the same database. Running it in its own process and database, and everything else on a
# second fresh database, removes the leak without changing any assertion or skipping any test.
#
# Safety: only databases named conure_qa_* are ever created, checked, used or dropped. Before each run the script verifies
# APP_ENV=testing, the resolved Laravel connection and `select current_database()`. It never touches any other database.
#
# Usage: PHP=php PGHOST=127.0.0.1 PGPORT=5433 PGUSER=postgres PGPASSWORD=x bash tests/run-pg-isolated.sh [LOGDIR]
set -u
PHP="${PHP:-php}"; export PGHOST="${PGHOST:-127.0.0.1}" PGPORT="${PGPORT:-5433}" PGUSER="${PGUSER:-postgres}"
LOG="${1:-/tmp/pg-isolated-logs}"; mkdir -p "$LOG"
SUFFIX="$(date +%s)_$$"
status=0

run_in_fresh_db() {
  local label="$1"; shift
  local db="conure_qa_${label}_${SUFFIX}"
  [[ "$db" =~ ^conure_qa_[a-z0-9_]+$ ]] || { echo "refusing database name $db"; return 2; }
  createdb "$db" || return 2
  export APP_ENV=testing DB_CONNECTION=pgsql DB_HOST="$PGHOST" DB_PORT="$PGPORT" DB_DATABASE="$db" DB_USERNAME="$PGUSER" DB_PASSWORD="${PGPASSWORD:-}" DB_URL=""
  [ ! -e bootstrap/cache/config.php ] || { echo "bootstrap/cache/config.php exists, refusing"; dropdb "$db"; return 2; }
  local seen
  seen="$($PHP -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo config("app.env"),"|",config("database.default"),"|",DB::selectOne("select current_database() as d")->d;')"
  if [ "$seen" != "testing|pgsql|$db" ]; then echo "identity check failed: $seen (expected testing|pgsql|$db)"; dropdb "$db"; return 2; fi
  echo "identity verified: $seen" | tee "$LOG/$label.identity.txt"
  "$PHP" vendor/bin/pest --compact "$@" >"$LOG/$label.log" 2>&1
  local rc=$?
  echo "$label exit=$rc" | tee "$LOG/$label.exit.txt"
  dropdb "$db"
  return $rc
}

# 1. The committing concurrency test: its own process and database.
run_in_fresh_db concurrency tests/Feature/ApprovalLifecycleConcurrencyTest.php || status=1
# 2. Every other test file: a second process on a fresh database.
mapfile -t others < <(find tests -name '*Test.php' ! -name ApprovalLifecycleConcurrencyTest.php | sort)
run_in_fresh_db rest "${others[@]}" || status=1
exit $status
