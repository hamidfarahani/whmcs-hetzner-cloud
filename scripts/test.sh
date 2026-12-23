#!/usr/bin/env bash
# Runs syntax checks and the PHPUnit suite. Never contacts the Hetzner API.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1

log="$(mktemp)"
trap 'rm -f "$log"' EXIT
failed=0

check() {
    local name="$1"
    shift
    if "$@" >"$log" 2>&1; then
        printf 'PASS  %s\n' "$name"
    else
        printf 'FAIL  %s\n' "$name"
        sed 's/^/      /' "$log"
        failed=1
    fi
}

# shellcheck disable=SC2329 # called through check
lint() {
    local file status=0
    while IFS= read -r -d '' file; do
        php -l "$file" || status=1
    done < <(find modules tests scripts -name '*.php' -not -path '*/novnc/*' -print0)
    return "$status"
}

if [[ ! -x vendor/bin/phpunit ]]; then
    check 'composer install' composer install --no-interaction --no-progress
fi
check 'php syntax' lint
check 'phpunit' vendor/bin/phpunit --colors=never
grep -E '^(OK|Tests:)' "$log" | sed 's/^/      /'

if [[ "$failed" -eq 0 ]]; then
    echo 'RESULT: PASS'
else
    echo 'RESULT: FAIL'
fi
exit "$failed"
