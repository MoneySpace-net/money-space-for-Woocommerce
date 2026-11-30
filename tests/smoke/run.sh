#!/bin/sh
# Run the MoneySpace smoke tests inside the local WordPress container.
#
#   tests/smoke/run.sh                  # HPOS + legacy storage
#   tests/smoke/run.sh --modes=hpos     # one mode
#   tests/smoke/run.sh --verbose        # show every request
#
# Then, if node is installed on this machine, runs the QR page script test
# (tests/smoke/qr-page.test.js) against the script the PHP tests rendered.
#
# Environment:
#   MS_CONTAINER   container name (default: woo-webapp)
#   MS_PLUGIN_DIR  plugin path inside the container
#                  (default: /var/www/html/wp-content/plugins/money-space)
#
# LOCAL ONLY: the tests create and delete orders and switch order storage.

set -e
CONTAINER="${MS_CONTAINER:-woo-webapp}"
PLUGIN_DIR="${MS_PLUGIN_DIR:-/var/www/html/wp-content/plugins/money-space}"
HERE="$(cd "$(dirname "$0")" && pwd)"

rm -f "$HERE/.out/qr-page.js"
STATUS=0
docker exec -w /var/www/html "$CONTAINER" php "$PLUGIN_DIR/tests/smoke/run.php" "$@" || STATUS=$?

if command -v node >/dev/null 2>&1; then
    # Two time zones: the countdown must not depend on the device's zone.
    for tz in Asia/Bangkok America/New_York; do
        TZ="$tz" node "$HERE/qr-page.test.js" "$HERE/.out/qr-page.js" || STATUS=1
    done
else
    echo "node not found: QR page script test skipped"
fi

exit "$STATUS"
