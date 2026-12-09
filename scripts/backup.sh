#!/usr/bin/env bash
# Bikrify ERP backup: MySQL dump + private storage archive, AES-256 encrypted.
# Required env: DB_HOST DB_PORT DB_NAME DB_USER DB_PASS BACKUP_DIR BACKUP_PASSPHRASE
# Never commit BACKUP_PASSPHRASE. Store it in the server's secret manager / root-only file.
set -euo pipefail
: "${DB_HOST:?set DB_HOST}" "${DB_PORT:?set DB_PORT}" "${DB_NAME:?set DB_NAME}"
: "${DB_USER:?set DB_USER}" "${DB_PASS:?set DB_PASS}" "${BACKUP_DIR:?set BACKUP_DIR}"
: "${BACKUP_PASSPHRASE:?set BACKUP_PASSPHRASE}"
STORAGE_DIR="${STORAGE_DIR:-$(dirname "$0")/../storage/app/private}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
OUT="$BACKUP_DIR/bikrify-$STAMP"
mkdir -p "$OUT"
mysqldump --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --password="$DB_PASS" \
  --single-transaction --routines --triggers --set-gtid-purged=OFF --no-tablespaces \
  "$DB_NAME" > "$OUT/database.sql"
tar -czf "$OUT/storage-private.tar.gz" -C "$STORAGE_DIR" .
openssl enc -aes-256-cbc -salt -pbkdf2 -in "$OUT/database.sql" -out "$OUT/database.sql.enc" -pass "env:BACKUP_PASSPHRASE"
openssl enc -aes-256-cbc -salt -pbkdf2 -in "$OUT/storage-private.tar.gz" -out "$OUT/storage-private.tar.gz.enc" -pass "env:BACKUP_PASSPHRASE"
rm "$OUT/database.sql" "$OUT/storage-private.tar.gz"
sha256sum "$OUT"/*.enc > "$OUT/SHA256SUMS"
echo "Backup written to $OUT (encrypted). Verify with scripts/restore.sh before relying on it."
