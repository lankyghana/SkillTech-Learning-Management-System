#!/usr/bin/env bash
#
# Production backup for SkillTech LMS (#108). Procedure: docs/BACKUP_AND_RECOVERY.md
#
# Backs up the database (mysqldump) and the uploaded files (backend/storage/app), verifies
# both, and deletes backups older than the retention period.
#
# Runs from a cPanel cron job, NOT from the Laravel scheduler: the host disables PHP's
# proc_open, so PHP cannot start mysqldump, but cron runs shell commands directly.
#
#   0 2 * * * /bin/bash "$HOME/<app>/backend/scripts/backup.sh" >> "$HOME/skilltech-backups/backup.log" 2>&1
#
# Configuration: environment variables, or a file named by BACKUP_CONFIG
# (default: $HOME/.skilltech-backup.conf) containing lines such as DB_NAME=...
#
#   DB_NAME             database to dump (required)
#   APP_DIR             the backend/ directory (default: the parent of this script's folder)
#   BACKUP_DIR          where backups are written (default: $HOME/skilltech-backups)
#   KEEP_DAILY_DAYS     days to keep daily backups (default: 14)
#   KEEP_WEEKLY_WEEKS   weeks to keep the Sunday copies (default: 8)
#   MYSQLDUMP           dump program (default: mysqldump, or mariadb-dump if that is what exists)
#   MYSQL_DEFAULTS_FILE credentials file for mysqldump (default: $HOME/.my.cnf)
#
# Credentials are never passed on the command line, so they do not appear in the cron
# entry, the process list or the log. Put them in MYSQL_DEFAULTS_FILE (chmod 600):
#
#   [client]
#   user=<database user>
#   password=<database password>
#   host=localhost
#
# Exit status: 0 when both backups were written and verified, non-zero otherwise.

set -euo pipefail
umask 077

log() { printf '%s backup: %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }
fail() { log "FAILED: $*"; exit 1; }

CONFIG="${BACKUP_CONFIG:-$HOME/.skilltech-backup.conf}"
if [ -f "$CONFIG" ]; then
  # shellcheck disable=SC1090
  . "$CONFIG"
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="${APP_DIR:-$(dirname "$SCRIPT_DIR")}"
BACKUP_DIR="${BACKUP_DIR:-$HOME/skilltech-backups}"
KEEP_DAILY_DAYS="${KEEP_DAILY_DAYS:-14}"
KEEP_WEEKLY_WEEKS="${KEEP_WEEKLY_WEEKS:-8}"
MYSQL_DEFAULTS_FILE="${MYSQL_DEFAULTS_FILE:-$HOME/.my.cnf}"
DB_NAME="${DB_NAME:-}"

[ -n "$DB_NAME" ] || fail "DB_NAME is not set (environment or $CONFIG)"
[ -f "$MYSQL_DEFAULTS_FILE" ] || fail "credentials file $MYSQL_DEFAULTS_FILE not found"
[ -d "$APP_DIR/storage/app" ] || fail "$APP_DIR/storage/app not found; set APP_DIR to the backend directory"

if [ -z "${MYSQLDUMP:-}" ]; then
  if command -v mysqldump >/dev/null 2>&1; then MYSQLDUMP=mysqldump
  elif command -v mariadb-dump >/dev/null 2>&1; then MYSQLDUMP=mariadb-dump
  else fail "neither mysqldump nor mariadb-dump is available"
  fi
fi

STAMP="$(date '+%Y%m%d-%H%M%S')"
# BACKUP_KIND=manual writes to manual/ (pre-release and pre-migration backups, kept 30 days)
# and skips the weekly copy.
BACKUP_KIND="${BACKUP_KIND:-daily}"
case "$BACKUP_KIND" in daily|manual) ;; *) fail "BACKUP_KIND must be daily or manual" ;; esac
DAILY="$BACKUP_DIR/$BACKUP_KIND"
WEEKLY="$BACKUP_DIR/weekly"
MANUAL="$BACKUP_DIR/manual"
mkdir -p "$DAILY" "$WEEKLY" "$MANUAL"

DB_FILE="$DAILY/db-$DB_NAME-$STAMP.sql.gz"
FILES_FILE="$DAILY/files-$STAMP.tar.gz"
TMP_DB="$DB_FILE.partial"
TMP_FILES="$FILES_FILE.partial"
trap 'rm -f "$TMP_DB" "$TMP_FILES"' EXIT

# 1. Database. --single-transaction gives a consistent copy of InnoDB tables without locking
# the site; the options match docs/database/MIGRATION_SAFETY.md.
log "dumping database $DB_NAME"
"$MYSQLDUMP" --defaults-extra-file="$MYSQL_DEFAULTS_FILE" \
  --single-transaction --quick --routines --triggers --events \
  --default-character-set=utf8mb4 --no-tablespaces \
  "$DB_NAME" | gzip -9 > "$TMP_DB" || fail "database dump failed"

gzip -t "$TMP_DB" || fail "database archive is corrupt"
# mysqldump writes this line last; without it the dump stopped part-way.
gzip -dc "$TMP_DB" | tail -n 1 | grep -q 'Dump completed' || fail "database dump is incomplete"
mv "$TMP_DB" "$DB_FILE"

# 2. Uploaded files: course materials, submissions, avatars (storage/app/private and public).
log "archiving uploaded files"
tar -czf "$TMP_FILES" -C "$APP_DIR/storage" app || fail "file archive failed"
tar -tzf "$TMP_FILES" >/dev/null || fail "file archive is corrupt"
mv "$TMP_FILES" "$FILES_FILE"

# 3. Checksums, so a copy taken off the server can be checked before it is restored.
( cd "$DAILY" && sha256sum "$(basename "$DB_FILE")" "$(basename "$FILES_FILE")" > "checksums-$STAMP.sha256" )

# 4. Sunday: keep a weekly copy of the scheduled backup.
if [ "$BACKUP_KIND" = "daily" ] && [ "$(date '+%u')" = "7" ]; then
  cp "$DB_FILE" "$FILES_FILE" "$DAILY/checksums-$STAMP.sha256" "$WEEKLY/"
  log "weekly copy kept"
fi

# 5. Retention.
find "$BACKUP_DIR/daily" -type f -mtime "+$KEEP_DAILY_DAYS" -delete 2>/dev/null || true
find "$WEEKLY" -type f -mtime "+$((KEEP_WEEKLY_WEEKS * 7))" -delete
find "$MANUAL" -type f -mtime +30 -delete

log "OK $(basename "$DB_FILE") ($(du -h "$DB_FILE" | cut -f1)), $(basename "$FILES_FILE") ($(du -h "$FILES_FILE" | cut -f1))"
