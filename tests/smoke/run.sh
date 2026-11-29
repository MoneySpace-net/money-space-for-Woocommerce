#!/bin/sh
# Run the MoneySpace smoke tests inside the local WordPress container.
#
#   tests/smoke/run.sh                  # HPOS + legacy storage
#   tests/smoke/run.sh --modes=hpos     # one mode
#   tests/smoke/run.sh --verbose        # show every request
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

exec docker exec -w /var/www/html "$CONTAINER" php "$PLUGIN_DIR/tests/smoke/run.php" "$@"
