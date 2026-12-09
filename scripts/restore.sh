#!/usr/bin/env bash
# Bikrify ERP restore: decrypt a backup directory and restore into a SEPARATE
# database + storage directory. Never restores over the live database by default.
# Required env: BACKUP_DIR_TO_RESTORE RESTORE_DB_HOST RESTORE_DB_PORT RESTORE_DB_NAME
#               RESTORE_DB_USER RESTORE_DB_PASS BACKUP_PASSPHRASE RESTORE_STORAGE_DIR
set -euo pipefail
: "${BACKUP_DIR_TO_RESTORE:?}" "${RESTORE_DB_HOST:?}" "${RESTORE_DB_PORT:?}" "${RESTORE_DB_NAME:?}"
: "${RESTORE_DB_USER:?}" "${RESTORE_DB_PASS:?}" "${BACKUP_PASSPHRASE:?}" "${RESTORE_STORAGE_DIR:?}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
(cd "$BACKUP_DIR_TO_RESTORE" && sha256sum -c SHA256SUMS)
openssl enc -d -aes-256-cbc -pbkdf2 -in "$BACKUP_DIR_TO_RESTORE/database.sql.enc" -out "$WORK/database.sql" -pass "env:BACKUP_PASSPHRASE"
openssl enc -d -aes-256-cbc -pbkdf2 -in "$BACKUP_DIR_TO_RESTORE/storage-private.tar.gz.enc" -out "$WORK/storage-private.tar.gz" -pass "env:BACKUP_PASSPHRASE"
mysql --host="$RESTORE_DB_HOST" --port="$RESTORE_DB_PORT" --user="$RESTORE_DB_USER" --password="$RESTORE_DB_PASS" \
  -e "DROP DATABASE IF EXISTS \`$RESTORE_DB_NAME\`; CREATE DATABASE \`$RESTORE_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql --host="$RESTORE_DB_HOST" --port="$RESTORE_DB_PORT" --user="$RESTORE_DB_USER" --password="$RESTORE_DB_PASS" "$RESTORE_DB_NAME" < "$WORK/database.sql"
mkdir -p "$RESTORE_STORAGE_DIR"
tar -xzf "$WORK/storage-private.tar.gz" -C "$RESTORE_STORAGE_DIR"
echo "Restore complete into database $RESTORE_DB_NAME and $RESTORE_STORAGE_DIR."
echo "Run: bikrify:integrity-check against the restored database, then a smoke test, before trusting the backup."
