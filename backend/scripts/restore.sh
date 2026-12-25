#!/usr/bin/env bash
#
# Restore a backup made by backup.sh (#108). Procedure: docs/BACKUP_AND_RECOVERY.md
#
#   restore.sh --db <db-....sql.gz> --into <database> [--files <files-....tar.gz> --app-dir <backend dir>]
#              [--replace] [--this-is-production]
#
#   --db                 the database backup to restore
#   --into               the target database; it must already exist (create it in cPanel)
#   --files              also restore uploaded files into <app-dir>/storage/app
#   --app-dir            the backend/ directory to restore files into
#   --replace            allow restoring into a database that already has tables
#   --this-is-production required as well when --into names the production database (DB_NAME
#                        in the backup configuration). Without it the script refuses.
#
# The normal use is a REHEARSAL: restore into an empty scratch database, then compare it with
# php artisan db:snapshot / db:snapshot-compare. Restoring over production is an incident
# action and needs the decision recorded first (docs/BACKUP_AND_RECOVERY.md section 5).
#
# Credentials come from MYSQL_DEFAULTS_FILE (default $HOME/.my.cnf), as for backup.sh.

set -euo pipefail

log() { printf '%s restore: %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }
fail() { log "FAILED: $*"; exit 1; }

CONFIG="${BACKUP_CONFIG:-$HOME/.skilltech-backup.conf}"
if [ -f "$CONFIG" ]; then
  # shellcheck disable=SC1090
  . "$CONFIG"
fi
PRODUCTION_DB="${DB_NAME:-}"
MYSQL_DEFAULTS_FILE="${MYSQL_DEFAULTS_FILE:-$HOME/.my.cnf}"

DB_BACKUP="" TARGET="" FILES_BACKUP="" RESTORE_APP_DIR="" REPLACE=0 PRODUCTION_OK=0
while [ $# -gt 0 ]; do
  case "$1" in
    --db) DB_BACKUP="$2"; shift 2 ;;
    --into) TARGET="$2"; shift 2 ;;
    --files) FILES_BACKUP="$2"; shift 2 ;;
    --app-dir) RESTORE_APP_DIR="$2"; shift 2 ;;
    --replace) REPLACE=1; shift ;;
    --this-is-production) PRODUCTION_OK=1; shift ;;
    *) fail "unknown option $1 (see the header of this script)" ;;
  esac
done

[ -n "$DB_BACKUP" ] && [ -n "$TARGET" ] || fail "--db and --into are required"
[[ "$TARGET" =~ ^[A-Za-z0-9_]+$ ]] || fail "database name may contain only letters, digits and underscores"
[ -f "$DB_BACKUP" ] || fail "$DB_BACKUP not found"
[ -f "$MYSQL_DEFAULTS_FILE" ] || fail "credentials file $MYSQL_DEFAULTS_FILE not found"
if [ -n "$FILES_BACKUP" ]; then
  [ -f "$FILES_BACKUP" ] || fail "$FILES_BACKUP not found"
  [ -d "$RESTORE_APP_DIR/storage" ] || fail "--files needs --app-dir pointing at a backend/ directory"
fi

if [ -n "$PRODUCTION_DB" ] && [ "$TARGET" = "$PRODUCTION_DB" ] && [ "$PRODUCTION_OK" -ne 1 ]; then
  fail "'$TARGET' is the production database. Restore into a scratch database, or add --this-is-production after recording the decision"
fi

if [ -z "${MYSQL:-}" ]; then
  if command -v mysql >/dev/null 2>&1; then MYSQL=mysql
  elif command -v mariadb >/dev/null 2>&1; then MYSQL=mariadb
  else fail "neither mysql nor mariadb client is available"
  fi
fi
sql() { "$MYSQL" --defaults-extra-file="$MYSQL_DEFAULTS_FILE" "$@"; }

# 1. Check the backup before touching anything.
SUMS="$(dirname "$DB_BACKUP")/checksums-$(basename "$DB_BACKUP" | sed -E 's/^db-.*-([0-9]{8}-[0-9]{6})\.sql\.gz$/\1/').sha256"
if [ -f "$SUMS" ]; then
  ( cd "$(dirname "$DB_BACKUP")" && sha256sum --check --ignore-missing --quiet "$(basename "$SUMS")" ) || fail "checksum mismatch: the backup is damaged"
  log "checksums verified"
else
  log "no checksum file next to the backup; integrity checked with gzip only"
fi
gzip -t "$DB_BACKUP" || fail "database archive is corrupt"
gzip -dc "$DB_BACKUP" | tail -n 1 | grep -q 'Dump completed' || fail "database dump is incomplete"
[ -z "$FILES_BACKUP" ] || tar -tzf "$FILES_BACKUP" >/dev/null || fail "file archive is corrupt"

# 2. Refuse to mix a backup into a database that already holds tables, unless asked to.
TABLES="$(sql -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$TARGET'")" \
  || fail "cannot reach database '$TARGET' (does it exist, and may this user use it?)"
if [ "$TABLES" -gt 0 ] && [ "$REPLACE" -ne 1 ]; then
  fail "'$TARGET' already has $TABLES tables; use an empty database, or add --replace"
fi

# 3. Restore. The dump drops and recreates each table it contains.
log "restoring $(basename "$DB_BACKUP") into $TARGET ($TABLES tables before)"
gzip -dc "$DB_BACKUP" | sql "$TARGET" || fail "database restore failed"
log "database restored: $(sql -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$TARGET'") tables"

# 4. Files: the current storage/app is kept aside, never deleted.
if [ -n "$FILES_BACKUP" ]; then
  if [ -d "$RESTORE_APP_DIR/storage/app" ]; then
    KEPT="$RESTORE_APP_DIR/storage/app.before-restore-$(date '+%Y%m%d-%H%M%S')"
    mv "$RESTORE_APP_DIR/storage/app" "$KEPT"
    log "previous files kept at $KEPT"
  fi
  tar -xzf "$FILES_BACKUP" -C "$RESTORE_APP_DIR/storage" || fail "file restore failed"
  log "files restored into $RESTORE_APP_DIR/storage/app"
fi

log "OK. Next: php artisan db:snapshot against '$TARGET' and compare (docs/BACKUP_AND_RECOVERY.md)"
