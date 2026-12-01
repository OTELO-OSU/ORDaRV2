#!/bin/sh
set -e

if [ "$(id -u)" = "0" ]; then
    LOG_DIR=/var/log/postgresql
    mkdir -p "$LOG_DIR"
    chown postgres:postgres "$LOG_DIR"
    chmod 0750 "$LOG_DIR"
    # top-level files only: leave archives/ (root-owned) alone
    find "$LOG_DIR" -maxdepth 1 -type f -exec chown postgres:postgres {} +
fi

# original entrypoint: handles init, then drops to the postgres user
exec docker-entrypoint.sh "$@"