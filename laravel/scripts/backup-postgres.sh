#!/usr/bin/env sh
set -eu

: "${PGHOST:=postgres}"
: "${PGPORT:=5432}"
: "${PGDATABASE:=homer}"
: "${PGUSER:=homer}"
: "${BACKUP_DIR:=/backups}"
: "${BACKUP_RETENTION_DAYS:=7}"
: "${BACKUP_ENCRYPTION_KEY:=}"

mkdir -p "$BACKUP_DIR"

file="$BACKUP_DIR/${PGDATABASE}-$(date -u +%Y%m%dT%H%M%SZ).dump"
pg_dump --format=custom --no-owner --no-privileges \
  --host="$PGHOST" --port="$PGPORT" --username="$PGUSER" --dbname="$PGDATABASE" \
  --file="$file"

pg_restore --list "$file" >/dev/null

if [ -n "$BACKUP_ENCRYPTION_KEY" ]; then
  command -v openssl >/dev/null 2>&1 || {
    echo "openssl is required when BACKUP_ENCRYPTION_KEY is set" >&2
    exit 1
  }
  encrypted="$file.enc"
  openssl enc -aes-256-cbc -pbkdf2 -salt -in "$file" -out "$encrypted" -pass env:BACKUP_ENCRYPTION_KEY
  rm -f "$file"
  file="$encrypted"
fi

sha256sum "$file" > "$file.sha256"

find "$BACKUP_DIR" -type f -name "${PGDATABASE}-*.dump*" \
  -mtime +"$BACKUP_RETENTION_DAYS" -delete

echo "backup written: $file"
