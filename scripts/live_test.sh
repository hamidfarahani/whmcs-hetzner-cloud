#!/usr/bin/env bash
# Creates and deletes a real, billed Hetzner server using the module itself.
# Usage: RUN_LIVE=1 HCLOUD_TOKEN=... ./scripts/live_test.sh
set -euo pipefail
cd "$(dirname "$0")/.."

if [[ -n "${CI:-}" ]]; then
    echo 'Refusing to run the live test in CI.' >&2
    exit 1
fi
if [[ "${RUN_LIVE:-}" != 1 ]]; then
    echo 'SKIP: the live test creates a billed server. Set RUN_LIVE=1 to run it.'
    exit 0
fi
if [[ -z "${HCLOUD_TOKEN:-}" ]]; then
    echo 'HCLOUD_TOKEN is not set.' >&2
    exit 1
fi

exec php scripts/live_test.php
