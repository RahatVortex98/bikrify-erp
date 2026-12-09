# Backup & Restore — Bikrify ERP

## 1. What is backed up

- The MySQL 8 database (single transaction dump, routines + triggers).
- Private storage (`storage/app/private`): product images, HR
  documents, prescription attachments, recall documents, expense
  attachments. Public storage is rebuilt from uploads and is not
  part of the encrypted backup set unless the operator includes it.

## 2. Procedure (scripts)

`scripts/backup.sh` — creates an AES-256-CBC encrypted dump +
encrypted storage archive + SHA256SUMS in a timestamped directory.
Required environment variables (never committed):

```
DB_HOST DB_PORT DB_NAME DB_USER DB_PASS BACKUP_DIR BACKUP_PASSPHRASE [STORAGE_DIR]
```

`scripts/restore.sh` — verifies SHA256SUMS, decrypts, and restores
into a SEPARATE database and storage directory. It never overwrites
the source database. Required environment variables:

```
BACKUP_DIR_TO_RESTORE RESTORE_DB_HOST RESTORE_DB_PORT RESTORE_DB_NAME
RESTORE_DB_USER RESTORE_DB_PASS BACKUP_PASSPHRASE RESTORE_STORAGE_DIR
```

After every restore: run `php artisan bikrify:integrity-check`
against the restored database and a smoke check (`migrate:status`,
login page) before trusting the backup.

## 3. Schedule and retention (to be operated, not assumed)

- Automated daily backups via cron on the production host, e.g.
  `30 2 * * * /var/www/bikrify-erp/scripts/backup.sh` with
  environment from a root-only file (`/root/bikrify-backup.env`,
  mode 600).
- Retain daily backups 30 days, weekly backups 12 weeks, monthly
  backups 12 months. Prune only after a restore test of the newest
  backup in the same cycle.
- RPO target: 24 hours (daily backups). RTO target: 4 hours
  (restore + verification). These are operational targets to be
  agreed with the founder; they were not load-tested in Phase 10.

## 4. Off-server and encryption

- Backups are encrypted at rest with AES-256-CBC (PBKDF2, passphrase
  from the server secret store). The passphrase must NOT be stored
  next to the backups.
- Copy each backup to off-server storage (object storage / separate
  server) immediately after creation. Phase 10 verified encryption,
  checksums, and restore locally; off-server transfer itself was
  NOT verified in the sandbox (no object-storage account) and must
  be configured and tested on the production host before launch.
- Database credentials for the dump should come from a root-only
  MySQL option file rather than a command-line password where the
  host policy requires it; the verification host used a throwaway
  local credential.

## 5. Verified restore (Phase 10, 2026-12-09)

- Source: `bikrify_mysql` (MySQL 8.0.46) on the verification host.
- Backup: encrypted dump + storage archive, SHA256SUMS written.
- Restore target: separate database `bikrify_restore` + separate
  directory `~/workspace/restore-storage`.
- Result: SHA256SUMS OK; 113/113 tables restored; row counts
  identical between source and restored database (0 mismatches);
  `bikrify:integrity-check` passed (14/14 checks) against the
  restored database; `migrate:status` showed 19/19 migrations Ran;
  private storage files present in the restore directory.
- The source database was never overwritten; the restore used a
  fresh `DROP DATABASE IF EXISTS` only on the restore target.
- No schema migration was added after this restore verification
  (Phase 10 hardening after it was code-only), so the restore
  evidence remains valid for the current schema.

## 6. Disaster recovery

1. Provision a replacement host per `docs/DEPLOYMENT.md`.
2. Restore the newest verified backup into the new database and
   storage root with `scripts/restore.sh`.
3. Run `bikrify:integrity-check`; reconcile any failures by hand
   from source records — never silently adjust balances.
4. Point the application at the restored database, restart
   PHP-FPM/worker/scheduler, verify `/up` and a test transaction.
5. Record the incident, the backup used, and the verification
   result in the deployment log.
