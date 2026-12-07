#!/usr/bin/env sh
set -eu

: "${PGHOST:=postgres}"
: "${PGPORT:=5432}"
: "${PGDATABASE:=homer}"
: "${PGUSER:=homer}"
: "${RESTORE_CONFIRM:=}"
: "${BACKUP_ENCRYPTION_KEY:=}"

if [ "$RESTORE_CONFIRM" != "yes" ]; then
  echo "Refusing to restore without RESTORE_CONFIRM=yes" >&2
  exit 1
fi

source="${1:-}"
if [ -z "$source" ] || [ ! -f "$source" ]; then
  echo "Usage: RESTORE_CONFIRM=yes $0 /path/to/database.dump[.enc]" >&2
  exit 1
fi

if [ -f "$source.sha256" ]; then
  (
    cd "$(dirname "$source")"
    sha256sum -c "$(basename "$source").sha256"
  )
fi

cleanup=""
case "$source" in
  *.enc)
    command -v openssl >/dev/null 2>&1 || {
      echo "openssl is required to restore an encrypted backup" >&2
      exit 1
    }
    if [ -z "$BACKUP_ENCRYPTION_KEY" ]; then
      echo "BACKUP_ENCRYPTION_KEY is required for an encrypted backup" >&2
      exit 1
    fi
    cleanup="$(mktemp)"
    trap 'rm -f "$cleanup"' EXIT
    openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -in "$source" -out "$cleanup" \
      -pass env:BACKUP_ENCRYPTION_KEY
    source="$cleanup"
    ;;
esac

pg_restore --clean --if-exists --no-owner --no-privileges \
  --host="$PGHOST" --port="$PGPORT" --username="$PGUSER" --dbname="$PGDATABASE" \
  "$source"
