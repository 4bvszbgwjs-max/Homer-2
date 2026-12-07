#!/usr/bin/env bash
set -euo pipefail

image="${1:-homer-backup:local}"
postgres_image="${HOMER_POSTGRES_IMAGE:-postgres:16-alpine}"
network="homer-backup-smoke-$(openssl rand -hex 6)"
postgres="homer-backup-postgres-$(openssl rand -hex 6)"
workdir="$(mktemp -d)"

cleanup() {
    docker rm -f "$postgres" >/dev/null 2>&1 || true
    docker network rm "$network" >/dev/null 2>&1 || true
    rm -rf "$workdir"
}
trap cleanup EXIT

docker network create "$network" >/dev/null
docker run -d --name "$postgres" --network "$network" \
    -e POSTGRES_DB=homer -e POSTGRES_USER=homer -e POSTGRES_PASSWORD=smoke-password \
    "$postgres_image" >/dev/null

for _ in $(seq 1 40); do
    if docker run --rm --network "$network" -e PGPASSWORD=smoke-password "$postgres_image" \
        pg_isready -h "$postgres" -U homer -d homer >/dev/null 2>&1; then
        break
    fi
    sleep 1
done

docker exec -i "$postgres" psql -U homer -d homer -v ON_ERROR_STOP=1 <<'SQL'
CREATE TABLE restore_probe (value text NOT NULL);
INSERT INTO restore_probe (value) VALUES ('backup-restore-ok');
SQL

docker run --rm --entrypoint sh --network "$network" -v "$workdir:/backups" \
    -e PGHOST="$postgres" -e PGPORT=5432 -e PGDATABASE=homer -e PGUSER=homer \
    -e PGPASSWORD=smoke-password -e BACKUP_DIR=/backups \
    -e BACKUP_ENCRYPTION_KEY=smoke-backup-key \
    "$image" /usr/local/bin/backup-postgres.sh >/dev/null

docker run --rm --entrypoint sh -v "$workdir:/backups" \
    -e BACKUP_DIR=/backups -e BACKUP_INTERVAL_SECONDS=86400 \
    "$image" /usr/local/bin/backup-health.sh

dump="$(find "$workdir" -maxdepth 1 -name 'homer-*.dump.enc' -type f | head -1)"
test -n "$dump"

docker exec -i "$postgres" psql -U homer -d homer -v ON_ERROR_STOP=1 -c 'DROP TABLE restore_probe;' >/dev/null

docker run --rm --entrypoint sh --network "$network" -v "$workdir:/backups" \
    -e PGHOST="$postgres" -e PGPORT=5432 -e PGDATABASE=homer -e PGUSER=homer \
    -e PGPASSWORD=smoke-password -e RESTORE_CONFIRM=yes \
    -e BACKUP_ENCRYPTION_KEY=smoke-backup-key \
    "$image" /usr/local/bin/restore-postgres.sh "/backups/$(basename "$dump")" >/dev/null

value="$(docker exec -i "$postgres" psql -U homer -d homer -Atc 'SELECT value FROM restore_probe;')"
test "$value" = "backup-restore-ok"
echo "Backup and restore verified."
