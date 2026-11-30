#!/bin/sh
# run with: bash tools/run_tests_isolated.sh
# One phpunit process per test file: no memory build-up across 600 tests, no shared test.sqlite state.
# Never run two of these (or any phpunit) at the same time: tests/bootstrap.php recreates test.sqlite.
cd "$(dirname "$0")/.." || exit 2
pass=0; fail=0; failed=()
for f in $(find tests/unit tests/feature -name '*Test.php' | sort); do
  out=$(php vendor/phpunit/phpunit/phpunit --no-progress "$f" 2>&1); code=$?
  if [ $code -eq 0 ]; then pass=$((pass+1)); echo "PASS $f"; else fail=$((fail+1)); failed+=("$f"); echo "FAIL $f"; echo "$out" | rg -m3 "^[0-9]+\)|Error|Failed asserting" | cut -c1-220; fi
done
echo "files passed=$pass failed=$fail"
[ $fail -eq 0 ] || { printf 'FAILED: %s\n' "${failed[@]}"; exit 1; }
