#!/bin/sh
set -e

APP_DIR=${APP_DIR:-/var/www/backend}
cd "$APP_DIR"

echo "Starting Elasticsearch reindex ($(date -u +%FT%TZ))..."
php bin/console fos:elastica:populate --no-interaction

echo "Reindex completed successfully."