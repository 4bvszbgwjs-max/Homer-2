#!/usr/bin/env sh
set -eu

: "${PGHOST:=postgres}"
: "${PGPORT:=5432}"
: "${PGDATABASE:=homer}"
: "${PGUSER:=homer}"
: "${BACKUP_DIR:=/backups}"
: "${BACKUP_RETENTION_DAYS:=7}"

mkdir -p "$BACKUP_DIR"

file="$BACKUP_DIR/${PGDATABASE}-$(date -u +%Y%m%dT%H%M%SZ).dump"
pg_dump --format=custom --no-owner --no-privileges \
  --host="$PGHOST" --port="$PGPORT" --username="$PGUSER" --dbname="$PGDATABASE" \
  --file="$file"

pg_restore --list "$file" >/dev/null
sha256sum "$file" > "$file.sha256"

find "$BACKUP_DIR" -type f \( -name "${PGDATABASE}-*.dump" -o -name "${PGDATABASE}-*.dump.sha256" \) \
  -mtime +"$BACKUP_RETENTION_DAYS" -delete

echo "backup written: $file"
