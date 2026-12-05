#!/usr/bin/env sh

set -eu

PROJECT_ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
COMPOSE_FILE="$PROJECT_ROOT/docker-compose.production.yml"
ENV_FILE="$PROJECT_ROOT/.env.production"
BACKUP_DIR="$PROJECT_ROOT/backups"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"
TIMESTAMP=$(date -u +%Y%m%dT%H%M%SZ)
BACKUP_FILE="$BACKUP_DIR/gate-scheduler-$TIMESTAMP.sql.gz"

if [ ! -f "$ENV_FILE" ]; then
    echo "Missing production environment file: $ENV_FILE" >&2
    exit 1
fi

mkdir -p "$BACKUP_DIR"

# Dump to a temp file first: in POSIX sh a `pg_dump | gzip` pipeline exits
# with gzip's status, so a failed dump would still look like a success and
# the retention sweep below would keep deleting the last good backups.
TMP_FILE="$BACKUP_FILE.partial"

if ! docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE" exec -T postgres \
    sh -c 'pg_dump -U "$POSTGRES_USER" "$POSTGRES_DB"' > "$TMP_FILE"; then
    echo "pg_dump failed; existing backups left untouched" >&2
    rm -f "$TMP_FILE"
    exit 1
fi

if [ ! -s "$TMP_FILE" ]; then
    echo "pg_dump produced an empty dump; existing backups left untouched" >&2
    rm -f "$TMP_FILE"
    exit 1
fi

gzip < "$TMP_FILE" > "$BACKUP_FILE"
rm -f "$TMP_FILE"

# Prune old backups only after this run produced a verified, non-empty one.
find "$BACKUP_DIR" -type f -name 'gate-scheduler-*.sql.gz' -mtime +"$RETENTION_DAYS" -delete

echo "Created PostgreSQL backup: $BACKUP_FILE"
