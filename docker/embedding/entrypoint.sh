#!/bin/sh
set -e
mkdir -p /var/log/embedding
chown appuser:appuser /var/log/embedding
find /var/log/embedding -maxdepth 1 -type f -exec chown appuser:appuser {} +
exec gosu appuser "$@"