#!/usr/bin/env bash
# Automated 6-hourly compressed MySQL + private-storage backup with 14-day retention
# and validated evidence recording via php artisan tala:operations:record-backup-evidence.
#
# Installed by cloud/vps/provision.sh into /etc/cron.d/tala.
# Optional off-host sync (Cloudflare R2 via rclone crypt): set BACKUP_OFFHOST_CMD in /etc/default/tala-backup
# (for example: BACKUP_OFFHOST_CMD='rclone copy "$RUN_DIR" r2-crypt:"$STAMP"').
set -euo pipefail

APP_USER="${APP_USER:-tala}"
APP_DIR="${APP_DIR:-/var/www/tala}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/tala}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"
DB_NAME="${DB_NAME:-tala}"

if [ -f /etc/default/tala-backup ]; then
  # shellcheck disable=SC1091
  . /etc/default/tala-backup
fi

STARTED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
RUN_DIR="${BACKUP_DIR}/${STAMP}"
umask 077
install -d -m 0700 "$BACKUP_DIR" "$RUN_DIR"

DB_EXPORT_RESULT="FAILED"
PRIVATE_FILES_RESULT="FAILED"
MANIFEST_RESULT="FAILED"
INTEGRITY_RESULT="FAILED"
OFF_HOST_RESULT="NOT_CHECKED"
MIGRATION_RESULT="NOT_CHECKED"

if sudo -u "$APP_USER" -H bash -c "cd '$APP_DIR' && php artisan migrate:status --no-interaction >/dev/null 2>&1"; then
  MIGRATION_RESULT="MATCHED"
else
  MIGRATION_RESULT="MISMATCHED"
fi

if mysqldump --single-transaction --routines --triggers --quick --hex-blob "$DB_NAME" | gzip -9 > "${RUN_DIR}/database.sql.gz" \
  && [ -s "${RUN_DIR}/database.sql.gz" ] \
  && gzip -t "${RUN_DIR}/database.sql.gz"; then
  DB_EXPORT_RESULT="PASSED"
else
  rm -f "${RUN_DIR}/database.sql.gz"
fi

if [ -d "${APP_DIR}/storage/app/private" ]; then
  if tar -C "${APP_DIR}/storage/app" -czf "${RUN_DIR}/private-files.tar.gz" private \
    && [ -s "${RUN_DIR}/private-files.tar.gz" ] \
    && gzip -t "${RUN_DIR}/private-files.tar.gz"; then
    PRIVATE_FILES_RESULT="PASSED"
  else
    rm -f "${RUN_DIR}/private-files.tar.gz"
  fi
else
  PRIVATE_FILES_RESULT="PASSED"
fi

if [ "$DB_EXPORT_RESULT" = "PASSED" ] && [ "$PRIVATE_FILES_RESULT" = "PASSED" ]; then
  if (cd "$RUN_DIR" && sha256sum ./*.gz > manifest.sha256 && sha256sum -c manifest.sha256 >/dev/null); then
    MANIFEST_RESULT="PASSED"
  fi
fi

if [ "$DB_EXPORT_RESULT" = "PASSED" ] && [ "$PRIVATE_FILES_RESULT" = "PASSED" ] && [ "$MANIFEST_RESULT" = "PASSED" ]; then
  INTEGRITY_RESULT="PASSED"
fi

if [ -n "${BACKUP_OFFHOST_CMD:-}" ]; then
  if eval "$BACKUP_OFFHOST_CMD"; then
    OFF_HOST_RESULT="PASSED"
  else
    OFF_HOST_RESULT="FAILED"
  fi
fi

# Enforce 14-day retention only after a verified backup snapshot succeeds, so a failure streak cannot wipe the last good backup.
if [ "$INTEGRITY_RESULT" = "PASSED" ]; then
  find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -mtime "+${RETENTION_DAYS}" -exec rm -rf {} +
fi

COMPLETED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
APP_REV="$(sudo -u "$APP_USER" -H git -C "$APP_DIR" rev-parse --short HEAD 2>/dev/null || echo 'unknown')"

OUTCOME="FAILED"
if [ "$MIGRATION_RESULT" = "MATCHED" ] \
  && [ "$INTEGRITY_RESULT" = "PASSED" ] \
  && [ "$DB_EXPORT_RESULT" = "PASSED" ] \
  && [ "$PRIVATE_FILES_RESULT" = "PASSED" ] \
  && [ "$MANIFEST_RESULT" = "PASSED" ] \
  && [ "$OFF_HOST_RESULT" = "PASSED" ]; then
  OUTCOME="SUCCEEDED"
fi

PAYLOAD="$(cat <<JSON
{
  "schema_version": "1",
  "external_reference": "vps-backup-${STAMP}",
  "generation_reference": "vps-gen-${STAMP}",
  "outcome": "${OUTCOME}",
  "started_at": "${STARTED_AT}",
  "completed_at": "${COMPLETED_AT}",
  "application_revision": "${APP_REV}",
  "migration_result": "${MIGRATION_RESULT}",
  "integrity_result": "${INTEGRITY_RESULT}",
  "operator_reference": "cron-tala-backup",
  "database_export_result": "${DB_EXPORT_RESULT}",
  "private_files_result": "${PRIVATE_FILES_RESULT}",
  "manifest_result": "${MANIFEST_RESULT}",
  "off_host_result": "${OFF_HOST_RESULT}"
}
JSON
)"

printf '%s\n' "$PAYLOAD" | sudo -u "$APP_USER" -H bash -c "cd '$APP_DIR' && php artisan tala:operations:record-backup-evidence --input=-"
