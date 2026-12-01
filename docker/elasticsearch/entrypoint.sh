#!/bin/sh
set -e

ES_UID=${ES_UID:-1000}
ES_GID=${ES_GID:-0}
DATA_DIR=${DATA_DIR:-/usr/share/elasticsearch/data}

mkdir -p "$DATA_DIR"
if [ "$(stat -c %u "$DATA_DIR")" != "$ES_UID" ]; then
	chown -R "$ES_UID:$ES_GID" "$DATA_DIR"
fi
chmod 0775 "$DATA_DIR"

LOG_DIR=${LOG_DIR:-/usr/share/elasticsearch/logs}
mkdir -p "$LOG_DIR"
chown "$ES_UID:$ES_GID" "$LOG_DIR"
chmod 0775 "$LOG_DIR"
# only top-level files in the logs dir
find "$LOG_DIR" -maxdepth 1 -type f -exec chown "$ES_UID:$ES_GID" {} +

# Drop root, then run the original image entrypoint
exec gosu "$ES_UID:$ES_GID" /bin/tini -- /usr/local/bin/docker-entrypoint.sh "$@"