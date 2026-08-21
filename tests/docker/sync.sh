#!/usr/bin/env bash
# Copy the working tree of the module into a running cell, then clear the caches
# PrestaShop keeps for module metadata. Run after every edit.
#
# Every step that touches the container filesystem runs as ROOT, and that is not
# convenience. docker cp writes the files under the HOST uid, which is nobody
# inside the container, so the next run's rm is a user with no write permission
# on files it is trying to delete. Under set -e that aborts the script BEFORE
# the copy - it exits non-zero and prints an error, but a caller that only reads
# stdout sees a silent no-op and then tests the previous build. It has happened,
# and what it cost was an hour spent debugging a fix that was never in the cell.
#
# The cache directories are recreated and handed back to www-data for the same
# reason: a cache tree the web server cannot write leaves PrestaShop 9 fatal on
# every request, and the ps_accounts module fatals on a cache directory that is
# merely ABSENT, so the wipe has to put that one back.
set -euo pipefail
CELL="${1:-docker-ps91-1}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

# Not shipped, and a macOS one landing in the cell is what breaks the next rm.
find "$ROOT/noholdpay" -name '.DS_Store' -delete 2>/dev/null || true

docker exec -u root "$CELL" rm -rf /var/www/html/modules/noholdpay
docker cp "$ROOT/noholdpay" "$CELL:/var/www/html/modules/noholdpay"
docker exec -u root "$CELL" sh -c '
    chown -R www-data:www-data /var/www/html/modules/noholdpay
    rm -rf /var/www/html/var/cache/*
    mkdir -p /var/www/html/var/cache/dev/ps_accounts /var/www/html/var/cache/prod/ps_accounts
    chown -R www-data:www-data /var/www/html/var
'
echo "synced $ROOT/noholdpay -> $CELL"
