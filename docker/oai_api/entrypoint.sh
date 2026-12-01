#!/bin/sh
set -e

LOG_DIR=/app/oai_api/var/log
mkdir -p "$LOG_DIR"
chown www-data:www-data "$LOG_DIR"
chmod 0775 "$LOG_DIR"
# top-level files only: leave archives/ (root-owned, created by logrotate) alone
find "$LOG_DIR" -maxdepth 1 -type f -exec chown www-data:www-data {} +

# drop root, run the original command (php-fpm)
exec su-exec www-data "$@"