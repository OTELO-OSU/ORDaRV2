#!/bin/sh
set -eu

getenv() { tr '\0' '\n' < /proc/1/environ | sed -n "s/^$1=//p"; }
POSTGRES_USER=${POSTGRES_USER:-$(getenv POSTGRES_USER)}
POSTGRES_PASSWORD=${POSTGRES_PASSWORD:-$(getenv POSTGRES_PASSWORD)}
POSTGRES_DB=${POSTGRES_DB:-$(getenv POSTGRES_DB)}

BASE=/var/www/backups
DAILY="$BASE/daily";   mkdir -p "$DAILY"
WEEKLY="$BASE/weekly";  mkdir -p "$WEEKLY"
MONTHLY="$BASE/monthly"; mkdir -p "$MONTHLY"
YEARLY="$BASE/yearly";  mkdir -p "$YEARLY"

TMP="$DAILY/.tmp-$$.dump"
PGPASSWORD="$POSTGRES_PASSWORD" pg_dump -h database -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc -f "$TMP"

# Daily: always replaces the previous one
mv "$TMP" "$DAILY/ordar-daily.dump"

# Weekly: replace every Sunday (date +%u: 1=Mon ... 7=Sun; use %w for 0=Sun if you prefer)
if [ "$(date +%u)" = "7" ]; then
    cp "$DAILY/ordar-daily.dump" "$WEEKLY/.tmp.dump"
    mv "$WEEKLY/.tmp.dump" "$WEEKLY/ordar-weekly.dump"
fi

# Monthly: replace on the 1st of the month
if [ "$(date +%d)" = "01" ]; then
    cp "$DAILY/ordar-daily.dump" "$MONTHLY/.tmp.dump"
    mv "$MONTHLY/.tmp.dump" "$MONTHLY/ordar-monthly.dump"
fi

# Yearly: replace on Jan 1st
if [ "$(date +%m-%d)" = "01-01" ]; then
    cp "$DAILY/ordar-daily.dump" "$YEARLY/.tmp.dump"
    mv "$YEARLY/.tmp.dump" "$YEARLY/ordar-yearly.dump"
fi

echo "$(date -Is) backup ok: $(du -h "$DAILY/ordar-daily.dump" | cut -f1)"