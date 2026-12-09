# Bikrify ERP — Production Deployment (draft, Phase 1 — SUPERSEDED)

> **Superseded by Phase 10:** use `docs/DEPLOYMENT.md` (procedure),
> `docs/RELEASE_CHECKLIST.md` (launch gate), and
> `docs/PRODUCTION_READINESS.md` (verification status). This draft is
> kept for history only; do not deploy from it.

## 1. Server packages (Ubuntu 24.04)
```bash
sudo apt update && sudo apt install -y nginx mysql-server php8.3-fpm \
  php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-bcmath \
  php8.3-intl php8.3-gd php8.3-redis redis-server git unzip certbot python3-certbot-nginx
php -v   # must be 8.3.x
```

## 2. App deploy
```bash
cd /var/www && git clone <repo> bikrify-erp && cd bikrify-erp
composer install --no-dev --optimize-autoloader
cp .env.example .env   # set APP_KEY, DB_*, MAIL_*, QUEUE_CONNECTION=redis, SESSION_*
php artisan key:generate
php artisan migrate --force
php artisan db:seed --force   # industry profiles, registries, 4 packages only
php artisan storage:link
npm ci && npm run build
php artisan config:cache && php artisan route:cache && php artisan view:cache
sudo chown -R www-data:www-data storage bootstrap/cache
```

## 3. MySQL 8
Create database + user with least privilege; `utf8mb4`, `utf8mb4_unicode_ci`.
Never use root credentials in `.env`. Backups: `mysqldump` nightly + off-site copy;
test restore on a staging copy before launch (Phase 9).

## 4. Queues & scheduler
- Supervisor (or systemd) running `php artisan queue:work --tries=3`.
- Cron: `* * * * * cd /var/www/bikrify-erp && php artisan schedule:run >> /dev/null 2>&1`
  (subscription expiry/grace, expiry alerts, notifications).

## 5. Nginx + SSL
Proxy to PHP-FPM, `client_max_body_size` per upload policy, security headers,
`certbot --nginx -d erp.bikrify.example` (replace with real domain — none invented here).
`APP_DEBUG=false`, `APP_ENV=production` in production `.env`. No debug info exposed.

## 6. What is NOT claimed
No legal/VAT/pharmacy regulatory compliance is claimed without professional
review in Bangladesh. No payment gateway is claimed operational until configured
and tested end-to-end.
