# Deployment Guide — Bikrify ERP

Verified environment (Phase 10, 2026-12-09, sandbox verification host):
Ubuntu 24.04, PHP 8.3.6 (CLI + FPM), MySQL 8.0.46, Redis 7.0.15,
nginx 1.24.0, Composer (production host must install it; the sandbox
verification host used the vendored dependencies already present in
the repository checkout).

**Verification status — read before relying on this guide.** Verified:
versions above; MySQL migrations/rollback; queue dispatch/retry/
failure on database + Redis drivers; scheduler registration; security
headers over real HTTP via `php artisan serve`; encrypted backup +
genuine restore. NOT verified: serving the app through nginx +
PHP-FPM over HTTPS (only the built-in server was exercised); a clean
`composer install` on a fresh host; frontend asset build in a deploy;
systemd worker operation/restart/timeouts; scheduler execution over
time; monitoring/alerts; off-server backup transfer. Those must be
proven on the staging host before production launch.

## 1. Server requirements

- Linux (Ubuntu 24.04 LTS recommended), 2 vCPU / 4 GB RAM minimum for
  a small deployment; 4 vCPU / 8 GB RAM recommended once tenants,
  products, or stock movements grow. The verification host ran MySQL
  with a 128 MB buffer pool only because of sandbox limits; production
  should use 50–70% of available RAM for `innodb_buffer_pool_size`.
- PHP 8.3 with extensions: bcmath, ctype, curl, fileinfo, gd, intl,
  mbstring, mysqli, openssl, pdo_mysql, tokenizer, xml, zip, opcache,
  redis (phpredis, required only when the Redis queue/cache driver is
  used). Verified present on the verification host except redis,
  which was installed via the `php8.3-redis` system package.
- MySQL 8.0 (8.0.46 verified). MariaDB is NOT a substitute: identifier
  limits, FK behaviour, and JSON handling were verified against MySQL 8.
- Redis 7 (optional but recommended for queue + cache). The database
  queue/cache drivers work without Redis and were verified.
- nginx + PHP-FPM, HTTPS (TLS certificate, e.g. Let's Encrypt/certbot).
- Private storage: `storage/app/private` must NOT be web-accessible.
  Only `storage/app/public` is exposed via the `public/storage`
  symlink, and only for files explicitly placed there.

## 2. Environment configuration

Copy `.env.example` to `.env` on the server. Never commit `.env`.
Required settings (names only — values are server secrets):

| Variable | Production value |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | `https://erp.example.com` |
| `APP_KEY` | generated with `php artisan key:generate` |
| `DB_CONNECTION` | `mysql` |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | MySQL 8 credentials (least privilege: one database) |
| `SESSION_DRIVER` | `database` (or `redis`) |
| `SESSION_SECURE_COOKIE` | `true` |
| `CACHE_STORE` | `redis` (or `database`) |
| `QUEUE_CONNECTION` | `redis` (or `database`) |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_CLIENT` | `phpredis` |
| `MAIL_*` | real SMTP/mail service before invitations, verification, or password-reset emails go out (currently log driver; delivery unverified) |
| `FILESYSTEM_DISK` | `local` (private disk root `storage/app/private`) |

MySQL server settings (recorded verification config): `utf8mb4` /
`utf8mb4_unicode_ci`, time zone `+06:00` (Asia/Dhaka), isolation
`REPEATABLE-READ` (default). Set `time_zone` to `+06:00` or load the
zoneinfo tables and use `Asia/Dhaka`.

## 3. nginx + PHP-FPM (sample, adapt paths)

```nginx
server {
    listen 443 ssl http2;
    server_name erp.example.com;
    root /var/www/bikrify-erp/public;
    index index.php;

    ssl_certificate     /etc/letsencrypt/live/erp.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/erp.example.com/privkey.pem;
    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;

    client_max_body_size 20M;
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }
    location ~ /\.(?!well-known).* { deny all; }
}
server { listen 80; server_name erp.example.com; return 301 https://$host$request_uri; }
```

The application also sends its own baseline security headers
(`SecurityHeaders` middleware). HSTS is sent by the app only over
HTTPS; the nginx header above is the production control.

PHP-FPM pool: `pm = dynamic`, `pm.max_children` sized to RAM
(≈ 30–50 MB per worker), `php_admin_value[opcache.enable]=1`,
`opcache.memory_consumption=128`, `opcache.validate_timestamps=0`
in production (restart FPM after deploys), and
`expose_php=Off` (the built-in server exposed `X-Powered-By`;
production must not).

## 4. Deployment procedure (repeatable)

```bash
cd /var/www/bikrify-erp
git pull origin main            # or the tagged release commit
composer install --no-dev --optimize-autoloader
php artisan migrate --force     # NEVER migrate:fresh in production
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan storage:link
npm run build                   # or serve prebuilt assets from CI
sudo systemctl restart php8.3-fpm
sudo systemctl restart bikrify-worker
```

Then verify: `php artisan about`, `php artisan migrate:status`,
the `/up` health endpoint, and `php artisan bikrify:integrity-check`.
Keep a deployment log with the commit hash and migration output.

### Safe migrations

- Migrations must be backward-compatible with the previously deployed
  code for at least one release when a deploy is rolling.
- Never use `migrate:fresh`, `migrate:reset`, or destructive
  `dropColumn`/`dropTable` against production data without a tested
  backup and a written rollback plan.
- Phase 10 found and fixed four MySQL rollback incompatibilities in
  `down()` methods (identifier length, SET NULL nullability, FK-before-
  column drop order). Rollback is now verified on MySQL; still, always
  snapshot before migrating (see `docs/BACKUP_RESTORE.md`).

## 5. Queue worker + scheduler

systemd unit `/etc/systemd/system/bikrify-worker.service`:

```ini
[Unit]
Description=Bikrify ERP queue worker
After=network.target mysql.service redis-server.service

[Service]
User=www-data
WorkingDirectory=/var/www/bikrify-erp
ExecStart=/usr/bin/php /var/www/bikrify-erp/artisan queue:work redis --sleep=3 --tries=3 --max-time=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

Cron (scheduler, one entry):

```
* * * * * cd /var/www/bikrify-erp && php artisan schedule:run >> /dev/null 2>&1
```

Scheduled work (verified): `subscriptions:advance-expired` daily —
moves expired trials/subscriptions through grace to expired and
preserves tenant data. No other scheduled jobs exist; do not add
unconfigured notifications or integrations.

Failed jobs: inspect with `php artisan queue:failed`; retry with
`php artisan queue:retry <id>`. A worker that cannot read its pause
flag (e.g. missing cache table when `CACHE_STORE=database`) silently
skips jobs — see `docs/PRODUCTION_READINESS.md` §8. Always run
migrations before starting workers on a fresh database.

## 6. Storage permissions

```bash
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
```

Uploads, product images, HR documents, prescription attachments, and
expense attachments live under `storage/app/private` and are served
only through access-controlled controllers — never by direct URL.

## 7. Rollback procedure

1. Stop the queue worker and scheduler cron entry.
2. Restore code: `git checkout <previous-commit>` + `composer install`.
3. Roll back migrations ONLY if the release's migrations are safely
   reversible: `php artisan migrate:rollback --step=N`. If data was
   written in the new schema, restore from the pre-deploy backup
   instead (see `docs/BACKUP_RESTORE.md`) — never hand-edit production
   rows to fit an old schema.
4. Clear caches, restart PHP-FPM, restart the worker, re-enable cron.
5. Verify `/up`, login, one POS sale (test tenant), and
   `bikrify:integrity-check`.

## 8. Staging vs production

- Separate databases, separate Redis databases (or instances),
  separate storage roots, separate `APP_KEY`s.
- Staging must mirror production versions (PHP/MySQL/Redis/nginx)
  and run the same migrations. Promote only commits that passed the
  full test suite on MySQL in staging.
- Never copy production customer data into staging without
  anonymization and the founder's explicit approval.
- Secrets live in the server environment / secret manager only.
  `.env`, database dumps, and backups are never committed to git.
