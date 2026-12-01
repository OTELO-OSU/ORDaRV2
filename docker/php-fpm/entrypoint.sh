#!/bin/sh
set -e

APP_DIR=${APP_DIR:-/var/www/backend}
UPLOAD_DIR=${UPLOAD_DIR:-/var/www/uploads}
PHP_USER=${PHP_USER:-www-data}
PHP_GROUP=${PHP_GROUP:-www-data}

prepare_dir() {
	target_dir=$1

	if [ -n "$target_dir" ] && [ "${target_dir#/}" != "$target_dir" ]; then
		mkdir -p "$target_dir"
		chown -R "$PHP_USER:$PHP_GROUP" "$target_dir"
		chmod 0775 "$target_dir"
	fi
}

prepare_dir "$APP_DIR/var/cache"
prepare_dir "$APP_DIR/var/log"
prepare_dir "$UPLOAD_DIR"

NGINX_USER=${NGINX_USER:-nginx}
NGINX_GROUP=${NGINX_GROUP:-nginx}
CLIENT_BODY_DIR=${CLIENT_BODY_DIR:-/var/lib/nginx/tmp/client_body}
TMP_DIR=$(dirname "$CLIENT_BODY_DIR")
APP_DIR=${APP_DIR:-$PWD}
CONTAINER_ENV_FILE=/etc/profile.d/container-env.sh
CONTAINER_ROLE=${CONTAINER_ROLE:-app}


run_embargo_release() {
	if [ -f "$CONTAINER_ENV_FILE" ]; then
		. "$CONTAINER_ENV_FILE"
	fi
	cd "$APP_DIR" || return 1
	su-exec www-data php bin/console app:release-due-embargoes --no-interaction
}

# --- Role-specific startup ---
# CONTAINER_ROLE=app     -> the web-facing php-fpm container (cron, embargo job, messenger:setup-transports)
# CONTAINER_ROLE=worker  -> a messenger:consume worker (no cron, no embargo job — those belong to "app" only)
if [ "$CONTAINER_ROLE" = "worker" ]; then
	echo "Starting as messenger worker..."
	cd "$APP_DIR"
	exec su-exec www-data "$@"
fi

# --- app role: everything you already had ---
echo "Starting cron with baked-in /etc/crontabs/root..."
crond

echo "Ensuring messenger transports exist..."
su-exec www-data php bin/console messenger:setup-transports || true

echo "Running embargo release once on container startup..."
su-exec www-data php bin/console app:release-due-embargoes --no-interaction \
  >> "$APP_DIR/var/log/embargo-release.log" 2>&1 || true

exec su-exec www-data php-fpm