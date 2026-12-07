#!/usr/bin/env sh
set -eu

: "${PGHOST:=postgres}"
: "${PGPORT:=5432}"
: "${PGDATABASE:=homer}"
: "${PGUSER:=homer}"
: "${BACKUP_DIR:=/backups}"
: "${BACKUP_RETENTION_DAYS:=7}"
: "${BACKUP_ENCRYPTION_KEY:?Set BACKUP_ENCRYPTION_KEY; plaintext database backups are not allowed}"
: "${BACKUP_RCLONE_REMOTE:=}"

umask 077
mkdir -p "$BACKUP_DIR"

file="$BACKUP_DIR/${PGDATABASE}-$(date -u +%Y%m%dT%H%M%SZ).dump"
pg_dump --format=custom --no-owner --no-privileges \
  --host="$PGHOST" --port="$PGPORT" --username="$PGUSER" --dbname="$PGDATABASE" \
  --file="$file"

pg_restore --list "$file" >/dev/null

command -v openssl >/dev/null 2>&1 || {
  echo "openssl is required to encrypt database backups" >&2
  exit 1
}
encrypted="$file.enc"
openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -in "$file" -out "$encrypted" \
  -pass env:BACKUP_ENCRYPTION_KEY
chmod 600 "$encrypted"
rm -f "$file"
file="$encrypted"

(
  cd "$BACKUP_DIR"
  sha256sum "$(basename "$file")" > "$(basename "$file").sha256"
  chmod 600 "$(basename "$file")" "$(basename "$file").sha256"
)

if [ -n "$BACKUP_RCLONE_REMOTE" ]; then
  command -v rclone >/dev/null 2>&1 || {
    echo "rclone is required when BACKUP_RCLONE_REMOTE is set" >&2
    exit 1
  }
  rclone copy "$file" "$BACKUP_RCLONE_REMOTE" --no-traverse
  rclone copy "$file.sha256" "$BACKUP_RCLONE_REMOTE" --no-traverse
fi

find "$BACKUP_DIR" -type f -name "${PGDATABASE}-*.dump*" \
  -mtime +"$BACKUP_RETENTION_DAYS" -delete

date -u +%s > "$BACKUP_DIR/.last-success"
echo "backup written: $file"
