#!/usr/bin/env bash
set -euo pipefail

# The runner clears RUNNER_TEMP after the job. Keep the two suites separate
# so each revision exercises its own public API and test fixtures.
baseline=$(mktemp -d "$RUNNER_TEMP/cycle-bench.XXXXXXXX")
ref=$(git rev-parse --verify --end-of-options "$BENCH_BASELINE^{commit}")
git archive "$ref" src benchmarks tests phpbench.json.dist | tar -x -C "$baseline"
ln -s "$PWD/vendor" "$baseline/vendor"

run_suite() (
    label=$1
    shift
    log="$RUNNER_TEMP/cycle-bench-$label.log"
    if [[ $label == baseline* ]]; then
        cd "$baseline"
        export CYCLE_BENCH_SOURCE_ROOT="$baseline/src"
        echo "$label $ref"
    else
        unset CYCLE_BENCH_SOURCE_ROOT
        echo "$label $GITHUB_SHA"
    fi
    php vendor/bin/phpbench run --config=phpbench.json.dist --report=aggregate --report=env "$@" 2>&1 | tee "$log"
    grep -Eq 'Subjects: [1-9][0-9]*,' "$log"
)

run_suite baseline "$@"
run_suite current "$@"
if [[ ${CYCLE_TEST_DB_DRIVER:-} == postgres ]]; then
    # Reverse the order to expose warm-up and runner-load drift.
    run_suite current-repeat "$@"
    run_suite baseline-repeat "$@"
fi
