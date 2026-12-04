#!/usr/bin/env sh
set -eu

: "${BACKUP_DIR:=/backups}"
: "${BACKUP_INTERVAL_SECONDS:=86400}"

file="$BACKUP_DIR/.last-success"
[ -r "$file" ] || {
  echo "no successful backup yet" >&2
  exit 1
}

last="$(cat "$file")"
case "$last" in
  ''|*[!0-9]*)
    echo "invalid backup timestamp" >&2
    exit 1
    ;;
esac

now="$(date -u +%s)"
max_age=$((BACKUP_INTERVAL_SECONDS + 3600))
if [ $((now - last)) -gt "$max_age" ]; then
  echo "last successful backup is too old" >&2
  exit 1
fi
