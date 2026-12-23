#!/usr/bin/env bash
# Nightly backup for the Lychee PIN fork: MariaDB dump + uploads archive,
# shipped off-box with restic or rclone.
#
# Non-interactive, cron-safe (known PATH, flock against overlap, umask 077),
# fails loudly (non-zero exit) when any step fails, and never prints secrets:
# the DB password is read from the DB container's own environment, never argv.
#
# Usage:
#   ./backup.sh                                  # reads settings from deploy/.env
#   BACKUP_ENV_FILE=/path/to/.env ./backup.sh    # use another env file
#
# Configuration lives in deploy/.env (see .env.example):
#   BACKUP_TOOL=restic|rclone, plus RESTIC_REPOSITORY/RESTIC_PASSWORD or
#   RCLONE_REMOTE/RCLONE_CONFIG. Any extra variables the chosen tool needs
#   (e.g. AWS_ACCESS_KEY_ID / AWS_SECRET_ACCESS_KEY for restic on S3) can be
#   put in the same .env file; they are exported before the tool runs.
#
# ---------------------------------------------------------------------------
# RESTORE PROCEDURE (run from /opt/lychee/deploy)
# ---------------------------------------------------------------------------
# 1. Fetch the latest snapshot into a scratch directory:
#      restic restore latest --target /tmp/lychee-restore
#    or with rclone (replace <STAMP> with the directory name in the remote):
#      rclone copy "$RCLONE_REMOTE/<STAMP>" /tmp/lychee-restore
#    The two files are lychee-db.sql.gz and lychee-uploads.tar.gz.
# 2. Stop the app and worker so nothing writes during the restore:
#      docker compose stop lychee_worker lychee_api
# 3. Restore the database (the dump uses --databases and recreates the schema;
#    pipe it through the DB container so MYSQL_ROOT_PASSWORD stays inside it):
#      gunzip -c /tmp/lychee-restore/.../lychee-db.sql.gz \
#        | docker compose exec -T lychee_db sh -c \
#            'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot'
# 4. Start only the app container and restore the uploads into its volume:
#      docker compose up -d lychee_api
#      docker compose exec -T lychee_api tar -xzf - -C /app/public/uploads \
#        < /tmp/lychee-restore/.../lychee-uploads.tar.gz
#      docker compose exec -T lychee_api chown -R www-data:www-data /app/public/uploads
# 5. Start the worker again and verify:
#      docker compose up -d lychee_worker
#      curl -fsS http://127.0.0.1:8000/up
# See deploy/README.md for the full runbook.
# ---------------------------------------------------------------------------
set -Eeuo pipefail

# cron runs with a minimal environment: pin a known PATH and a private umask.
export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
umask 077

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="${BACKUP_ENV_FILE:-${SCRIPT_DIR}/.env}"
COMPOSE_FILE="${SCRIPT_DIR}/docker-compose.yml"
LOCK_FILE="${BACKUP_LOCK_FILE:-/tmp/lychee-backup.lock}"

log() { printf '%s [backup] %s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$*"; }
fail() { printf '%s [backup] ERROR: %s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$*" >&2; exit 1; }
trap 'printf "%s [backup] ERROR: command failed at line %s\n" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$LINENO" >&2' ERR

[ -r "$ENV_FILE" ] || fail "env file not readable: $ENV_FILE (copy .env.example to .env)"
[ -r "$COMPOSE_FILE" ] || fail "compose file not found: $COMPOSE_FILE"

# Load settings from .env (exported so restic/rclone see their credentials too).
set -a
# shellcheck disable=SC1090
. "$ENV_FILE"
set +a

for cmd in docker gzip tar flock; do
  command -v "$cmd" >/dev/null 2>&1 || fail "required command not found: $cmd"
done

# One backup at a time (guards against a manual run overlapping the cron job).
exec 9>"$LOCK_FILE"
flock -n 9 || fail "another backup is already running (lock: $LOCK_FILE)"

BACKUP_TOOL="${BACKUP_TOOL:-restic}"
BACKUP_WORK_DIR="${BACKUP_WORK_DIR:-/var/tmp/lychee-backup}"
case "$BACKUP_TOOL" in
  restic|rclone) ;;
  *) fail "BACKUP_TOOL must be 'restic' or 'rclone' (got: $BACKUP_TOOL)" ;;
esac
if [ "$BACKUP_TOOL" = "restic" ]; then
  command -v restic >/dev/null 2>&1 || fail "BACKUP_TOOL=restic but restic is not installed"
  [ -n "${RESTIC_REPOSITORY:-}" ] || fail "RESTIC_REPOSITORY is empty in $ENV_FILE"
  [ -n "${RESTIC_PASSWORD:-}" ] || fail "RESTIC_PASSWORD is empty in $ENV_FILE"
else
  command -v rclone >/dev/null 2>&1 || fail "BACKUP_TOOL=rclone but rclone is not installed"
  [ -n "${RCLONE_REMOTE:-}" ] || fail "RCLONE_REMOTE is empty in $ENV_FILE"
fi

COMPOSE=(docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE")

# The DB container is needed for the dump, the app container for the uploads volume.
running_services="$("${COMPOSE[@]}" ps --status running --services 2>/dev/null || true)"
grep -qx 'lychee_db' <<< "$running_services" || fail "service lychee_db is not running"
grep -qx 'lychee_api' <<< "$running_services" || fail "service lychee_api is not running"

STAMP="$(date -u '+%Y%m%dT%H%M%SZ')"
WORK_DIR="${BACKUP_WORK_DIR}/${STAMP}"
cleanup() { rm -rf -- "$WORK_DIR"; }
trap 'cleanup' EXIT

mkdir -p -- "$WORK_DIR"
chmod 700 -- "$BACKUP_WORK_DIR" "$WORK_DIR"

# 1. Database dump. The password is taken from the container's own
#    MYSQL_ROOT_PASSWORD environment, so it never appears in argv or output.
log "dumping database ${DB_DATABASE:-lychee}"
"${COMPOSE[@]}" exec -T lychee_db sh -eu -c '
  MYSQL_PWD="$MYSQL_ROOT_PASSWORD"; export MYSQL_PWD
  if command -v mysqldump >/dev/null 2>&1; then DUMP=mysqldump; else DUMP=mariadb-dump; fi
  exec "$DUMP" -uroot --single-transaction --quick --default-character-set=utf8mb4 \
    --routines --triggers --events --databases "$MYSQL_DATABASE"
' > "${WORK_DIR}/lychee-db.sql"
gzip -9 -c "${WORK_DIR}/lychee-db.sql" > "${WORK_DIR}/lychee-db.sql.gz"
rm -f -- "${WORK_DIR}/lychee-db.sql"

# 2. Archive of the uploads volume (mounted at /app/public/uploads in the app).
log "archiving uploads"
"${COMPOSE[@]}" exec -T lychee_api tar -czf - -C /app/public/uploads . > "${WORK_DIR}/lychee-uploads.tar.gz"

# Sanity checks: both artifacts must exist and be valid before shipping.
[ -s "${WORK_DIR}/lychee-db.sql.gz" ] || fail "database dump is empty"
gzip -t "${WORK_DIR}/lychee-db.sql.gz" || fail "database dump is corrupt (gzip -t failed)"
[ -s "${WORK_DIR}/lychee-uploads.tar.gz" ] || fail "uploads archive is empty"
tar -tzf "${WORK_DIR}/lychee-uploads.tar.gz" >/dev/null || fail "uploads archive is corrupt"

# 3. Ship off-box.
if [ "$BACKUP_TOOL" = "restic" ]; then
  log "shipping to restic repository"
  export RESTIC_REPOSITORY RESTIC_PASSWORD
  restic snapshots >/dev/null 2>&1 || restic init >/dev/null
  restic backup --quiet --tag lychee "$WORK_DIR"
  restic forget --quiet --tag lychee \
    --keep-daily "${RESTIC_KEEP_DAILY:-7}" \
    --keep-weekly "${RESTIC_KEEP_WEEKLY:-4}" \
    --prune
else
  log "shipping to rclone remote"
  RCLONE=(rclone)
  [ -n "${RCLONE_CONFIG:-}" ] && RCLONE+=(--config "$RCLONE_CONFIG")
  "${RCLONE[@]}" copy "$WORK_DIR" "${RCLONE_REMOTE}/${STAMP}"
  if [ "${RCLONE_RETENTION_DAYS:-0}" -gt 0 ] 2>/dev/null; then
    "${RCLONE[@]}" delete "${RCLONE_REMOTE}" --min-age "${RCLONE_RETENTION_DAYS}d"
  fi
fi

log "backup complete (${STAMP})"
