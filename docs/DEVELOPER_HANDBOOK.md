# Bikrify ERP — Developer Handbook

> **Status and scope.** This handbook describes the Bikrify ERP
> codebase as it exists at the end of Phase 10 verification
> (2026-12-09, branch `main`, HEAD `aec4cf1`). Every class, command,
> route, table, and method name in this document was checked against
> the repository. Where a behaviour could not be verified from the
> code, this handbook says so. It does not describe planned,
> unimplemented, or removed features as if they existed.
>
> **No production deployment is described as complete.** The
> application has been verified in a sandbox against real MySQL 8
> and Redis. Staging/production proof (nginx + PHP-FPM + HTTPS,
> clean Composer install, systemd workers, off-server backups,
> monitoring, mail delivery) remains outstanding — see
> `docs/PRODUCTION_READINESS.md` and `docs/RELEASE_CHECKLIST.md`.
>
> **Audience.** Developers joining the project. Readers are assumed
> to know PHP and Laravel basics. Business-user guidance lives in
> `docs/CUSTOMER_USER_MANUAL.md`; launch content lives in
> `docs/BIKRIFY_LAUNCH_VIDEO_CONTENT.md`.

## How this handbook was verified

- `composer.json`, `package.json`, `vite.config.js`, `.env.example`,
  `phpunit.xml`, `config/*.php`, `bootstrap/app.php`,
  `routes/web.php`, `routes/console.php`.
- All files under `app/Services/`, `app/Support/Tenancy/`,
  `app/Console/Commands/`, `app/Http/`, `app/Livewire/`,
  `app/Models/`, `database/migrations/`, `database/seeders/`.
- `php artisan route:list` output (127 routes) and the sidebar in
  `resources/views/layouts/app.blade.php`.
- Existing documentation in `docs/` (architecture, ER diagram,
  phase verification reports, Phase 10 evidence docs).

Conventions used in this handbook:

- `Tenant` with a capital T means the `App\Models\Tenant` record
  (one customer business). "Tenant" in prose means that business.
- Money is stored as `decimal(15,2)`; quantities and unit costs as
  `decimal(15,4)` unless a specific column says otherwise.
- `0` in `variant_id` / `batch_id` stock columns means "none"
  (the 0-sentinel). It is not a foreign key to row 0.
- Route names use the `app.` prefix for tenant pages
  (`app.products`) and `admin.` for Super Admin pages.

---

## 1. Project overview and technology stack

Bikrify ERP is a single modular-monolith Laravel application that
serves many independent tenant businesses from one codebase and one
database, with strict tenant isolation. It is a subscription SaaS
product for Bangladeshi businesses first (currency BDT, timezone
Asia/Dhaka, English/Bangla), with international expansion planned.
There are no separate applications per industry or per customer:
industry behaviour is configured through industry profiles, modules,
and entitlements on the shared engine.

Modules, all in the one application:

| Area | What it covers |
|---|---|
| Foundation | Tenancy, authentication, subscriptions, entitlements, audit logging, Super Admin |
| Catalog & inventory | Products, categories, brands, units, variants, bundles, price tiers, images, stock ledger, transfers, adjustments, counts, reservations |
| Purchasing | Suppliers, purchase orders, goods receipt, returns, supplier payments |
| Sales & POS | POS terminal, sales invoices, split/partial payments, returns/exchanges, cash registers, customer dues |
| Accounting | Double-entry General Ledger, chart of accounts, fiscal years/periods, journals, AR/AP, cash & bank, expenses, financial reports |
| HR & payroll | Employees, departments, attendance, leave, salary structures, advances, payroll runs, payslips |
| Pharmacy | Medicine details, batches, prescriptions, dispensing, recalls, pharmacy reports |
| Manufacturing | BOMs, production plans/orders, MRP, material issues, costing, quality, rework, scrap |

Technology stack (verified from `composer.json`, `package.json`,
`config/`):

| Layer | Technology |
|---|---|
| Language | PHP `^8.2` (verified running 8.3.6; do not upgrade the framework without founder approval — Laravel 13 is explicitly not authorised) |
| Framework | Laravel `^12.0` (verified 12.76.0) |
| Frontend interactivity | Livewire 3 (`livewire/livewire ^3.0`), Alpine.js via Livewire, Tailwind CSS 4 via Vite |
| Build | Vite 7, `@tailwindcss/vite`, `laravel-vite-plugin` |
| Database | MySQL 8 (production target, verified in Phase 10); SQLite for local dev and the default test suite |
| Queue / cache | Database driver by default; Redis supported (phpredis) |
| Auth | Laravel session auth, `MustVerifyEmail`, database sessions |
| Tests | PHPUnit 11 (via `laravel/framework` test tooling), Faker, Mockery |
| Dev tooling | Laravel Pint, Pail, Tinker, Sail (dev only) |

There is **no API** (`routes/api.php` does not exist), no payment
gateway package, no PDF/Excel generation library, and no barcode
library in `composer.json`. Exports are CSV. Payments are manual
verification records only. Do not claim otherwise to customers.

## 2. System requirements and compatible versions

| Requirement | Minimum / verified |
|---|---|
| PHP | 8.2+ per `composer.json`; **8.3** is the verified version (8.3.6). Required extensions: `pdo_mysql`, `mbstring`, `xml`, `curl`, `zip`, `bcmath`, `intl`, `gd`, `redis` (only if using the Redis queue/cache driver) |
| Composer | 2.x (needed on any machine that installs dependencies; Composer is not committed to the repo) |
| Node.js + npm | For Vite/Tailwind builds (Node 18+ works with Vite 7; use the current LTS) |
| MySQL | 8.0 (verified 8.0.46). MariaDB/PostgreSQL configs exist in `config/database.php` but are **not** the verified target — do not deploy on them without re-running the full verification |
| Redis | 7.x if the Redis driver is used (verified 7.0.15); optional otherwise |
| Web server | nginx + PHP-FPM for production (see `docs/DEPLOYMENT.md`); `php artisan serve` for local development only |
| OS | Ubuntu 24.04 verified. Windows instructions are given in §3 but were **not** executed in the verification environment — they follow standard Laravel practice |
| Disk / memory | Sandbox verification used 1.5 shared CPUs and a 128 MB InnoDB buffer pool. Production sizing is untested; see the performance evidence in `docs/PRODUCTION_READINESS.md` before sizing a host |

PHP/Composer/MySQL/Redis installed via `apt` do **not** survive
runtime/VM replacement in the sandbox. Treat every environment as
re-provisionable from `docs/DEPLOYMENT.md`; never assume a sandbox
install persists.

## 3. Fresh installation on Windows and Linux

### 3.1 Linux (Ubuntu 24.04 — verified path)

```bash
sudo apt update
sudo apt install -y php8.3 php8.3-cli php8.3-fpm php8.3-mysql \
  php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-bcmath \
  php8.3-intl php8.3-gd php8.3-redis mysql-server redis-server \
  git unzip nodejs npm
php -v        # must be 8.3.x
mysql --version
```

Install Composer from getcomposer.org (do not rely on an `apt`
Composer package being current). Start MySQL and Redis:

```bash
sudo systemctl enable --now mysql redis-server
sudo mysql -e "ALTER USER 'root'@'localhost' IDENTIFIED WITH mysql_native_password BY 'choose-a-strong-password';"
```

> The commands above are the standard Ubuntu path. The Phase 10
> sandbox used a local MySQL data directory and port 3307; production
> installs should use the distribution defaults (port 3306) and a
> dedicated application database user with least privilege — see §6.

### 3.2 Windows (standard Laravel path — not executed in verification)

1. Install PHP 8.3 for Windows (Thread Safe build matching your web
   server, or use WSL2 with Ubuntu and follow §3.1 — **WSL2 is the
   recommended Windows path** because the verified environment is
   Linux and queue/scheduler behaviour matches it).
2. Install Composer for Windows from getcomposer.org, Node.js LTS
   from nodejs.org, and MySQL 8.0 from dev.mysql.com (or use
   Laragon/XAMPP, which bundles PHP/MySQL — check that the bundled
   PHP is 8.2+ and that `pdo_mysql`, `bcmath`, `intl`, and `gd`
   extensions are enabled in `php.ini`).
3. Enable extensions in `php.ini`: `extension=pdo_mysql`,
   `extension=mbstring`, `extension=curl`, `extension=zip`,
   `extension=bcmath`, `extension=intl`, `extension=gd`,
   `extension=fileinfo`, `extension=openssl`.
4. Redis on Windows: use WSL2 Redis, or Memurai/Redis for Windows,
   or keep the database queue/cache drivers (the defaults) and
   skip Redis entirely.
5. Use PowerShell or Windows Terminal. The `php artisan`, `composer`,
   and `npm` commands in this handbook are identical on Windows,
   except path separators and the scheduler (use Task Scheduler to
   run `php artisan schedule:run` every minute, or run it inside
   WSL2 cron).

> If any Windows step behaves differently from this handbook, trust
> the error message and the Laravel documentation over this section,
> and record the correction in this handbook.

### 3.3 Shared post-install steps

After the platform tooling above, continue with §4 (clone +
dependencies), §5 (`.env`), §6 (database), §7 (migrations +
seeding), §8 (frontend build), §10 (startup), §11 (Super Admin).

## 4. Git clone and dependency installation

```bash
git clone https://github.com/RahatVortex98/bikrify-erp.git
cd bikrify-erp
git checkout main
git log --oneline -3        # confirm you are on the expected HEAD
composer install            # production: composer install --no-dev --optimize-autoloader
npm install
```

Notes:

- The repository remote is `origin`. Never force-push, never rewrite
  published history, never commit secrets (see §39). The `.gitignore`
  excludes `.env`, `vendor/`, `node_modules/`, SQLite files, and
  build output.
- `composer install` runs `package:discover` automatically. If you
  see `APP_KEY` errors during install, copy `.env.example` to `.env`
  first (see §5) — several post-install scripts boot the app.
- `composer.json` ships a `setup` script (`composer setup`) that
  installs dependencies, copies `.env`, generates a key, migrates,
  and builds assets. It targets a fresh SQLite checkout; for MySQL
  installs, configure `.env` **before** running it, or run the
  steps in §5–§8 manually.
- `composer test` runs `config:clear` then `php artisan test`.

## 5. Environment configuration and `.env` explanation

Copy the example file and edit it. Never copy a real `.env` from
another machine into chat, tickets, or the repository.

```bash
cp .env.example .env
php artisan key:generate
```

Key variables (exactly as present in `.env.example`; values shown
are the file's defaults, not real secrets):

| Variable | Default in `.env.example` | Meaning / notes |
|---|---|---|
| `APP_NAME` | `Laravel` | Display name. **Warning:** this overrides the `Bikrify ERP` fallback in `config/app.php`. Set `APP_NAME="Bikrify ERP"` for a recognisable install |
| `APP_ENV` | `local` | `local`, `staging`, or `production`. Debug and error detail follow this |
| `APP_KEY` | *(empty)* | Generated by `key:generate`. Never share it; never commit it |
| `APP_DEBUG` | `true` | Must be `false` in production |
| `APP_URL` | `http://localhost` | Public URL of the install; used for links and asset URLs |
| `APP_LOCALE` / `APP_FALLBACK_LOCALE` | `en` | Application locale. Bangla content is a product goal; locale files are not yet a translation system — do not promise full Bangla UI |
| `APP_TIMEZONE` | *(not present)* | Timezone is **hardcoded** to `Asia/Dhaka` in `config/app.php`. There is no `.env` override |
| `BCRYPT_ROUNDS` | `12` | Password hashing cost (tests override to 4) |
| `LOG_CHANNEL` / `LOG_LEVEL` | `stack` / `debug` | Log driver and level. Never log passwords, tokens, or payment details |
| `DB_CONNECTION` | `sqlite` | `sqlite` for local dev; `mysql` for MySQL 8 |
| `DB_HOST` / `DB_PORT` / `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | commented out (`127.0.0.1` / `3306` / `laravel` / `root`) | Uncomment and set for MySQL. There is no `DB_SOCKET` key in `.env.example` |
| `SESSION_DRIVER` / `SESSION_LIFETIME` | `database` / `120` | Database sessions, 120-minute lifetime. `SESSION_SECURE_COOKIE` must be set (see §39) when serving over HTTPS |
| `FILESYSTEM_DISK` | `local` | `local` disk root is `storage/app/private` — private files are served through controllers, never by direct URL |
| `QUEUE_CONNECTION` | `database` | `database` by default; `redis` when Redis is configured |
| `CACHE_STORE` | `database` | `database` by default; `redis` when Redis is configured. See the cache-table warning in §9 |
| `REDIS_CLIENT` / `REDIS_HOST` / `REDIS_PORT` / `REDIS_PASSWORD` | `phpredis` / `127.0.0.1` / `6379` | Redis connection. The `phpredis` PHP extension must be installed to use it |
| `MAIL_MAILER` | `log` | **Default writes mail to the log file.** Configure real SMTP before any launch that needs invitations, verification, or password-reset delivery (see §39 / `docs/RELEASE_CHECKLIST.md`) |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | `hello@example.com` / `${APP_NAME}` | Sender identity for framework mail |
| `AWS_*` | *(empty)* | Unused. S3 is defined in `config/filesystems.php` but no code path requires it |

After editing `.env`, clear cached config in development:

```bash
php artisan config:clear
php artisan cache:clear
```

Never run `config:cache` with a stale `.env`, and never cache
config in a way that bakes a development database path into a
production deploy — see `docs/DEPLOYMENT.md`.

## 6. Database creation and connection

### SQLite (local development default)

```bash
touch database/database.sqlite
```

`DB_CONNECTION=sqlite` uses `database/database.sqlite` with foreign
key constraints on. SQLite is convenient for development, but it is
**not** proof of MySQL behaviour: Phase 10 found four migration
incompatibilities and a fiscal-year defect that SQLite masked. Run
the suite against MySQL before trusting any schema or locking change
(see §37).

### MySQL 8 (verified target)

```sql
CREATE DATABASE bikrify CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'bikrify'@'127.0.0.1' IDENTIFIED BY 'use-a-strong-password';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, INDEX, ALTER,
      REFERENCES, CREATE TEMPORARY TABLES, LOCK TABLES, EXECUTE
      ON bikrify.* TO 'bikrify'@'127.0.0.1';
FLUSH PRIVILEGES;
```

Then in `.env`:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=bikrify
DB_USERNAME=bikrify
DB_PASSWORD=use-a-strong-password
```

Connection defaults in `config/database.php`: charset `utf8mb4`,
collation `utf8mb4_unicode_ci`, strict mode on, engine InnoDB.
Timezone: the application assumes Asia/Dhaka; set the MySQL session
timezone consistently (`SET GLOBAL time_zone = '+06:00'` was used in
Phase 10 verification). Isolation level is MySQL's default
`REPEATABLE-READ`, which the concurrency design relies on together
with explicit row locks — do not change it without re-running the
concurrency suite (§37).

> Least privilege matters: the verification sandbox used a local
> user limited to the designated databases. Never use the MySQL
> `root` account from the application, and never grant
> `FILE`/`SUPER`/`PROCESS` to the application user (the backup
> scripts run as an operator, not as the app user).

## 7. Migration and seeding procedures

There are **19 migration files**. They must run in filename order;
Laravel tracks them in the `migrations` table (which is why a live
database shows 113 tables while the migration files create 112).

```bash
php artisan migrate --force        # run pending migrations
php artisan migrate:status         # verify: 19 Ran, 0 pending
php artisan migrate:fresh --seed   # DESTRUCTIVE: drops all tables, re-runs, seeds (dev/test only — never production)
php artisan migrate:rollback --step=1   # roll back one batch (verify with migrate:status afterwards)
```

Seeding:

```bash
php artisan db:seed                # runs DatabaseSeeder -> PlatformSeeder only
php artisan migrate --seed         # migrate + seed in one step
```

`PlatformSeeder` is **idempotent** (`updateOrCreate`/`sync`) and
seeds only platform catalogue data:

- 4 subscription plans (Basic ৳999, SME ৳2,499, Professional
  ৳4,999, Enterprise ৳9,999 per month — editable defaults, not
  founder-confirmed prices), 8 industry profiles, 22 modules,
  21 features, 39 permissions.
- **No demo tenants, users, products, or transactions are seeded.**
  Dashboards show real data only. Do not add demo data to the
  seeder without founder approval.
- The chart of accounts is **not** seeded. It is created per tenant
  at registration by `AccountingService::ensureChartOfAccounts()`
  (see §26). Existing tenants created before Phase 6 are backfilled
  with `bikrify:init-accounting` (see §11/§39).

Migration rules (see §36 for the full procedure):

- Never edit a migration that has already run in a shared
  environment — add a new migration.
- Never use `migrate:fresh` outside development/test databases.
- MySQL identifier limit is 64 characters: name long indexes
  explicitly (Phase 10 fixed two over-length auto-generated names).
- Rollback (`down()`) must drop foreign keys **before** the indexes
  or columns they depend on, or MySQL refuses with errors 1553/1828.
- Columns using `nullOnDelete()` must be `nullable()` or MySQL
  rejects the migration (error 1830).

## 8. Frontend asset installation and build

```bash
npm install
npm run dev      # Vite dev server with hot reload (development)
npm run build    # production build into public/build
```

Vite entry points are `resources/css/app.css` and
`resources/js/app.js` (`vite.config.js`), with Tailwind CSS 4 via
`@tailwindcss/vite`. There are no runtime JavaScript dependencies
beyond what Livewire/Alpine provide; `axios` is present as a dev
dependency. Blade layouts load assets with `@vite(...)`; if styles
are missing after a deploy, the build did not run or `public/build`
was not deployed — see `docs/DEPLOYMENT.md`.

## 9. Queue, Redis, scheduler and cache configuration

### Queues

Default driver is `database` (`jobs`, `job_batches`, `failed_jobs`
tables, created by the framework migrations). Redis driver requires
the `phpredis` extension and `QUEUE_CONNECTION=redis`.

```bash
php artisan queue:work --tries=3 --timeout=90
php artisan queue:work --once        # process a single job (debugging)
php artisan queue:failed             # list failed jobs
php artisan queue:retry all          # retry failed jobs
```

Important facts for maintainers:

- There are **no business queued jobs** in the codebase. The only
  classes in `app/Jobs/` are Phase 10 verification probes
  (`VerificationProbeJob`, `VerificationFlakyJob`,
  `VerificationFailingJob`). Email verification, password reset,
  and invitation mail use Laravel's synchronous notification flow
  with the configured mailer — they are not queued jobs today.
- The `composer dev` script runs `queue:listen --tries=1
  --timeout=0` alongside the web server and Vite.
- **Cache-table trap (found in Phase 10):** with
  `CACHE_STORE=database` and a missing `cache` table, `queue:work`
  silently skips jobs (the worker's pause check swallows the
  missing-table error into the log). Always run migrations before
  starting workers on a fresh database, and monitor worker logs
  and `failed_jobs`.

### Scheduler

One scheduled job exists, in `routes/console.php`:

```php
Schedule::call([SubscriptionService::class, 'advanceExpired'])
    ->daily()
    ->name('subscriptions:advance-expired');
```

It moves expired trials/subscriptions to grace, then to expired
(see §18). Run it with the standard Laravel cron entry:

```cron
* * * * * cd /path/to/bikrify-erp && php artisan schedule:run >> /dev/null 2>&1
```

Verify registration with `php artisan schedule:list`. Actual
scheduler execution over time, worker restarts, and timeout
behaviour were **not** verified in Phase 10 — prove them on staging.

### Cache and sessions

- Cache default `database` (tables `cache`, `cache_locks`).
  Redis cache uses DB 1. The cache prefix defaults to the
  slugified app name.
- Sessions default to the `database` driver (`sessions` table),
  120 minutes, `http_only`, `SameSite=lax`. `SESSION_SECURE_COOKIE`
  has no hardcoded default — set it explicitly when serving HTTPS.

## 10. Local development startup

```bash
composer dev
```

This runs, concurrently: `php artisan serve` (http://127.0.0.1:8000),
the queue listener, `pail` log tailing, and `npm run dev`. Or run
the pieces separately:

```bash
php artisan serve
php artisan queue:work
npm run dev
```

First visit: the public site at `/` (home, features, industries,
solutions, pricing, about, contact). The tenant app lives under
`/app/*` and requires login + verified email + a usable
subscription. The Super Admin area lives under `/admin/*`.

Useful commands while developing:

```bash
php artisan tinker
php artisan route:list --name=app
php artisan schedule:list
php artisan config:show database   # inspect resolved config
```

## 11. First platform administrator setup

No Super Admin account exists in seed data, by design. Create it
with the founder's email (the command prompts for a password,
minimum 12 characters, hidden input; it refuses duplicate emails):

```bash
php artisan bikrify:create-super-admin --email=founder@example.com
```

The command creates a user with `tenant_id = NULL`,
`is_platform_admin = true`, `role = admin`, and a pre-verified
email. Platform admins resolve **no** tenant context
(`ResolveTenant` clears it), so they never see tenant data through
tenant-scoped queries — admin screens use explicit controllers.

Other maintenance commands (see §39 for full usage):

| Command | Purpose |
|---|---|
| `bikrify:init-accounting {--tenant=} {--all}` | Idempotently create missing chart/cash-bank/categories/tax-rate records for existing tenants. Never overwrites existing records, journals, or balances |
| `bikrify:integrity-check {--tenant=} {--json}` | Read-only 14-check reconciliation. Exit 1 on failure. Never fixes anything — it only reports |

## 12. Project folder structure and responsibilities

```text
bikrify-erp/
├── app/
│   ├── Console/Commands/      # bikrify:* artisan commands (3)
│   ├── Http/
│   │   ├── Controllers/       # Thin controllers: public site, auth, billing,
│   │   │                      # settings, exports, private-file access
│   │   └── Middleware/        # ResolveTenant, EnsureEntitled, EnsurePlatformAdmin,
│   │                          # EnsureSubscriptionUsable, SecurityHeaders
│   ├── Jobs/                  # Phase 10 verification probes only (no business jobs)
│   ├── Livewire/
│   │   ├── Admin/             # 3 Super Admin components
│   │   └── Tenant/            # 47 tenant components (one per screen area)
│   ├── Models/                # 101 Eloquent models (no SoftDeletes anywhere)
│   ├── Providers/             # AppServiceProvider (default Laravel wiring)
│   ├── Services/              # 31 services — ALL business logic lives here
│   └── Support/Tenancy/       # TenantContext, TenantScope, BelongsToTenant
├── bootstrap/app.php          # Middleware aliases + web-group appends + /up health
├── config/                    # Laravel config (see §5/§6/§9 for the ones that matter)
├── database/
│   ├── factories/             # UserFactory only
│   ├── migrations/            # 19 files (see §7)
│   └── seeders/               # DatabaseSeeder -> PlatformSeeder
├── docs/                      # This handbook, user manual, video content,
│                              # architecture/ER/verification evidence
├── public/                    # Web root; build output in public/build
├── resources/
│   ├── css/ js/               # Vite entry points
│   └── views/
│       ├── admin/             # Super Admin Blade views
│       ├── app/               # Tenant page views (thin: extend layout + mount Livewire)
│       ├── auth/              # Login/register/verify/reset views
│       ├── layouts/           # app / admin / public layouts + sidebars
│       ├── livewire/          # Livewire component views
│       └── public/            # Marketing site views
├── routes/
│   ├── console.php            # Scheduler registration + inspire command
│   └── web.php                # All 119 application routes (no api.php)
├── scripts/                   # backup.sh / restore.sh (Phase 10, operator-run)
├── storage/app/private/       # Private files (local disk root) — never public URLs
├── tests/
│   ├── Concurrency/           # Two-process worker harness
│   ├── Feature/               # 28 feature test files
│   └── Unit/                  # ExampleTest only
└── vite.config.js
```

Rules that keep the structure honest:

- Controllers and Livewire components are **thin**: they validate
  input, resolve the tenant/actor, call a service, and render.
  Business rules, transactions, and accounting postings belong in
  `app/Services/`.
- No business logic in Blade views. Views render data and mount
  components; the sidebar re-checks entitlements only to decide
  what to show.
- There are no Form Request classes and no Policy classes in the
  codebase. Validation lives in controllers/Livewire/services, and
  authorization lives in middleware + `User` helpers + service
  gates. Do not assume a policy exists for a model.
- `app/Support/Tenancy/` is the only place tenant resolution
  happens. Never add a second tenant-resolution mechanism.

## 13. Laravel application architecture

Request lifecycle for a tenant page:

```mermaid
flowchart LR
    Browser["Browser / Livewire"] --> Web["web middleware group"]
    Web --> ResolveTenant["ResolveTenant<br/>(resolve tenant from user)"]
    ResolveTenant --> SecurityHeaders["SecurityHeaders"]
    SecurityHeaders --> Auth["auth + verified"]
    Auth --> SubUsable["subscription.usable"]
    SubUsable --> Entitled["entitled:module/feature<br/>(403 if not entitled)"]
    Entitled --> Route["Route closure → Blade view"]
    Route --> Livewire["Livewire component"]
    Livewire --> Service["Service (transaction + rules)"]
    Service --> Models["Eloquent models<br/>(TenantScope)"]
    Models --> MySQL["MySQL 8"]
    Service --> Journal["JournalService / AccountingPostingService<br/>(same transaction)"]
```

Key architecture decisions:

- **Modular monolith, one database.** No microservices, no
  separate per-industry apps. Modules are enabled per tenant by
  entitlements (§18), not by deployment.
- **Service layer owns transactions.** Every operation that touches
  stock, money, or the General Ledger runs inside a database
  transaction in a service, with row locks (`lockForUpdate`) on the
  rows being contested and deterministic idempotency keys so
  retries replay instead of duplicating. See §37 for the
  concurrency pattern and its test harness.
- **No API layer.** All interaction is server-rendered Blade +
  Livewire. Livewire's own `livewire/update` and `livewire/upload-file`
  endpoints are framework routes; there are no custom JSON APIs to
  version or document.
- **Server-side truth.** Prices, totals, discounts, taxes, stock
  availability, and entitlements are computed on the server. The
  browser never supplies a total, a tenant id, a price, or a
  permission that the server trusts.
- **Money arithmetic.** The journal engine uses `bcmath` on
  2-decimal strings. Operational amounts originate as
  `decimal(15,2)` / `decimal(15,4)` columns; do not introduce
  float money arithmetic in new code.
- **Health check.** `GET /up` is configured in `bootstrap/app.php`.

## 14. Authentication and user lifecycle

Stack: Laravel session guard (`web`), Eloquent user provider,
`MustVerifyEmail` on `User`, database sessions, password broker
`users` (60-minute token expiry, 60-second resend throttle).

Routes (all in `routes/web.php`):

| Flow | Routes | Notes |
|---|---|---|
| Login | `GET /login` (`login`), `POST /login` (unnamed, `throttle:5,1`) | Success redirects to `admin.dashboard` for platform admins, else `app.dashboard` |
| Register | `GET /register` (`register`), `POST /register` (unnamed) | Creates tenant + owner via `TenantService::registerTenant()`; redirects to `verification.notice`. **No throttle on registration** (known open item O3) |
| Logout | `POST /logout` (`logout`) | Redirects to `home` |
| Forgot password | `GET/POST /forgot-password` (`password.request` / `password.email`, `throttle:5,1`) | Non-enumerating: same status message for known and unknown emails |
| Reset password | `GET /reset-password/{token}` (`password.reset`), `POST /reset-password` (`password.update`, `throttle:5,1`) | Minimum 8 characters, confirmation required; rotates `remember_token`; does **not** revoke other sessions |
| Email verification | `GET /email/verify` (`verification.notice`), `GET /email/verify/{id}/{hash}` (`verification.verify`, signed), `POST /email/verification-notification` (`verification.send`, `throttle:3,1`) | `verified` middleware gates the whole `/app` group |
| Invitations | `GET/POST /invitations/{token}/accept` (`invitations.accept`, POST `throttle:5,1`) | Token stored as SHA-256 hash, 7-day expiry; accepted users are pre-verified |

User lifecycle:

1. **Registration** (`RegisteredUserController@store`) calls
   `TenantService::registerTenant()` with `name`, `email`,
   `password`, `business_name`, `industry_slug`, `plan_slug`.
   The owner user is created with `role = owner`, a Main Branch
   and Main Warehouse are created, system roles are created, a
   trial subscription starts, entitlements sync, and the chart of
   accounts is initialised — all in one transaction. Registration
   sends no email itself; verification mail goes through the
   framework notification with the configured mailer (log driver
   by default — delivery unverified).
2. **Invitation** (`InvitationService::invite()`): only roles
   `manager` / `cashier` / `staff` may be invited; the user limit
   check counts pending invitations; the plain token is shown
   once. `accept()` requires a usable invitation and a matching
   email (case-insensitive).
3. **Login** resolves the user, then `ResolveTenant` sets
   `TenantContext` from the user's own `tenant_id` for the
   request. Platform admins get no tenant context.
4. **Suspension/deactivation** is a user `status` change plus
   subscription usability gating; there is no separate "banned
   users" table. Deleting users is not a normal operation — prefer
   status changes and branch unassignment so history stays intact.
5. **No in-app change-password form exists.** Password change
   happens only through the emailed reset link. No two-factor or
   social login exists. Do not document them as available.

`User` model facts: fillable `name, email, password, tenant_id,
is_platform_admin, role, phone, status`; `email_verified_at` is
**not** mass-assignable (use `forceFill` in setup/tests);
`password` and `remember_token` are hidden. Helpers:
`isPlatformAdmin()`, `isTenantOwner()`, `isTenantAdmin()`,
`canManageTenant()`, `hasPermission($key)`,
`accessibleBranchIds()`.

## 15. Multi-tenant architecture and TenantContext

Three files, one mechanism — `app/Support/Tenancy/`:

| Class | Responsibility |
|---|---|
| `TenantContext` | Process-static holder: `set()`, `get()`, `id()`, `hasTenant()`, `forget()`. Set once per request/job from the authenticated user |
| `TenantScope` | Global Eloquent scope: when a tenant is resolved, every query on a scoped model is constrained to `tenant_id = TenantContext::id()`. With no tenant (Super Admin), it adds no constraint, so platform code must explicitly opt out with `withoutGlobalScope(TenantScope::class)` where needed |
| `BelongsToTenant` | Trait for tenant-owned models: attaches `TenantScope` and auto-fills `tenant_id` from context on `creating` |

Resolution rules (enforced, not conventional):

- `ResolveTenant` middleware runs on every web request. It sets
  the context from the **authenticated user's own record only**
  and clears it for platform admins and guests. Tenant id is
  never read from request input, route parameters, headers, or
  cookies. Any code that accepts a client-supplied `tenant_id`
  is a security defect — reject it in review.
- Every tenant-owned table carries `tenant_id` with cascade
  delete (see §19). Models that intentionally lack the trait are
  platform-level (`IndustryProfile`, `ModuleRegistry`,
  `FeatureRegistry`, `Permission`, `SubscriptionPlan`, `Tenant`
  itself, `User`, `AuditLog`, `DemoRequest`, `Invitation`) or
  child rows that inherit tenancy through their parent
  (`StockTransferItem`, `StockAdjustmentItem`,
  `StockCountItem` — no `tenant_id` column).
- `TenantContext` is process-static. In tests, stale context leaks
  between simulated HTTP requests; call `TenantContext::forget()`
  between users/tenants (the test suite does this). In production
  each request resolves fresh. The auth guard reuses a user model
  across simulated requests in tests, so suspension/reactivation
  tests re-authenticate with a fresh `User::findOrFail()` — a test
  harness quirk, not a production defect.

```mermaid
flowchart TD
    Login["Authenticated user"] --> Resolve["ResolveTenant middleware"]
    Resolve -->|tenant user| SetCtx["TenantContext::set(user->tenant)"]
    Resolve -->|platform admin / guest| ClearCtx["TenantContext::forget()"]
    SetCtx --> Scope["TenantScope constrains all queries"]
    Scope --> Models["Tenant-owned models"]
    ClearCtx --> AdminCode["Admin code: explicit scopes only"]
```

Cross-tenant safety is tested, not assumed: the suite includes
tenant-isolation tests for URL access, exports, reports, and
private-file delivery. Any new feature must add a cross-tenant
negative test (§37).

## 16. BranchAccess and branch-level data restrictions

`App\Services\BranchAccess` (note the namespace — **not**
`App\Support\Tenancy\BranchAccess`) is the single enforcement point
for branch/warehouse access. All methods are static:

| Method | Behaviour |
|---|---|
| `assertCanAccessBranch(User $user, int $branchId): Branch` | Branch must exist **and** belong to the user's tenant, otherwise an indistinguishable "Branch not found" `AuthorizationException`. The branch id must be in `accessibleBranchIds()` |
| `assertCanAccessWarehouse(User $user, int $warehouseId): Warehouse` | Warehouse must exist in the tenant, then delegates to the branch check for its `branch_id` |
| `accessibleBranches(User $user): Builder` | Tenant branches limited to accessible ids |
| `accessibleWarehouses(User $user): Builder` | Tenant warehouses whose branch is accessible |

`User::accessibleBranchIds()` rules:

- Platform admin / tenant owner: all tenant branches.
- User with explicit `user_branch_assignments`: only those.
- Tenant admin (`canManageTenant()`) with no assignments: all.
- Any other staff with no assignments: `[]` (no branches).

Services enforce branch scoping in two places: explicit
`BranchAccess` assertions on incoming branch/warehouse ids, and
branch-scoped queries (`journalsQuery`, `salesQuery`,
`purchasesQuery`, `runsQuery`, report queries) that restrict staff
to accessible branches plus null-branch lines where applicable.
Branch ids in URLs or form data are never trusted without an
assertion. When adding a feature, decide its branch rule up front:
tenant-wide (owner/admin), branch-scoped (staff), or
branch-agnostic (platform catalogue) — and test the staff case.

## 17. Roles, permissions and authorization

There is **no seeded `accountant` role**. `TenantService::registerTenant`
creates exactly three system roles per tenant (`is_system = true`):
`Owner` (`owner`), `Manager` (`manager`), `Cashier` (`cashier`).
Additional roles are created per tenant as `Role` records with a
`tenant_id`-scoped slug, and permissions attach through the
`role_permissions` pivot. Users attach through `user_roles`.

`User::hasPermission($key)`: platform admins and tenant owners
always pass; otherwise the key must exist on one of the user's
roles. `User::canManageTenant()`: platform admin, owner, or admin
role. There are no Policy classes; services gate with
`requirePermission()` helpers (manager-or-permission) and
`EntitlementService` checks.

The 39 seeded permissions (see `PlatformSeeder`; keys are the
contract — do not rename them):

| Module | Permission keys |
|---|---|
| Products | `products.view`, `products.manage` |
| Sales | `sales.create`, `sales.view` |
| Inventory | `inventory.manage` |
| Purchases / parties | `purchases.manage`, `customers.manage`, `suppliers.manage` |
| Accounting | `accounting.view`, `accounting.manage`, `accounting.post`, `accounting.reverse`, `accounting.reports`, `accounting.accounts.manage`, `accounting.expenses.manage`, `accounting.bank.manage`, `accounting.periods.manage` |
| HR | `hr.view`, `hr.manage`, `hr.payroll` |
| Pharmacy | `pharmacy.view`, `pharmacy.manage`, `pharmacy.prescriptions.view`, `pharmacy.prescriptions.manage`, `pharmacy.dispense`, `pharmacy.recall.manage`, `pharmacy.batch.manage`, `pharmacy.reports` |
| Manufacturing | `manufacturing.view`, `manufacturing.manage`, `manufacturing.bom.manage`, `manufacturing.plan.manage`, `manufacturing.order.manage`, `manufacturing.material.issue`, `manufacturing.production.execute`, `manufacturing.quality.manage`, `manufacturing.cost.view`, `manufacturing.reports` |
| Settings | `settings.manage` |

Route-level protection is entitlement-only (module/feature). Finer
permission checks live inside Livewire components and services.
Never document a route as "role-restricted" without checking the
component/service. Payslip access is the strictest rule in the
system: `PayrollService::canViewPayslip()` allows the linked
employee themself, tenant managers, or `hr.payroll` holders
branch-scoped — `hr.view` alone never grants another employee's
payslip.

## 18. Plans, packages, entitlements and module access

`EntitlementService` is the single entitlement engine. No
controller, view, or service hardcodes a plan check; everything
goes through `moduleEnabled()`, `featureEnabled()`, `limit()`,
`checkLimit()`, `subscriptionUsable()`, and `visibleModules()`.

Data model:

- `subscription_plans` — the 4 plans with prices, trial days, and
  limits (`user_limit`, `branch_limit`, `product_limit`,
  `storage_limit_mb`, `grace_period_days`).
- `plan_modules` / `plan_features` — pivots to the catalogues
  (`module_registries`, `feature_registries`).
- `tenant_entitlements` — the **effective** grants. Each row has
  `module_key` or `feature_key`, `enabled`, `source`
  (`plan` / `custom_agreement` / `manual`), and optional
  `expires_at`. A module/feature is enabled if any enabled,
  unexpired row exists, from any source.
- `custom_agreements` — enterprise agreements that add
  modules/features and override user/branch/storage limits.
  Synced by `EntitlementManagerService::syncAgreementEntitlements()`.
- `subscriptions` — status lifecycle: `trial` → `active` →
  `grace` → `expired`, plus `suspended` / `cancelled`. History in
  `subscription_histories`. `SubscriptionService::advanceExpired()`
  runs daily via the scheduler (§9).
- `subscription_payments` — **manual** payments (bKash, Nagad,
  bank, cash, other) with `transaction_reference` and
  `sender_number`. A Super Admin reviews them
  (`approvePayment()` / `rejectPayment()`); approval extends the
  term and re-syncs entitlements. There is no gateway.
- `subscription_change_requests` — upgrade/downgrade requests
  with a linked manual payment. `canApplyPlan()` blocks a
  downgrade when current usage exceeds the target plan's limits.
  Nothing changes until admin approval (`applyPlanChange()`).
- `tenant_usage` — measured usage vs limits (written outside the
  services inventory; check callers before relying on it).

Seeded plans (editable defaults — founder has not confirmed prices):

| Plan | Monthly | Yearly | Trial | Users | Branches | Products | Storage | Modules |
|---|---|---|---|---|---|---|---|---|
| Basic | ৳999 | ৳9,990 | 14d | 3 | 1 | 500 | 1,024 MB | dashboard, pos, sales, products, inventory, purchases, customers, suppliers, expenses, reports, settings |
| SME | ৳2,499 | ৳24,990 | 14d | 10 | 3 | 5,000 | 5,120 MB | Basic + branches, wholesale, variants, batches, expiry, promotions |
| Professional | ৳4,999 | ৳49,990 | 14d | 25 | 10 | 20,000 | 20,480 MB | SME + accounting, hr, serials |
| Enterprise | ৳9,999 | ৳99,990 | 30d | 100 | 50 | 100,000 | 102,400 MB | All 22 modules incl. pharmacy, production |

Module keys (22): `dashboard, pos, sales, products, inventory,
purchases, customers, suppliers, expenses, accounting, hr,
pharmacy, production, branches, reports, wholesale, variants,
serials, batches, expiry, promotions, settings`. The manufacturing
entitlement key is **`production`**, not `manufacturing` (routes
and menu labels say "Manufacturing", the key says `production`).

Feature keys (21): `pos.barcode_scan`, `pos.discount`,
`pos.partial_payment`, `pos.returns`, `inventory.transfers`,
`inventory.adjustments`, `inventory.fefo`, `purchases.approvals`,
`expenses.approvals`, `accounting.journals`, `accounting.reports`,
`hr.payroll`, `pharmacy.prescriptions`, `pharmacy.batch_recall`,
`production.bom`, `production.quality`, `reports.export_pdf`,
`reports.export_excel`, `users.invite`, `branches.create`,
`products.import`.

> Catalogue honesty: `purchases.approvals` is seeded but **not
> enforced** (no approval gate exists in `PurchaseService`), and
> `reports.export_pdf` / `reports.export_excel` are seeded keys
> while exports are implemented as CSV (no PDF/Excel library is
> installed). Seeded catalogue rows are not proof of
> implementation. Do not build customer promises on them.

Middleware enforcement: `entitled:module,<key>` or
`entitled:feature,<key>` — **comma syntax**; the colon form fails.
`EnsureEntitled` returns 403. `EnsureSubscriptionUsable` redirects
unusable subscriptions to `billing.notice` (billing itself stays
reachable so tenants can always pay). The sidebar re-checks the
same keys to hide menu items; if a key changes in one place, the
other drifts — there is no central nav definition.

Limits: `EntitlementService::limit()` — `users`/`branches`:
active custom agreement wins over plan (default 1);
`products`: plan only (default 500); `storage_mb`: agreement over
plan (default 1024); anything else 0.

## 19. Database architecture and important relationships

Conventions (from the migration headers):

- Every tenant-owned table has `tenant_id` (cascade delete),
  `created_at`/`updated_at` except `stock_movements` (no
  `updated_at`; the model sets `$timestamps = false`).
- Money `decimal(15,2)`; quantities/costs `decimal(15,4)`.
- `products.category_id` / `brand_id` / `unit_id` intentionally
  have **no FK constraint** (portability to SQLite); integrity is
  enforced in `ProductService`/`CatalogService`.
- No model uses `SoftDeletes`. History is preserved by never
  deleting completed records; corrections are new records
  (reversals, supplementary runs, corrected completions).
- No model sets an explicit `$table` — Laravel plural defaults
  apply throughout.

Important tables — what each stores and which service is its
primary writer (relationship writes via Livewire/controllers also
exist; the service listed is the authoritative writer):

### Tenancy, plans, RBAC, subscriptions

| Table | Stores | Primary writer |
|---|---|---|
| `tenants` | One row per customer business; currency/timezone/status/onboarding | `TenantService` |
| `tenant_settings` | Per-tenant key/value settings (POS, HR, pharmacy settings) | `SaleService`, `HrService`, `PharmacyService` |
| `industry_profiles` | 8 industry profile definitions (JSON modules/behaviour) | `PlatformSeeder` only |
| `subscription_plans`, `plan_modules`, `plan_features` | Plans and their module/feature grants | `PlatformSeeder` (+ admin PackageManager) |
| `module_registries`, `feature_registries` | Module/feature catalogue | `PlatformSeeder` |
| `permissions`, `roles`, `role_permissions`, `user_roles` | Permission catalogue; per-tenant roles; assignments | Seeder / `TenantService` (roles); UI assignment via settings/team |
| `branches`, `warehouses`, `user_branch_assignments` | Branches, warehouses, user→branch scoping | `TenantService`, settings controllers |
| `users` | All users; `tenant_id` nullable (NULL = platform admin) | `TenantService`, `InvitationService` |
| `subscriptions`, `subscription_payments`, `subscription_histories` | Subscription lifecycle, manual payments, history | `SubscriptionService` |
| `tenant_entitlements` | Effective module/feature grants (plan/agreement/manual) | `EntitlementService`, `EntitlementManagerService` |
| `custom_agreements` | Enterprise agreements | Admin UI / `EntitlementManagerService` |
| `audit_logs` | Audit trail (actor, action, before/after JSON, IP) | `AuditService` only |
| `invitations`, `demo_requests`, `subscription_change_requests` | Team invites, public demo requests, plan-change requests | `InvitationService`, `SubscriptionService`, public controller |

### Catalog, inventory, parties

| Table | Stores | Primary writer |
|---|---|---|
| `products` | Product master incl. pharmacy fields, tracking flags, `manufacturing_type` | `ProductService` |
| `categories`, `brands`, `units` | Catalog taxonomies; units carry `base_unit_id` + `conversion_factor` | `CatalogService` |
| `product_variants`, `product_images`, `product_bundle_components`, `product_price_tiers` | Variants, private images, bundle composition, quantity tiers | `ProductService` |
| `batches` | Batch identity: number, supplier, dates, cost, `status` (active/quarantined/recalled), quarantine/recall audit fields | `InventoryService` |
| `serial_numbers` | Individual serials: status, location, warranty, sold date | `InventoryService` |
| `stock_balances` | Current stock per (branch, warehouse, product, variant, batch): `quantity`, `reserved_quantity`, `average_cost` | `InventoryService` only, always inside a movement transaction |
| `stock_movements` | **Immutable ledger.** One row per stock change; never updated/deleted | `InventoryService` only |
| `stock_transfers` (+items), `stock_adjustments` (+items), `stock_counts` (+items), `stock_reservations` | Transfer/adjustment/count workflows and held-sale reservations | `InventoryService` |
| `customers`, `customer_product_prices` | Customers + opening balances; per-customer special prices | `CustomerService` |
| `suppliers` | Suppliers + codes, credit terms, opening balances | `SupplierService` |

### Purchases and sales

| Table | Stores | Primary writer |
|---|---|---|
| `purchases`, `purchase_items` | Purchase orders + lines (server-side totals, sequential `PO-` refs) | `PurchaseService` |
| `purchase_receipts` (+items), `purchase_returns` (+items), `purchase_payments` | Goods receipts (`GRN-`), supplier returns (`PRTN-`), payments | `PurchaseService` |
| `sales`, `sale_items` | Sale invoices (`INV-`), lines with cost snapshots, serials, prescription links | `SaleService` |
| `sale_payments` | Split/partial payments, advances, store credit, exchange credit | `SaleService` |
| `sale_returns` (+items) | Customer returns (`RTN-`), restock/inspection outcomes | `SaleService` |
| `register_sessions`, `register_movements` | Cash register sessions + cash movements | `RegisterService`, `SaleService` |

### Accounting

| Table | Stores | Primary writer |
|---|---|---|
| `accounts` | Chart of accounts (36 defaults; group accounts `is_postable=false`) | `AccountingService`, `CashBankService` |
| `account_mappings` | Semantic key → account (22 keys, branch-0 + branch overrides) | `AccountingService` |
| `fiscal_years`, `accounting_periods` | Bangladesh FY (1 Jul–30 Jun) + monthly open/locked periods | `AccountingService` |
| `journal_entries`, `journal_lines` | Journal headers/lines. `type` column (not `entry_type`). Statuses draft/posted/reversed | `JournalService` only (via `postOnce` for automatic posting) |
| `cash_bank_accounts`, `cash_bank_transactions`, `bank_reconciliations` | Cash/bank/mobile-money accounts, movements, reconciliations | `CashBankService`, `AccountingService` (defaults) |
| `expense_categories`, `expenses` | Expense categories → GL accounts; expense workflow + private attachments | `ExpenseService` |
| `tax_rates` | Tax rate config (VAT 15% default) — configuration only, no compliance claim | `AccountingService` |

### HR, pharmacy, manufacturing

| Table | Stores | Primary writer |
|---|---|---|
| `departments`, `designations`, `employees`, `employee_documents` | Org structure, employees, private documents | `HrService` |
| `salary_structures`, `salary_components` | Effective-dated pay structures + components | `HrService` |
| `attendance_records`, `leave_types`, `leave_requests` | Attendance, leave config/requests | `HrService` |
| `salary_advances`, `payroll_runs`, `payroll_items` | Advances (FIFO recovery), snapshotted runs/items | `PayrollService` |
| `medicine_details`, `prescriptions`, `prescription_items`, `prescription_dispensings`, `batch_recalls` | Medicine extension, prescription lifecycle, dispensing history, recalls | `PharmacyService`, `PharmacyDispensingService` |
| `boms`, `bom_lines` | Versioned BOMs + lines | `ManufacturingService` |
| `production_plans`, `production_orders` | Plans (never reserve stock); orders with `bom_snapshot` JSON | `ManufacturingService` |
| `material_issues`, `production_logs`, `production_completions`, `production_costs` | Issues/returns, activity log, completions + costing, non-material costs | `ManufacturingService`, `QualityService` |
| `quality_templates`, `quality_checkpoints`, `quality_inspections`, `inspection_results`, `rework_orders`, `scrap_records` | QC templates/checkpoints/inspections/results, rework, scrap | `QualityService`, `ManufacturingService` |

Full ER documentation: `docs/ER_DIAGRAM.md`. Phase-by-phase
verification reports: `docs/VERIFICATION_PHASE*.md`.

Key relationships to remember:

- `Tenant` hasMany users, branches, warehouses, products,
  subscriptions, entitlements, settings, invitations.
- `Product` hasMany variants, images, batches, balances,
  movements; hasOne `medicineDetail`; belongsTo category/brand/unit
  (models `Category`, `Brand`, `Unit`).
- `Sale` belongsTo branch/warehouse/customer/cashier/prescription/
  register session; hasMany items/payments/returns.
- `JournalEntry` hasMany lines; belongsTo branch; self-references
  via `reversal_of_id`.
- `ProductionOrder` belongsTo plan/product/BOM/branch/warehouse;
  hasMany issues, completions, costs, logs, inspections, rework
  orders, scrap records.
- `Prescription` hasMany items/dispensings; `PrescriptionItem`
  hasMany dispensings; `quantity_dispensed` must never exceed
  `quantity_prescribed` (integrity check enforces this).

## 20. Model and service responsibilities

Models are deliberately thin: fillable/casts/relations plus a few
constants and helpers (e.g. `Batch::isExpired()`,
`Prescription::canDispense()`, `StockMovement` type constants,
`Account::TYPES`, `AccountMapping::KEYS`). All rules live in
services. Notable model facts:

- `User` — auth + `hasPermission` / `accessibleBranchIds` /
  `canManageTenant` helpers (§14/§16).
- `StockMovement` — `$timestamps = false`; the only model without
  `updated_at`.
- Manufacturing models (`Bom`, `ProductionOrder`, etc.) use
  `guarded = ['id']` rather than `$fillable`.
- `Expense` and `PayrollRun` fillables omit `idempotency_key`
  although the column exists — services set it by direct
  assignment; do not mass-assign it.
- `SaleItem` carries `serial_numbers` (JSON) and `prescription_ref`;
  `sale_items.prescription_item_id` links dispensed lines to
  prescription items.

Services (31 files in `app/Services/`). The authoritative
signatures are in the code; the table below is the map, not a
substitute for reading the service:

| Service | Owns |
|---|---|
| `TenantService` | Registration, roles/branches/warehouses creation, chart initialisation |
| `SubscriptionService` | Trials, manual payment review, plan changes, `advanceExpired()` |
| `EntitlementService` | The entitlement engine (§18) |
| `EntitlementManagerService` | Agreements + manual grants |
| `AuditService` | Static `log()` — the only writer of `audit_logs` |
| `BranchAccess` | Branch/warehouse assertions (§16) |
| `CatalogService` | Categories, brands, units |
| `ProductService` | Products, variants, images, code uniqueness |
| `ProductImportExportService` | Atomic product CSV import, tenant-scoped CSV export |
| `InventoryService` | The stock ledger (§23) |
| `SupplierService` / `CustomerService` | Party masters, ledgers, balances, opening-balance journals |
| `PurchaseService` | PO lifecycle, receiving, returns, payments (§24) |
| `SaleService` | Checkout, drafts, payments, returns/exchanges, pricing (§25) |
| `RegisterService` | Cash register sessions + expected cash |
| `ReportService` | Sales reports (revenue vs gross profit only — no net profit) |
| `AccountingService` | Chart, mappings, fiscal years/periods, opening balances |
| `JournalService` | Journal engine: drafts, posting, reversal, balances (§26) |
| `AccountingPostingService` | Automatic GL posting from operations (§26–§30) |
| `FinancialReportService` | Trial balance, P&L, balance sheet, cash flow, aging, statements, reconciliation |
| `CashBankService` | Cash/bank accounts, vouchers, transfers, reconciliation |
| `ExpenseService` | Expense categories + approval/accrual/payment workflow |
| `HrService` | Employees, structures, attendance, leave, documents, settings |
| `PayrollService` | Payroll runs, advances, payslip access |
| `PharmacyService` | Medicines, batches, prescriptions, recalls, reports |
| `PharmacyDispensingService` | Dispensing through `SaleService::checkout()` |
| `ManufacturingService` | BOMs, plans, orders, issues, costing, completions |
| `QualityService` | Inspections, rework, scrap |
| `ManufacturingReportService` | Manufacturing reports + CSV |
| `InvitationService` | Team invitations (token hash, 7-day expiry) |
| `TenantProfileService` | Tenant profile, logo, industry changes |

Constructor dependencies matter: `SaleService` requires
`PharmacyService` (non-nullable) because the prescription gate
runs inside checkout; `AccountingPostingService` requires
`AccountingService`, `JournalService`, `EntitlementService`.
When writing tests, construct services through the container —
never with `new` and a subset of dependencies.

## 21. Routes, controllers and Livewire architecture

- **127 routes total** (`php artisan route:list` during
  documentation inspection): 119 in `routes/web.php` + 8
  framework/Livewire routes (Livewire assets/update/upload,
  `storage.local`, `/up` health).
- **No API routes.** Do not add an API without founder approval
  and a full auth/isolation design.
- Route groups in `routes/web.php`:
  - Public site (`/` etc., `PublicSiteController`) + demo request
    (`POST /demo-request`, unthrottled — known gap).
  - Guest auth group; authenticated group (logout, verification).
  - Tenant app: middleware `auth`, `tenant`, `verified`,
    `subscription.usable`, prefix `/app`, name prefix `app.`.
    Inside it, each module group adds `entitled:module,<key>`
    (transfers/adjustments use `entitled:feature,<key>`).
  - Billing group (`auth` + `tenant` only): `/billing`,
    `/billing/payment`, `/app/logo` — deliberately reachable
    without verification or a usable subscription.
  - Super Admin: middleware `auth`, `platform.admin`, prefix
    `/admin`, name prefix `admin.`.
- Almost every tenant GET page is a closure returning a Blade view
  that mounts one Livewire component. Example:
  `GET /app/pos` → `view('app.pos')` →
  `livewire:tenant.pos-terminal`. The page `<title>`/heading comes
  from the view. 50 Livewire components exist: 47 tenant + 3 admin.
  Two components have no route of their own: `Tenant\PlanManager`
  (`tenant.plan-manager`, referenced by no view found) and
  `Tenant\PosSettings` (embedded only inside the POS terminal).
  Do not document them as reachable pages.
- Controllers are thin and few: `PublicSiteController`,
  `TenantDashboardController` (KPIs: today's/month's sales,
  customer dues, counts of products/customers/suppliers/branches/
  users + recent sales), `TenantSettingsController` (profile,
  branches/warehouses, team, invitations), `BillingController`,
  `OnboardingController`, admin controllers, auth controllers,
  and access/export controllers (`ProductImageController`,
  `ProductExportController`, `AccountingExportController`,
  `HrAccessController`, `PharmacyAccessController`,
  `PharmacyExportController`, `ManufacturingExportController`).
  Export controllers return CSV; access controllers serve private
  files with tenant/permission checks and sanitised filenames.
- The tenant sidebar (`layouts/app.blade.php`) is entitlement-gated
  per block with the exact labels documented in the user manual.
  It also contains a dynamic module loop that renders each
  entitled module's registry name as a link to `app.dashboard` —
  observed behaviour, preserved as-is; the conditional blocks
  below it are the real navigation. The sidebar is desktop-only
  (`hidden md:flex`); no mobile navigation markup exists in the
  layout. HR Settings and Pharmacy Settings have no sidebar links;
  they are reached from their module dashboards.
- Livewire conventions (from the codebase): components resolve
  the tenant via a private `tenant()` helper
  (`TenantContext::get() ?? auth()->user()?->tenant`); actions
  type-hint services; `ValidationException`s map to `addError()`;
  cards use `rounded-xl border border-slate-200 bg-white p-5
  shadow-sm`; primary buttons `bg-[#0F1E3A]`; inputs
  `rounded-lg border border-slate-300 px-3 py-2`. Follow these
  when adding UI so new screens match.
- Middleware (all in `app/Http/Middleware/`, aliases in
  `bootstrap/app.php`): `ResolveTenant` and `SecurityHeaders` are
  appended to the whole `web` group. `SecurityHeaders` sets
  `X-Content-Type-Options`, `X-Frame-Options: SAMEORIGIN`,
  `Referrer-Policy`, `Permissions-Policy`, and HSTS (HTTPS only).
  There is **no Content-Security-Policy header** (open item O1).

## 22. Product catalog and inventory architecture

Catalog services: `CatalogService` (categories/brands/units),
`ProductService` (products/variants/images/tiers/bundles),
`ProductImportExportService` (CSV). UI: `ProductManager`,
`CatalogManager` (`/app/products`, `/app/catalog`).

Product model essentials:

- Identity: `sku` unique per tenant across products **and**
  variants; `barcode` likewise. `assertCodeAvailable()` enforces
  this. Category/brand/unit are stored as both id columns
  (`category_id`, `brand_id`, `unit_id` — no FKs) and legacy
  string columns (`brand`, `unit` default `pcs`).
- Pricing: `purchase_price`, `selling_price`, `wholesale_price`,
  `tax_percent`, quantity `product_price_tiers`
  (`min_quantity` → price, variant-aware), per-customer
  `customer_product_prices`. Resolution order in
  `SaleService::resolvePrice()`: customer special price →
  quantity tier (highest `min_quantity` ≤ qty) → variant price →
  product price. All server-side.
- Types: `product_type` (default `standard`; bundles use
  `product_bundle_components`); `manufacturing_type`:
  `raw_material`, `component`, `semi_finished`,
  `finished_product`, `packaging`, `consumable`, `by_product`
  (set via `ManufacturingService::setManufacturingType()`).
- Tracking flags: `track_batch`, `track_serial`,
  `is_perishable`, `weight_based`, `warranty_months`.
- Pharmacy fields live on the product row: `generic_name`,
  `strength`, `dosage_form`, `manufacturer`,
  `requires_prescription`; extended by `medicine_details`
  (see §29).
- Units: `units.base_unit_id` + `conversion_factor` define
  derived units. All stock quantities are stored in the product
  base unit; line quantities convert with `unit_factor`
  (`SaleService::calculateLines()`, `ManufacturingService::unitFactor()`).
  A unit that cannot convert to the product base unit throws —
  never silently approximate.
- Images: stored on the **private** disk via
  `ProductService::storeImage()`; served by
  `ProductImageController` with tenant checks. Upload validation:
  product photo/gallery inputs validate image type, max 2048 KB
  (Livewire layer).
- Import: `importCsv()` is atomic (all-or-nothing); export is
  tenant-scoped CSV (`ProductExportController`). There is no
  Excel (xlsx) import/export.

Inventory operations live in `InventoryService` (§23) with UI in
`StockDashboard`, `StockOperations`, `TransferManager`,
`AdjustmentManager`, `CountManager`. Opening stock is recorded
once per balance key via `openingStock()` (duplicate → error
telling the user to use an adjustment). Stock counts snapshot
`system_quantity` at creation but do **not** freeze the location —
later movements can make completion fail against the current
balance; the user must re-count. This is a known limitation, not
a bug to "fix" by deleting history.

## 23. Immutable stock movement ledger

This is the heart of the system. One rule governs everything:

> **Every stock change is a `stock_movements` row inside a
> transaction that also updates `stock_balances`. Movements are
> never updated or deleted. Corrections are new movements.**

`InventoryService` (1051 lines) is the only writer of movements
and balances. Balance key: `(tenant, branch, warehouse, product,
variant_id, batch_id)` with 0-sentinels. `StockBalance` holds
`quantity`, `reserved_quantity`, and weighted-average
`average_cost`. Available = on-hand − reserved.

Movement types (`StockMovement` constants):

- IN: `opening`, `purchase_in`, `transfer_in`, `adjustment_in`,
  `count_in`, `return_in`, `production_in`, `production_return`.
- OUT: `sale_out`, `transfer_out`, `adjustment_out`,
  `count_out`, `damage_out`, `return_out`, `production_out`.

Core methods:

| Method | Behaviour |
|---|---|
| `balanceForUpdate(...)` | Row-locks (`lockForUpdate`) the balance row, creating a zero row if absent. The concurrency anchor for every stock change |
| `availableQuantity(...)` | Sum of `quantity − reserved_quantity` (batch filter only when `batch_id > 0`) |
| `fefoAllocations(...)` | FEFO: usable balances earliest-expiry first (null expiry = far future), unbatched last, blocked batches excluded. Throws "Not enough usable stock" if short. Each allocation carries the balance's `average_cost` |
| `stockIn(...)` | Inbound. Weighted-average cost update under row lock. Expired inbound rejected unless `allow_expired_inbound` (sale-cancellation reversals). Serials via `handleInboundSerials()`; `reuse_serials` flips SOLD → IN_STOCK. Idempotency: existing movements for the key (exact or `key:%` prefix) are returned. Out-of-list `movement_type` is coerced to `purchase_in` |
| `stockOut(...)` | Outbound. Explicit batch → single allocation (with `assertBatchUsable` unless `allow_blocked_batch`); batch-tracked without explicit batch → FEFO; otherwise unbatched. Available-stock check unless negative-stock-eligible. Movements at balance average cost (or FEFO cost). Serials validated + marked SOLD (`return_out` → RETURNED). Per-allocation idempotency keys `:line:{i}:alloc:{j}`. Out-of-list types coerce to `sale_out` |
| `reserve()` / `releaseReservation()` | Held sales and transfer approvals increment/decrement `reserved_quantity` under row lock; release floors at 0 |
| `resolveBatch(...)` | Resolve by id or create from `batch_number`; rejects batch data for non-batch products, requires a batch number for batch-tracked products, rejects expiry before manufacture date |
| `assertBatchUsable(...)` | For `sale_out` / `transfer_out` / `production_out` only: rejects expired, quarantined, and recalled batches. Other types (e.g. authorised write-offs with `allow_blocked_batch`) may remove blocked stock |
| `createTransfer` / `approveTransfer` / `completeTransfer` / `cancelTransfer` | Draft → reserve at source (`in_transit`) → post `transfer_out` + `transfer_in` at source average cost → `completed`. Approval and completion both row-lock and re-check status, so concurrent completions replay instead of double-moving stock (Phase 10 defect C3) |
| `createAdjustment` / `approveAdjustment` / `cancelAdjustment` | Draft with signed `quantity_change`; positive → `adjustment_in`, negative → `adjustment_out` at average cost |
| `createCount` / `completeCount` / `cancelCount` | Variance → `count_in` / `count_out`; negative variance checked against the **current** balance |
| `valuation(...)` | SQL-aggregated weighted-average valuation grouped by product (Phase 10 fix P1: was PHP hydration, 3.7× slower) |
| `lowStock(...)` / `expiredStock(...)` | Low-stock (quantity ≤ max of reorder/min thresholds, threshold must be > 0) and expired-batch listings. `lowStock()` still hydrates all balances and filters in PHP — unmeasured at scale |

Negative stock: `SaleService::allowsNegativeStock()` reads tenant
setting `pos.allow_negative_stock` (default off). Even when on,
only products tracking **neither** batches nor serials may go
negative; batch/serial products always enforce availability and
FEFO. Negative balances are recorded transparently as movements
and audit-logged. Never bypass this in a new flow.

## 24. Purchase and supplier workflow

Services: `PurchaseService`, `SupplierService`. UI:
`PurchaseManager` (`/app/purchases`), `SupplierManager`
(`/app/suppliers`).

```mermaid
flowchart TD
    PO["createPurchase()<br/>DRAFT, PO-000001, server totals"] --> Order["orderPurchase()<br/>DRAFT → ORDERED"]
    Order --> Receive["receivePurchase()<br/>GRN-000001"]
    Receive --> StockIn["InventoryService::stockIn()<br/>purchase_in, FEFO batches, serials"]
    Receive --> PostReceipt["AccountingPostingService::postPurchaseReceipt()<br/>Dr Inventory / Cr AP (goods-received basis)"]
    Receive --> More{"More qty<br/>to receive?"}
    More -->|Yes| Receive
    More -->|No| Pay["recordPayment()<br/>due-guarded"]
    Pay --> PostPay["postPurchasePayment()<br/>Dr AP / Cr Cash-Bank or Advances"]
    Receive --> Return["returnPurchase()<br/>PRTN-000001"]
    Return --> StockOut["stockOut(return_out, FEFO)"]
    Return --> PostReturn["postPurchaseReturn()<br/>Dr AP / Cr Inventory at PO cost"]
```

Rules a maintainer must preserve:

- `createPurchase()` requires the `purchases` module + branch/
  warehouse access; idempotency by `Purchase.idempotency_key`
  checked **before** any work; one line per product+variant;
  inactive products rejected; server-side totals; reference
  `PO-000001` (max-id + 1, row-locked) or a validated supplied ref.
- `orderPurchase()`: draft → ordered. **Purchase approvals are
  seeded (`purchases.approvals`) but not enforced** — there is no
  approval method. Do not document an approval workflow.
- `receivePurchase()`: idempotency check before the status gate,
  purchase row lock, in-transaction replay re-check, 3 attempts,
  unique-violation → replay (Phase 10 defect C4). Per line,
  quantity ≤ `remainingQuantity()`; **already-expired batches are
  rejected**; batches resolve/create via
  `InventoryService::resolveBatch()` (supplier-linked); receipt
  posts `purchase_in`; status becomes `partially_received` /
  `received`; `postPurchaseReceipt()` runs in the same
  transaction. Single-location POs only (known limitation).
- `returnPurchase()`: only partially-received/received POs;
  quantity ≤ received − already returned; value at PO unit cost;
  `stockOut(return_out)` with FEFO when no explicit batch; return
  items record the batch each unit actually came from.
- `recordPayment()`: cancelled/draft rejected; amount > 0 and
  ≤ `dueAmount()` (PO-total basis: grand − returns − paid; the
  GL basis differs — see §27); methods in
  `PurchasePayment::METHODS`; `advance` requires
  `assertAdvanceSufficient()`; 3 attempts + unique-violation
  replay. No supplier advance-payment workflow beyond the
  `advance` payment method and cash/bank advance records.
- `SupplierService::balanceDue()` is the **operational** balance
  (PO-total basis). `FinancialReportService::supplierReconciliation()`
  reconciles it to the goods-received GL basis explicitly — never
  present both numbers as the same liability (§27).
- Opening balances post idempotent journals via
  `AccountingService::postPartyOpeningBalance()`; edits post a
  delta journal (`postOpeningBalanceDelta()`).

## 25. POS and sales workflow

Services: `SaleService` (1273 lines), `RegisterService`,
`ReportService`. UI: `PosTerminal` (`/app/pos`, embeds
`PosSettings`), `SalesManager` (`/app/sales`),
`RegisterManager` (`/app/registers`), `CustomerManager`,
`ReportsManager`.

```mermaid
flowchart TD
    Cart["Cart lines"] --> Price["calculateLines() + resolvePrice()<br/>customer price → tier → variant → product"]
    Price --> Draft["createDraftSale()<br/>DRAFT or HELD (reserves stock)"]
    Draft --> Complete["completeSale()"]
    Complete --> RxRules["assertPrescriptionRules()<br/>+ PharmacyService::assertPrescriptionLinks()<br/>(row-locked, only when prescription linked)"]
    RxRules --> StockOut["InventoryService::stockOut()<br/>sale_out, FEFO, expiry/serial rules"]
    StockOut --> Costs["Cost snapshots from movements<br/>(gross profit basis)"]
    Costs --> Pay["applyPayments()<br/>split/partial, credit limit, change_due"]
    Pay --> Register["Register session link + cash movements"]
    Register --> PostSale["AccountingPostingService::postSale()<br/>Dr Cash/Bank/AR / Cr Revenue + VAT"]
    PostSale --> PostCogs["postSaleCogs()<br/>Dr COGS / Cr Inventory"]
```

Rules a maintainer must preserve:

- Checkout is one transaction: `checkout()` creates a draft then
  calls `completeSale()`. Replaying a completed sale's
  idempotency key returns it as-is — no double deduction.
- Completion re-prices lines from current master data;
  completion-time batch/serial/prescription choices override
  draft choices. Held sales reserve stock via `reserveForSale()`;
  completing releases the sale's own reservations first.
- Prescription gate: when setting
  `pos.require_prescription_record` is on, every
  `requires_prescription` line needs a `prescription_ref`
  string. When a `prescription_id` is linked, the authoritative
  gate (`assertPrescriptionLinks()`) verifies the prescription
  (verified, in-date, dispensable) and row-locks each
  `PrescriptionItem`, requiring `remaining() ≥ base_quantity`.
  The gate never ran in Phase 8 due to a nullable dependency
  that the container never resolved — `SaleService` now takes
  `PharmacyService` as a required constructor dependency. Do not
  make it nullable again.
- Payments (`applyPayments()`, private): split/partial; methods
  in `SalePayment::METHODS`; `store_credit` capped at the
  customer's store-credit balance; `advance` requires a customer
  and `assertAdvanceSufficient()`; cash over-tender becomes
  `change_due`; store-credit/advance over-tender is clamped;
  other methods over the due amount error; partial payment
  requires the `pos.partial_payment` feature + credit-limit
  check; **walk-in sales must be paid in full** (partial/credit
  requires `customer_id` in the checkout `$data`).
- `recordPayment()` (dues collection): idempotency key stored as
  `{key}:pay:0` — the replay check **must** use the suffixed key
  (Phase 10 defect C5 was a bare-key check that could never
  match). Sale row lock, in-transaction re-check, 3 attempts,
  unique-violation → replay.
- Returns (`returnSale()`): requires `pos.returns` feature;
  quantity ≤ `returnableQuantity()`; serials must match sold
  serials; money first reduces dues, only the paid remainder can
  be refunded or taken as store credit; restock uses the original
  batch allocations in order (preferred-batch override validated);
  damaged/non-restocked lines stay out of stock; fully-returned
  sale → `RETURNED`; cash refunds record a register REFUND
  movement; prescription-linked returns call
  `releaseReturnedDispensing()`.
- Exchanges (`exchangeSale()`): return with
  `refund_method=exchange_settlement` + new checkout with
  exchange credit, in one transaction. Excess credit over the
  replacement total is **forfeited for walk-in sales** (no
  customer account to hold it).
- Cancellation (`cancelSale()`): completed sales with no returns
  only. Restocks batch-by-batch at original movement costs,
  sets `due = 0`, posts `postSaleCancellation()`, and **does not
  auto-refund** — the paid portion becomes a customer advance in
  the GL.
- Registers: `RegisterService` opens sessions per branch,
  computes expected cash from movements, and closes with counted
  cash; only the closing **difference** posts to the GL
  (`postRegisterDifference()`: shortage Dr Cash-Shortage/Cr Cash,
  overage Dr Cash/Cr Other Income). Register movements do not
  post individually.
- Reports (`ReportService`): daily/monthly sales, by product /
  category / customer / cashier / branch, payment-method
  breakdown, discounts & tax, returns & refunds, gross profit
  (from cost snapshots), outstanding dues. **Revenue vs gross
  profit only — no net profit** (net profit lives in accounting
  P&L). All branch-scoped.
- Settings (`TenantSetting` keys, via `SaleService::setSetting()`):
  `pos.allow_negative_stock`, `pos.require_prescription_record`,
  `pos.receipt_header`, `pos.receipt_footer`. Only these four
  keys are settable through that method.

## 26. Accounting and General Ledger architecture

Services: `AccountingService`, `JournalService`,
`AccountingPostingService`, `FinancialReportService`,
`CashBankService`, `ExpenseService`. UI: `AccountingDashboard`,
`ChartOfAccountsManager`, `JournalManager`, `LedgerManager`,
`FinancialReportsManager`, `CashBankManager`,
`ReceivablesManager`, `PayablesManager`,
`AccountingSettingsManager`.

Chart (36 accounts, `AccountingService::DEFAULT_ACCOUNTS`):
assets 1000–1080 (incl. 1010 Cash, 1020 Bank, 1030 AR, 1040
Inventory, 1070 Employee Advances, 1080 WIP), liabilities
2000–2070 (2010 AP, 2020 Customer Advances, 2030 Supplier
Advances, 2050 VAT Payable, 2070 Salaries Payable), equity
3000–3030 (3020 Retained Earnings, 3030 Owner Drawings
debit-normal), income 4000–4030 (4010 Sales Revenue, 4020 Sales
Return debit-normal contra-revenue, 4030 Other Income), expenses
5000–5095 (5010 COGS, 5030 Salaries, 5090 Other Expenses, 5095
Scrap & Wastage Loss). The five group accounts
(1000/2000/3000/4000/5000) are system accounts with
`is_postable = false`. `ensureDefaults()` is private and
idempotent: it creates only missing defaults (chart, mappings,
fiscal year, one Cash + one Bank account, 7 expense categories,
`VAT 15%` tax rate) and never overwrites existing records,
journals, or balances. Public entry points:
`ensureChartOfAccounts()` and `initializeAccounting()` (permission
`accounting.accounts.manage`, audit-logged; used by
`bikrify:init-accounting`).

Mappings (22 keys, `AccountMapping::KEYS`): `cash`→1010,
`bank`→1020, `accounts_receivable`→1030, `inventory`→1040,
`accounts_payable`→2010, `customer_advances`→2020,
`supplier_advances`→2030, `vat_payable`→2050,
`retained_earnings`→3020, `sales_revenue`→4010,
`sales_return`→4020, `other_income`→4030, `cogs`→5010,
`cash_shortage_expense`→5090, `cash_overage_income`→4030,
`opening_balance_equity`→3020, `salary_expense`→5030,
`salary_payable`→2070, `employee_advances`→1070,
`work_in_progress`→1080, `finished_goods`→1040,
`scrap_loss`→5095. Branch-specific mappings override branch-0.
`mappingAccount()` throws when a mapping is missing or inactive
— automatic posting fails loudly and rolls the operational
transaction back, never silently drops the entry.

Journal engine (`JournalService`):

- Invariants: total debit = total credit (bcmath, 2 decimals),
  ≥ 2 lines, positive amounts, exactly one positive side per
  line, accounts must belong to the tenant, be active, and be
  postable; customer/supplier dimensions must belong to the
  tenant; locked-period posting rejected; unique reference per
  tenant; drafts editable/deletable, posted entries never edited
  or deleted — corrections only by reversal.
- `postOnce()` is the idempotent system-posting path: returns
  the existing entry for a reused key (posting it if still
  draft), else validates and posts in one transaction with 3
  attempts; `UniqueConstraintViolationException` → replay lookup
  (Phase 10 defect C1). Safe to nest in the caller's transaction.
- `reverse()` (permission `accounting.reverse`) creates a new
  POSTED reversal entry with debit/credit swapped, preserving
  branch/customer/supplier dimensions; reversing an
  already-reversed entry returns its first reversal. Reversal of
  a reversal is permitted and nets to the original state.
- `postedLinesQuery()` includes `posted` + `reversed` statuses;
  drafts never count. `accountBalance()` returns the signed
  balance in the account's normal direction.
- `JournalEntry.type` is the column name (not `entry_type`).
  Types include `manual`, `sale`, `purchase`, `payroll`,
  `production`, `closing`.

Fiscal years: Bangladesh FY 1 July–30 June.
`ensureFiscalYear()` creates the FY covering today + 12 monthly
periods (duplicate detection via `whereDate` — Phase 10 fix F2).
`createFiscalYear()` rejects end ≤ start and duplicate start
dates. `closeFiscalYear()` posts one CLOSING journal zeroing all
income/expense accounts into Retained Earnings (posted + reversed
lines in range, bcmath), then locks all periods; duplicate-guarded
and row-locked. `reopenFiscalYear()` unlocks periods and reopens
the FY **first**, inside the same transaction, then reverses the
closing journal (reversal needs an open period — Phase 10 fix F1).
Balance sheet uses the FY containing `as_of` for current profit,
and branch-filtered sheets disclose `unallocated` totals with
`branch_complete=false` instead of pretending to balance
standalone.

Automatic posting (`AccountingPostingService`) — every method is
a no-op when the `accounting` module is disabled, so Basic/SME
operational flows are unchanged. All postings use `postOnce()`
with deterministic keys. The complete posting map:

| Trigger | Journal |
|---|---|
| Sale completed | Dr Cash/Bank/Advances + Dr AR (due) / Cr Sales Revenue (net) + Cr VAT Payable; then Dr COGS / Cr Inventory from cost snapshots |
| Customer payment / advance | Dr Cash/Bank (or Customer Advances) / Cr AR |
| Sale cancellation | Reverse revenue/VAT; unpaid due Cr AR, paid portion Cr Customer Advances (credit held, no auto-refund); COGS reversal |
| Sale return | Dr Sales Return (net) + Dr VAT Payable / Cr AR (due part) + Cr Cash/Bank (refund) / Cr Advances (store/exchange credit); restock-only Dr Inventory / Cr COGS |
| Purchase receipt | Dr Inventory / Cr AP (goods-received value; completing receipt absorbs rounding to PO grand total) |
| Purchase payment | Dr AP / Cr Cash-Bank (or Cr Supplier Advances) |
| Purchase return | Dr AP / Cr Inventory at PO cost |
| Expense (accrual) | Dr expense-category account / Cr AP; payment: Dr AP / Cr Cash-Bank |
| Cash/bank voucher, transfer, advance | Via `postCashBank()` with resolved counterpart accounts |
| Register close difference | Shortage/overage only (§25) |
| Payroll approval / payment / advance | §28 |
| Production issue / return / completion / scrap / rework / cost | §30 |
| Opening balances | Customer Dr AR / Cr Retained Earnings; Supplier Dr Retained Earnings / Cr AP |

Draft journals (`createDraft`/`updateDraft`/`deleteDraft`/
`post`) require `accounting.post`; period-open is asserted at
posting time, not at draft creation. Posted-entry immutability is
service-layer only (no DB triggers) — do not add direct writes to
`journal_entries`/`journal_lines` anywhere else.

## 27. Customer and supplier ledger integration

Two bases exist and must never be conflated:

- **Operational basis** (`CustomerService::ledger()`,
  `SupplierService::ledger()`, `balanceDue()`): chronological
  party ledgers from operational records. Customer dues =
  opening balance + dues on completed/returned sales.
  Supplier balance = opening + PO grand totals − returns −
  payments (PO-total basis, including unreceived PO value).
- **GL basis** (`FinancialReportService`): AR/AP aging from
  posted journal lines. AP aging is **goods-received basis**:
  due = received value − returns − paid (unreceived PO value
  excluded), because the payable is recognised at receipt
  (`postPurchaseReceipt`), not at PO creation. A PO is a
  commitment, not a recognised payable.

`supplierReconciliation()` performs the three-way reconciliation
per PO (`po_total`, `cancelled_po_total`, `received_value`,
`unreceived_value`, `returns_value`, `payments_value`,
`operational_balance`, `recognized_payable`, `gl_ap_balance`,
`advances`, `difference` = GL − recognised, which must be 0 when
every receipt/return/payment posted once, plus
`operational_explained_difference`). `arAging()`/`apAging()` return
`rows`, `totals`, `gl_balance`, `difference`, `as_of` in buckets
current/30/60/90/over-90. Customer/supplier statements combine the
operational ledger with the GL party balance.

Opening balances: created/edited through the party services,
posting idempotent journals (`opening:{customer|supplier}:{id}`)
and delta journals on edit. Opening entry dates use the party's
`created_at`; a locked or missing past period can block posting,
and negative opening balances are not specially handled — known
sharp edges, documented in `docs/ACCOUNTING.md`. Do not "fix" them
by editing journal rows directly.

## 28. HR and payroll accounting integration

Services: `HrService`, `PayrollService`. UI: `HrDashboard`,
`EmployeeManager`, `AttendanceManager`, `LeaveManager`,
`PayrollManager`, `SalaryAdvanceManager`, `HrSettingsManager`.

```mermaid
flowchart TD
    Gen["generateRun()<br/>snapshot structure/attendance/leave"] --> Approve["approveRun()"]
    Approve --> PostAppr["postPayrollApproval()<br/>Dr Salary Expense / Cr Salary Payable"]
    PostAppr --> Pay["payRun()<br/>cash/bank account required"]
    Pay --> PostPay["postPayrollPayment()<br/>Dr Salary Payable / Cr Cash-Bank + Cr Employee Advances"]
    Pay --> Recover["FIFO advance recovery<br/>recovered_amount += allocation"]
    Adv["createAdvance() → approveAdvance()"] --> PayAdv["payAdvance()"]
    PayAdv --> PostAdv["postSalaryAdvance()<br/>Dr Employee Advances / Cr Cash-Bank"]
    Correct["createSupplementaryRun()<br/>corrects_run_id"] --> Approve
```

Rules:

- Salary structures are effective-dated and versioned.
  `createSalaryStructure()` rejects overlaps and auto-closes a
  prior open-ended structure the day before the new
  `effective_from`. A structure referenced by any payroll item
  **cannot be edited** — create a new version.
- Payroll runs snapshot everything at generation (structure,
  attendance, leave, earnings, deductions, advance allocations).
  Draft → approved → paid; approved/paid runs are immutable.
  Corrections happen only via supplementary runs
  (`corrects_run_id`) with explicit per-employee adjustments and
  no advance recovery.
- Item computation: fixed + %-of-basic components; absence
  deduction = absent days × daily rate; late deduction =
  floor(countable lates / lates-per-deduction-day) × daily rate;
  unpaid-leave deduction; deductions capped at gross. Advance
  recovery is FIFO (oldest `advance_date` first), capped at the
  `advance_recovery_cap_percent` setting (default 100%) of
  net-before-recovery and at net itself.
- `approveRun()` and `payRun()` are idempotent (already
  approved/paid returns as-is) with row lock + re-check —
  structurally safe under the Phase 10 concurrency races.
  `payRun()` requires a branch-compatible cash/bank account.
- HR settings (`TenantSetting` `hr.*`): working days default
  Sat–Thu `[6,0,1,2,3,4]`, shift start `09:00`, late threshold
  15 minutes, 3 lates = 1 deduction day, advance recovery cap
  100%. Attendance is manual only (no biometric/hardware import);
  check-in past the threshold flips PRESENT → LATE with
  `minutes_late`. Leave balances are calendar-year with **no
  carry-forward**. Payroll is monthly only. No statutory payroll
  compliance is claimed.
- Payslips: HTML from the DB snapshot (no PDF generation),
  access-controlled by `canViewPayslip()` (§17). Employee
  documents are private-disk files with a 5 MiB size guard and
  **no type allowlist** (founder decision O5).
- All payroll posting is a no-op when accounting is disabled;
  missing mappings throw and roll back the run transaction.

## 29. Pharmacy architecture and prescription dispensing

Services: `PharmacyService` (849 lines), `PharmacyDispensingService`.
UI: `PharmacyDashboard`, `MedicineManager`, `BatchManager`,
`PrescriptionManager`, `DispensingManager`, `RecallManager`,
`PharmacyReportsManager`, `PharmacySettingsManager`.

Medicine data extends the product row (§22): `generic_name`,
`strength`, `dosage_form` (validated against `DOSAGE_FORMS`:
Tablet, Capsule, Syrup, Suspension, Injection, Cream, Ointment,
Drops, Inhaler, Gel, Lotion, Suppository, Powder, Spray, Patch,
Other), `manufacturer`, `requires_prescription`; plus
`medicine_details` (pharma category, registration number, storage
instructions, temperature sensitivity, pack size + pack unit).
Pack-unit conversion is validated against the product unit.

Batches: `status` stored as `active` / `quarantined` / `recalled`;
expired/depleted are derived. FEFO never allocates expired,
quarantined, or recalled batches; explicit batch choices are
blocked for sales, transfers, and production issues
(`assertBatchUsable`). `quarantineBatch()` requires a reason and
refuses recalled batches; `releaseBatch()` refuses expired
batches. Receiving rejects already-expired batches. Batch
traceability (`batchTraceability()`) returns the batch, its stock,
all movements, purchase receipts + supplier, and sales.

```mermaid
flowchart TD
    Create["createPrescription()<br/>DRAFT, RX-000001"] --> Submit["submitPrescription()"]
    Submit --> Verify["verifyPrescription()<br/>explicit authorised act; upload never validates"]
    Verify --> Dispense["PharmacyDispensingService::dispense()"]
    Dispense --> Checkout["SaleService::checkout()<br/>gate re-validated inside; FEFO + accounting"]
    Checkout --> Rows["PrescriptionDispensing rows<br/>per batch actually deducted"]
    Rows --> Refresh["refreshPrescriptionStatus()<br/>PARTIALLY / FULLY_DISPENSED"]
    Return["SaleService::returnSale()"] --> Release["releaseReturnedDispensing()<br/>quantity_dispensed decremented"]
    Recall["createRecall() → submit → approve → activateRecall()"] --> Recalled["All matching batches → RECALLED<br/>snapshot + affected sales listed; no auto contact"]
```

Prescription rules:

- Lifecycle: draft → submitted → verified → (partially /
  fully dispensed) / rejected / cancelled. Verification rejects
  past-validity prescriptions. `valid_until` defaults to
  prescription date + `pharmacy.prescription_validity_days`
  (default 30). Expiry warning window:
  `pharmacy.expiry_warning_days` (default 90).
- Create keys are `patient_name`, `prescriber_name`, and item
  `quantity_prescribed` (not `customer_name`/`quantity`).
  Attachments: ≤ 5 MiB, extensions `pdf/jpg/jpeg/png` only,
  private disk `pharmacy-prescriptions/{tenant}/{id}/`, filename
  sanitised. **Uploading a file is never legal validation.**
- The checkout gate (`assertPrescriptionLinks()`, §25) is
  authoritative only when a prescription record is linked;
  otherwise only the tenant-setting `prescription_ref` string
  rule applies. Dispensing row-locks prescription items and
  enforces `remaining() ≥ base_quantity` — the Phase 10
  concurrency race proves two simultaneous dispensings of the
  final permitted quantity cannot over-dispense.
- `dispense()` builds sale lines (variant 0, product base unit)
  and calls `SaleService::checkout()` with the same idempotency
  key, so stock, FEFO, and accounting all run through the one
  checkout path. Dispensing records split by the batches the
  ledger actually deducted (FEFO splits preserved).
  `quantity_dispensed` increments; returns decrement it via
  `releaseReturnedDispensing()` (capped at dispensed).
- Refills are recorded as quantities only (`refills_allowed` /
  `refills_used`); **no separate refill-authorisation workflow
  exists**.
- Recalls: draft → submitted → approved → active → completed
  (or cancelled before activation). Activation is idempotent and
  row-locked; it sets **every matching batch across all
  branches/warehouses** to RECALLED and snapshots per-batch stock
  plus affected sale/purchase ids. Batches are never deleted.
  **No customer is contacted automatically** — affected sales
  are listed for manual follow-up. Recall document upload
  (`uploadRecallDocument`) has **no observed size/type guard**
  (unlike prescription attachments) — verify before documenting
  one, and consider adding the guard (see §38).
- Reports (branch-scoped, `pharmacy.reports`): batch stock,
  expiry, blocked stock, medicine sales, generic sales,
  dispensing, partial prescriptions, supplier medicine
  purchases, quarantine audit. CSV export via
  `PharmacyExportController` for `batch-stock`, `expiry`,
  `medicine-sales`, `dispensing` (other values 404).
- No regulatory, licensing, or messaging compliance is claimed.
  Prescription records are operational records, not legal
  validation. Never generate medical advice, diagnoses, or dosage
  recommendations — the system is not a prescribing engine.

## 30. Manufacturing architecture, BOM, WIP, costing and quality

Services: `ManufacturingService` (1141 lines), `QualityService`,
`ManufacturingReportService`. UI: `ManufacturingDashboard`,
`BomManager`, `PlanManager`, `OrderManager`, `QualityManager`,
`ManufacturingReportsManager`. Entitlement key: `production`.

```mermaid
flowchart TD
    BOM["createBom() → transitionBom()<br/>draft → pending → approved → active"] --> Plan["createPlan() → transitionPlan()"]
    Plan --> Release["releasePlan() / createOrder()<br/>BOM SNAPSHOT stored on order"]
    Release --> Issue["issueMaterial()<br/>stockOut(production_out, FEFO, never negative)"]
    Issue --> WIP["postMaterialConsumption()<br/>Dr WIP / Cr Inventory"]
    Issue --> Cost["recordCost()<br/>labour/packaging/overhead; estimates never post"]
    Cost --> Complete["completeProduction()<br/>unit cost = remaining WIP / output"]
    Complete --> FG["stockIn(production_in)<br/>postFinishedGoods(): Dr Inventory / Cr WIP"]
    Complete --> Scrap["ScrapRecord + postScrap()<br/>Dr Scrap Loss / Cr WIP"]
    Complete --> QC["QualityService::recordInspection()<br/>batch hold / release"]
    QC --> Rework["completeRework()<br/>postReworkRecovery(): Dr Inventory / Cr Scrap Loss"]
    Complete --> Correct["correctCompletion()<br/>journal reversal + ledger removal; history kept"]
```

Rules a maintainer must preserve:

- Product classification (`TYPES`): `raw_material`,
  `component`, `semi_finished`, `finished_product`,
  `packaging`, `consumable`, `by_product`. By-product has no
  dedicated receipt/cost workflow.
- BOMs are versioned and circular-checked (`assertNoCycle`).
  Activation archives other ACTIVE BOMs for the product.
  `copyBomAsNewVersion()` copies lines to a new draft with
  version = max + 1. **Released orders never read later BOM
  edits** — they use `bom_snapshot` (id/reference/version/
  production quantity/lines with wastage % and substitutes).
- Plans **never reserve or consume stock**. `releasePlan()`
  creates a released order with a snapshot. MRP
  (`materialRequirements()`) is read-only: exploded requirements
  vs on-hand/reserved, per-row `required/on_hand/reserved/
  available/shortage/suggested_purchase/unit_cost`. It never
  auto-creates purchase orders. `explodeBom()` scales the
  snapshot, applies wastage %, converts units, and recursively
  explodes `semi_finished` subassemblies with an active BOM
  (max depth 10, circular detection).
- Orders: draft → approved → released → in_progress →
  partially_completed → completed (or cancelled). Cancellation
  is refused while net issued materials ≠ 0 ("return all issued
  materials first"), otherwise WIP would strand.
- Issues (`issueMaterial()`): open orders only (or orders with
  an active rework). Each line's product must be in the snapshot
  or be a declared substitute (charged against the original's
  requirement); quantity ≤ remaining requirement
  (`remainingRequired()`); explicit batches must be usable;
  `stockOut(PRODUCTION_OUT, allow_negative_stock=false)` —
  FEFO/batch/serial rules unbypassable. Idempotency: pre- and
  in-transaction replay checks on `{key}:line:{i}` after the
  order row lock (Phase 10 defect C2). Each issue creates a
  MATERIAL `ProductionCost` from ledger totals and posts
  `postMaterialConsumption()`.
- Returns (`returnMaterial()`): quantity ≤ net issued;
  `stockIn(PRODUCTION_RETURN)` at **current average cost**
  (not original issue cost — residual WIP can remain if the
  average moved); posts `postMaterialReturn()`.
- Costing (the Phase 9 accounting review's verified policy —
  document it exactly, do not paraphrase loosely):
  `remainingWipCost() = (consumedMaterialCost +
  actualOtherCosts) − allocatedCost`, where material cost comes
  from ledger movement totals, other costs are non-estimate
  non-material `ProductionCost`s, and allocated cost is
  uncorrected non-recovery completions + completion-linked
  scrap. Unit cost = remaining WIP / (good + rejected +
  damaged); FG value = unit × good; scrap value = unit ×
  (rejected + damaged); the final completion absorbs rounding/
  leftover WIP. Labour enters the single remaining-WIP pool and
  spreads pro-rata over output units; it is not allocated as a
  separate line per completion. Costs recorded after a partial
  completion enter the live pool and are absorbed by the next
  completion; costs after the **final** completion post to WIP
  and remain visible in `remainingWipCost()` until a correction
  reopens the order. Estimates never post. `postProductionCost()`
  posts only source-backed actuals (payroll labour → Salaries
  Payable; cash/bank → that account's GL account); **sourceless
  actual costs can enter allocation without a corresponding WIP
  debit** — a documented sharp edge; do not overstate GL
  reconciliation for that case. `plannedCost()` /
  `variance()` are estimates/comparisons only (planned vs actual
  total/unit, material usage variance).
- Completions (`completeProduction()`): good + rejected +
  damaged > 0; good quantity cannot exceed planned. Good qty →
  `stockIn(PRODUCTION_IN)` in a QC-quarantined batch unless QC
  passed (default batch number `FG-{orderRef}-{completionId}`
  for batch-tracked FG). Rejected/damaged with scrap value > 0
  → `ScrapRecord` + `postScrap()`; **a zero-value rejection
  creates no scrap record**, so its rework recovery is valued at
  zero. Order references use prefix `PO` — the same string as
  purchase-order references, on a different model/table. Do not
  confuse them in support queries.
- Corrections (`correctCompletion()`): one-time; reverses the FG
  journal (requires `accounting.reverse`), removes good qty via
  `stockOut(PRODUCTION_OUT, allow_blocked_batch=true)` so a
  quarantined batch can be removed, reduces `produced_quantity`,
  order → partially completed, marks `is_corrected`. History is
  never deleted; materials stay consumed.
- Quality: templates + checkpoints (`QualityTemplate`,
  `QualityCheckpoint`); inspections with per-checkpoint
  `InspectionResult`s; PASSED with a failed required checkpoint
  is rejected. `applyBatchHold()`: pass releases a quarantined
  FG batch; fail/conditional/rework quarantines an active one.
  Non-batch-tracked FG cannot be batch-held. QC attachment
  columns exist without a full upload/access workflow.
- Rework: `createReworkOrder()` caps quantity at the completion's
  rejected quantity minus cumulative non-cancelled rework orders.
  `completeRework()` re-checks the cumulative cap
  authoritatively, creates an `is_recovery` completion at scrap
  unit value (0 if no scrap record), `stockIn(PRODUCTION_IN)` in
  a QUARANTINED batch, posts `postReworkRecovery()` (Dr
  Inventory / Cr Scrap Loss — **not** through WIP again, so no
  duplicate value and no artificial income), and updates order
  produced quantity/status. Materials issued during active
  rework enter WIP and are absorbed only by a later ordinary
  completion. Rework recoveries are excluded from WIP allocation
  via `is_recovery` (Phase 9 review fix). Standalone warehouse
  scrap (never in WIP) posts via `postInventoryScrap()` (Dr
  Scrap / Cr Inventory) — the two scrap paths share the key
  `production-scrap:{id}` and the caller chooses by whether
  `production_completion_id` is set.
- Permissions: `manufacturing.view/manage/bom.manage/plan.manage/
  order.manage/material.issue/production.execute/quality.manage/
  cost.view/reports`. The OrderManager UI does not expose issue
  batch selection or cost source/employee/cash-bank account;
  the QualityManager UI does not render per-checkpoint result
  inputs — known UI gaps, not service gaps.
- No scheduling/capacity/machine management, no MES integration,
  no automatic overhead absorption engine. Labour amounts are
  recorded without automatic payroll-run linkage.

## 31. Audit logging and private file storage

Audit: `AuditService::log($action, $tenantId, $user, $auditableType,
$auditableId, $before, $after, $request)` — static, the only
writer of `audit_logs`. `actor_type` is `platform_admin` when the
user is a platform admin, else `user`. IP/user-agent come from the
optional request. Audit rows record actions such as tenant
registration, entitlement grants, accounting initialisation,
journal posting context, setting changes, and entity lifecycle
events. **Never log passwords, tokens, or unnecessary sensitive
data.** Audit logs have no retention/pruning job today — consider
one before long-term production use (see §40).

Private files: the `local` disk root is `storage/app/private`.
Everything sensitive is stored there and served only through
controllers that check tenant ownership, permissions, and branch
access, with sanitised download filenames (Phase 10: quotes,
CR/LF, and path separators stripped; `Content-Disposition:
attachment`; prescription downloads served as
`application/octet-stream`):

| Content | Storage path pattern | Served by | Guards |
|---|---|---|---|
| Product images | private disk, via `ProductService::storeImage()` | `ProductImageController` | Tenant/product ownership check; image validation max 2048 KB |
| Prescription attachments | `pharmacy-prescriptions/{tenant}/{id}/` | `PharmacyAccessController` | ≤ 5 MiB; `pdf/jpg/jpeg/png` only; `pharmacy.prescriptions.view` + branch access |
| Recall documents | `pharmacy-recalls/{tenant}/{id}/` | `PharmacyAccessController` | No size/type guard observed — see §29 |
| HR documents | `hr-documents/{tenant}/{employee}/` | `HrAccessController` | ≤ 5 MiB; no type allowlist; self-download allowed, others need `hr.view` + branch access |
| Expense attachments | private disk | `AccountingExportController` | ≤ 5 MiB (size guard in `ExpenseService`); no type allowlist observed |
| Tenant logos | private disk | `TenantSettingsController@logo` (`app.logo`) | Tenant-scoped |

The `public` disk (`storage/app/public`) exists in config but
private content must never be placed there. There is no
guessable-URL access to private files: if a file is reachable
without a controller check, that is a defect.

## 32. Reports and exports

All reports are tenant-scoped, branch-scoped for staff, and
entitlement-gated. All exports are **CSV** (native `php://temp`
via each service's `toCsv()` — no library). There is no PDF or
Excel export in the codebase, despite seeded feature keys
`reports.export_pdf` / `reports.export_excel` (§18).

| Report family | Service / UI | Contents |
|---|---|---|
| Sales reports | `ReportService` / `ReportsManager` (`/app/reports`) | Daily/monthly, by product/category/customer/cashier/branch, payment methods, discounts & tax, returns & refunds, gross profit, outstanding dues. Revenue vs gross profit only |
| Financial reports | `FinancialReportService` / `FinancialReportsManager` (`/app/accounting/reports`) + CSV via `AccountingExportController` (`?report=trial_balance\|profit_loss\|balance_sheet\|ar_aging\|ap_aging`) | Trial balance, account ledger, P&L, balance sheet, cash flow (direct method), AR/AP aging with GL difference, customer/supplier statements, supplier reconciliation, cash/bank books, journal register, branch report |
| Receivables / payables | `ReceivablesManager`, `PayablesManager` | AR/AP operational views reconciled to GL (§27) |
| Pharmacy reports | `PharmacyService` / `PharmacyReportsManager` + `PharmacyExportController` (`batch-stock`, `expiry`, `medicine-sales`, `dispensing`) | Batch stock, expiry, blocked stock, medicine/generic sales, dispensing, partial prescriptions, supplier purchases, quarantine audit |
| Manufacturing reports | `ManufacturingReportService` / `ManufacturingReportsManager` + `ManufacturingExportController` (`orders`, `consumption`, `production`, `cost`, `qc`, `shortage`) | BOM, plan, order, consumption, shortage, production, cost/variance, wastage, QC, rework, branch reports |
| Product export | `ProductImportExportService` / `ProductExportController` | Tenant-scoped product CSV |
| Dashboard KPIs | `TenantDashboardController` | Today's/month's sales, customer dues, counts; recent sales. Real DB values only — never hardcoded demo figures |

When adding a report, follow §35. When a report shows a GL
difference (aging vs GL balance, supplier reconciliation), that
difference is **information**, not an error to silently fix —
surface it and investigate the source postings.

## 33. How to add a new module

A module is catalogue data + entitlement key + routes + UI. Work
in this order, and do not skip the entitlement step:

1. **Catalogue.** Add the module row in `PlatformSeeder`
   (`key`, `name`, `description`, `icon`, `route_name`,
   `sort_order`) and attach it to the intended plans via
   `plan_modules` sync data. Add any feature rows the module
   needs in `feature_registries` and attach via `plan_features`.
   Re-run the seeder (`php artisan db:seed`) — it is idempotent.
   Existing tenants do **not** automatically gain a new module:
   plan entitlements sync on subscription events; for existing
   tenants, re-sync with `EntitlementService::syncPlanEntitlements()`
   or grant manually (Super Admin) after founder approval.
2. **Permissions.** Add permission rows (§34) and decide which
   service gates use them. Never gate a module on a plan slug.
3. **Database.** Add a migration for new tables/columns (§36).
   Every tenant-owned table gets `tenant_id` + `BelongsToTenant`
   on its model.
4. **Service.** Create `app/Services/<Name>Service.php` following
   the existing pattern: constructor-injected `EntitlementService`
   (plus `InventoryService` / `AccountingPostingService` /
   `JournalService` as needed), a `require<Module>()` gate method,
   a `requirePermission()` helper, transactional public methods
   with row locks and idempotency keys where the operation can be
   retried or raced, and audit logging for sensitive changes.
   If the module moves stock, go through `InventoryService` —
   never write `stock_movements` directly. If it moves money,
   post through `AccountingPostingService`/`JournalService::postOnce()`
   — never write `journal_entries` directly.
5. **Routes.** Add a group in `routes/web.php` inside the tenant
   group with `entitled:module,<key>` middleware (comma syntax),
   a `GET` closure returning a Blade view, following the existing
   pattern. Keep the name prefix `app.` and the URI prefix `/app`.
6. **Livewire + view.** Create `app/Livewire/Tenant/<Name>.php`
   and `resources/views/livewire/tenant/<name>.blade.php`, plus a
   thin page view in `resources/views/app/<name>.blade.php` that
   extends `layouts.app` with a title and mounts the component.
   Follow the card/button/input classes in §21.
7. **Sidebar.** Add the conditional block in
   `resources/views/layouts/app.blade.php` gated on the same
   entitlement key as the routes. Keep keys identical in both
   places — there is no central nav definition.
8. **Reports/exports.** If the module reports, add service report
   methods + CSV export following §35, or reuse the module's
   report manager.
9. **Tests.** Add feature tests: happy path, entitlement-off
   (403 + service rejection), cross-tenant isolation, branch
   restriction, idempotent replay, and failure recovery. Run the
   full suite (§37). **Never weaken an existing test to make a
   new module pass.**
10. **Documentation.** Update this handbook, the user manual,
    `docs/ARCHITECTURE.md`, and `docs/ER_DIAGRAM.md` in the same
    change. Commit code and docs separately, as in prior phases.

## 34. How to add a new permission

1. Add the key to `PlatformSeeder`'s permission list
   (`key`, `name`, `module_key`, `description`). Permission keys
   are the contract: use the module prefix
   (`<module>.<action>`, e.g. `manufacturing.cost.view`).
2. Decide the default holders: tenant owners pass every check
   automatically; managers/staff need the permission attached to
   a role. No permission is automatically granted to existing
   roles — assign it deliberately (role management UI / seeder
   for system roles) and record the decision.
3. Enforce it in the service with the existing pattern
   (`requirePermission()` = manager or `hasPermission($key)`),
   **and** in the Livewire component where the action is exposed.
   Route middleware alone is not permission enforcement (§17).
4. Add tests: a user with the permission succeeds; a user
   without it gets `AuthorizationException`/403; a user from
   another tenant gets nothing even with the same role name.
5. Document it in §17's table and in the user manual's roles
   chapter. Never invent a permission key in a view or service
   without seeding it — an unseeded key can never be granted.

## 35. How to add a new report

1. Put the query/aggregation in a service (`ReportService`,
   `FinancialReportService`, `PharmacyService`,
   `ManufacturingReportService`, or the new module's service).
   Reports read posted/ledger data; they never write operational
   records. Branch-scope staff queries with
   `accessibleBranchIds()`; owners/admins see all branches.
2. Return a plain array with a stable shape (`rows`, `totals`,
   filters echoed back, `as_of` where relevant). Follow the
   existing shapes (e.g. aging returns `rows, totals, gl_balance,
   difference, as_of`).
3. Add a Livewire manager or extend the existing one, and a page
   route under the module's entitlement group.
4. For CSV export: reuse the service's `toCsv($headers, $rows)`
   pattern and an export controller (or extend an existing one),
   with the same entitlement middleware and tenant/branch checks
   as the screen. Sanitize nothing by hand — CSV values come
   from the same arrays as the screen. Download filenames must
   go through the sanitisation used by the existing export
   controllers (strip quotes, CR/LF, separators).
5. If the report reconciles to the GL, include the GL balance and
   the difference explicitly. A non-zero difference is a finding
   to investigate, not a rounding error to hide.
6. Test with: empty tenant, branch-restricted staff, a second
   tenant's data present, and (for financial reports) posted vs
   draft journals. Measure with realistic volume before claiming
   the report is fast (§37 performance notes).

## 36. How to safely change database schemas

1. **New migration, always.** Never edit a migration that has run
   anywhere shared. Name it with the next timestamp in the
   project's `2026_12_09_XXXXXX_` style and a descriptive suffix.
   Keep `up()` and `down()` symmetrical and MySQL-safe.
2. **MySQL rules learned in Phase 10:**
   - Index/constraint names ≤ 64 characters — name long ones
     explicitly.
   - `nullOnDelete()` columns must be `nullable()`.
   - `down()` drops foreign keys before the indexes/columns they
     depend on.
   - Test `migrate`, `migrate:rollback --step=1`, and
     `migrate:fresh --seed` on **MySQL**, not only SQLite.
     SQLite masks duplicate-date, FK-order, and identifier
     problems that MySQL rejects.
3. **Backfill safely.** For a new non-nullable column on a
   populated table: add nullable → backfill in a command or
   migration with batches → alter to non-nullable in a second
   migration. For a new required relationship, seed the default
   rows first (the `ensureDefaults()` pattern in
   `AccountingService` is the model: idempotent, creates only
   missing rows, never overwrites).
4. **Tenant/branch columns.** New tenant-owned tables get
   `tenant_id` (cascade) and the `BelongsToTenant` trait.
   Branch/warehouse columns get `branch_id`/`warehouse_id`
   where the record is branch-scoped, plus `BranchAccess`
   enforcement in the service.
5. **Money/quantity types.** Money `decimal(15,2)`;
   quantities/costs `decimal(15,4)`. Do not use `float`/`double`
   for money. JSON columns for snapshots/attributes only — never
   for query-critical filters without an index strategy.
6. **Zero-downtime caution.** This codebase has no
   expand/contract migration discipline and no production deploy
   history yet. Until a staging proof exists, treat every
   migration as requiring a maintenance window, a pre-deploy
   backup, and a verified restore (§39). Never run
   `migrate:fresh` outside dev/test.
7. **Update the docs in the same change:** `docs/ER_DIAGRAM.md`,
   the §19 table in this handbook, and the migration list in
   `docs/MYSQL8_VERIFICATION.md` if the change affects the
   verified schema count (113 tables / 19 migrations at Phase 10).

## 37. Testing strategy and running tests

### What the suite is

- **Default suite (SQLite in-memory):** `phpunit.xml` sets
  `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`,
  `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`,
  `MAIL_MAILER=array`, `SESSION_DRIVER=array`. Run it with:

  ```bash
  php artisan test
  # or: composer test   (config:clear + artisan test)
  # single file: php artisan test --filter=AccountingReviewTest
  ```

- **MySQL suite (Phase 10 verified):** override the connection
  with shell environment variables (the XML defaults lose to
  real env vars). Example pattern used in Phase 10 verification:

  ```bash
  DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3307 \
    DB_DATABASE=bikrify_test DB_USERNAME=<verify-user> DB_PASSWORD=<secret> \
    php artisan test
  ```

  Result at Phase 10: **292 passed, 13 skipped, 1297
  assertions, ~787s** on sandbox hardware. The 13 skipped are
  the concurrency tests (below). Never present SQLite results
  as MySQL proof.
- **Concurrency suite:** `tests/Feature/ConcurrencyTest.php` +
  `tests/Concurrency/worker.php`. Runs **only** when
  `CONCURRENCY_MYSQL=1` and the connection is MySQL; otherwise
  the tests skip. The parent spawns two separate OS worker
  processes behind a file barrier; each bootstraps Laravel,
  purges the connection, sets tenant/auth, and executes one
  contended operation. The full command pattern is in the test
  file header. Result at Phase 10: **13 races passed, 82
  assertions** (last-stock sales, batch allocation, transfers,
  receiving, duplicate journals/payments, payroll approve/pay,
  prescription final quantity, production completion/issue,
  rework). When adding a contested operation, add a race here —
  unit tests cannot prove the absence of a race.
- **Other targeted suites:** `SecurityHardeningTest` (headers,
  filename sanitisation, upload guards), `PasswordResetTest`,
  `SaasLifecycleVerificationTest`, `IntegrityCheckCommand`
  coverage via `bikrify:integrity-check` runs (not a PHPUnit
  suite — see §39).

### How tests are written

- Pattern: `RefreshDatabase` + `seed(PlatformSeeder::class)`;
  `setupTenant()` via `TenantService::registerTenant()`; verify
  the owner email; use the first branch/warehouse. Staff users
  via `User::create` with `role = staff` + `UserBranchAssignment`.
  Roles: create a `Role` with tenant/name/slug, attach to the
  user, attach `Permission` rows by key.
- Decimal assertions are often strings/floats depending on the
  service — assert with the same comparison the existing tests
  use for that service (bcmath strings for journals).
- `TenantContext::forget()` between users/tenants; fresh
  `User::findOrFail()` after suspension/reactivation changes.
- Entitlement-off tests update `TenantEntitlement.enabled = false`
  and expect 403 / service rejection.
- **Never weaken or delete an existing test to make new code
  pass.** If a new behaviour contradicts an old test, the old
  test is evidence — investigate, fix the code, and only change
  the test when the requirement itself changed, with the reason
  recorded in the commit and the handover.

### What to test for every change

Happy path; validation failures; entitlement off; wrong tenant;
wrong branch; permission missing; idempotent replay (same key
twice); concurrent duplicate (for contested operations); failure
recovery (exception mid-transaction leaves no partial state);
accounting entries where money moves; stock integrity where stock
moves. For UI changes, add a Livewire test (`Livewire::test`)
with `actingAs`.

### Performance checks

The Phase 10 probe (`/tmp/perf_probe.php`, not committed) bulk-
inserted 10,000 products / 50,000 movements in a rolled-back
transaction and timed list/search/valuation/report/export
operations. Keep probes out of the repo unless the founder asks
for a committed benchmark. The lessons stand: aggregate in SQL
(`valuation()` fix), paginate listings, watch N+1 in Livewire
managers, and never claim scalability beyond measured data.

## 38. Debugging and common development problems

| Symptom | Likely cause | Fix / check |
|---|---|---|
| `403` on a page you just added | `entitled:module,X` uses colon syntax, or the module key differs from the route key (`production` vs `manufacturing`) | Use `entitled:module,production`; check `PlatformSeeder` keys |
| Data from another tenant appears in a test | Stale `TenantContext` between simulated requests | `TenantContext::forget()` between users/tenants; re-fetch the user |
| `Branch not found` for a branch that exists | Branch belongs to another tenant, or the user has no branch assignment | `BranchAccess` intentionally hides the distinction — check assignments and tenancy, not the error text |
| Migration fails on MySQL but passes SQLite | Identifier > 64 chars; `nullOnDelete()` on non-nullable; FK drop order in `down()` | §36 rules; run `migrate:fresh` on MySQL |
| Fiscal-year test passes on SQLite, fails on MySQL | Date `=` vs `whereDate` on DATE columns; period-lock ordering | Use `whereDate()` for date lookups; unlock before reversing closing journals |
| Duplicate journal/payment on retry | Idempotency check outside the transaction, or wrong key suffix (sale payments use `{key}:pay:0`) | Move the re-check inside the transaction after the row lock; verify the stored key format |
| Deadlock (MySQL 1213) on concurrent writes | Competing inserts without retry | 3-attempt transaction + unique-violation → replay lookup (the established pattern) |
| Queue worker silently does nothing | `CACHE_STORE=database` with a missing `cache` table | Run migrations before starting workers; check worker logs |
| Prescription gate never fires | `SaleService` constructed without `PharmacyService`, or sale has no linked `prescription_id` | Constructor dependency is required; link the prescription — the string-ref rule alone is not the gate |
| Valuation/report very slow | PHP hydration + grouping of full tables | Aggregate in SQL; paginate; check indexes with `EXPLAIN` |
| `APP_NAME` shows "Laravel" | `.env.example` sets `APP_NAME=Laravel` | Set `APP_NAME="Bikrify ERP"` in `.env` |
| Mail never arrives | `MAIL_MAILER=log` default | Configure SMTP; check `laravel.log` for the rendered message |
| Sidebar shows module names but all link to Dashboard | The dynamic `$modules` loop in `layouts/app.blade.php` | Observed behaviour, preserved as-is; real navigation is the conditional blocks below it. Do not "fix" without founder approval — it may be intentional |
| `PlanManager` / `PosSettings` seem unreachable | They are: no route mounts `PlanManager`; `PosSettings` is embedded in the POS terminal only | Do not document them as pages |
| `Class not found` after adding a file | PSR-4 / autoload | `composer dump-autoload`; check namespace matches `App\` → `app/` |
| Livewire component not updating | Missing `wire:key`, stale `TenantContext`, or validation exception swallowed | Check `storage/logs/laravel.log`; add `Livewire::test` coverage |
| Recall document upload accepts anything | `uploadRecallDocument()` has no observed size/type guard | Add the same guard as prescription attachments (≤ 5 MiB, allowlist) and test it — do not assume it exists |
| `expose_php` / missing CSP in responses | Built-in server exposes `X-Powered-By`; no CSP header is set | Production PHP-FPM: `expose_php=Off`. CSP is open item O1 — a founder decision, not a silent addition |

General debugging: `php artisan tinker` for model/service
inspection, `storage/logs/laravel.log` + `php artisan pail` for
runtime errors, `DB::listen` / query log for N+1, `EXPLAIN` for
slow queries, `bikrify:integrity-check` for data reconciliation.
Never debug with production data, never dump secrets into logs,
and never edit the database directly to "fix" an operational
mistake — use the application's correction flows (reversals,
returns, supplementary runs, corrected completions).

## 39. Backup, restore and maintenance procedures

Scripts: `scripts/backup.sh`, `scripts/restore.sh` (operator-run,
Bash; syntax-checked in Phase 10). Both take all secrets from
environment variables — never hardcode them, never commit them.

```bash
# Backup (operator shell; values from the server secret store)
DB_HOST=127.0.0.1 DB_PORT=3306 DB_NAME=bikrify DB_USER=<backup-user> \
  DB_PASS=<secret> BACKUP_DIR=/var/backups/bikrify \
  BACKUP_PASSPHRASE=<secret> STORAGE_DIR=/path/to/storage/app/private \
  bash scripts/backup.sh
```

What `backup.sh` does: `mysqldump --single-transaction
--routines --triggers --set-gtid-purged=OFF --no-tablespaces`,
tars the private storage directory, encrypts both with
AES-256-CBC (salt, PBKDF2), deletes plaintext, writes SHA256SUMS.
What `restore.sh` does: verifies checksums, decrypts, drops and
recreates **only the designated restore database**, restores
into it and a separate storage directory, and never touches the
source database. The operator must still supply the correct
restore target — the script cannot protect against a wrong
target name.

Verified in Phase 10 (sandbox): encrypted backup restored to
`bikrify_restore` — 113/113 tables, 0 row-count mismatches,
integrity check 14/14, `migrate:status` 19 Ran, source untouched.
Full procedure, retention targets (daily, 30 days), and the
not-verified list (off-server transfer, automated retention,
RPO/RTO under load, production secret management) are in
`docs/BACKUP_RESTORE.md`.

Routine maintenance:

```bash
php artisan bikrify:integrity-check          # read-only; exit 1 on failure
php artisan bikrify:integrity-check --json   # machine-readable output
php artisan queue:failed                    # review failed jobs daily
php artisan schedule:list                    # confirm the daily subscription job
php artisan migrate:status                   # 19 Ran after every deploy
```

Deploy procedure, nginx/PHP-FPM samples, HTTPS/HSTS notes,
storage permissions, and rollback steps: `docs/DEPLOYMENT.md`.
Pre-launch gates: `docs/RELEASE_CHECKLIST.md`. **Never run
`migrate:fresh`, never overwrite the source database on restore,
never deploy without a verified backup.**

## 40. Known limitations and future development considerations

This chapter is the honest backlog. Nothing here is promised to
customers. Items marked *(founder decision)* need Tewej's
approval before work starts.

**Product / commercial**

- No payment gateway; manual subscription payments only. Never
  claim gateway operation until configured and tested.
- No NBR/Mushak/VAT, pharmacy-regulatory, or statutory payroll
  compliance is claimed. Tax rates and HR/pharmacy rules are
  configuration only; professional validation is required before
  any compliance statement.
- Seeded package prices/limits are unconfirmed editable defaults.
- No Super Admin account exists until the founder creates one.
- Mail is unconfigured (`MAIL_MAILER=log`); invitation,
  verification, and password-reset delivery are unverified.
- Bangla UI: locale is `en`; Bangla content handling is
  untested with fixtures. No translation system exists yet.
- Public site must never invent testimonials, customer logos,
  certifications, or statistics.

**Architecture / scale**

- No API layer; no read replicas; no Group Replication testing.
- Performance measured only at 10k products / 50k movements on
  sandbox hardware. Larger targets (100k products, 500k
  movements, 100k sales) untested. `lowStock()` still filters in
  PHP. Contention tested with 2 actors only; no load/stress
  throughput testing.
- Scheduler execution over time, worker systemd restart/timeout
  behaviour, monitoring/alerts: not verified. CSP header: not
  implemented *(founder decision O1)*. Registration throttle:
  absent *(O3)*. Dependency scan (`composer audit`): not run on
  a production host *(O7)*. `expose_php=Off`: production PHP-FPM
  setting, unverified *(O2)*.
- Audit logs have no retention/pruning job. Posted-entry
  immutability is service-layer only (no DB triggers).

**Functional gaps (verified in code, not roadmap promises)**

- Purchase approvals: seeded, unenforced. Purchase orders are
  single-location. No landed-cost allocation. No supplier advance
  payment workflow beyond the `advance` method. No statement
  export for suppliers.
- Sales: no receipt-printer hardware integration (keyboard-wedge
  barcode only); exchange excess credit forfeited for walk-in
  sales; cancelling a paid sale does not auto-refund (credit
  becomes a customer advance); barcode scanning is wedge-only.
- Inventory: counts do not freeze the location; `lowStock()`
  unmeasured at scale; no Excel import/export (CSV only).
- Accounting: opening-balance dates use party `created_at`
  (locked/missing past periods can block posting); negative
  opening balances not specially handled; opening-delta
  idempotency key can collide on repeated edit cycles; expense
  supplier/cash-bank tenant validation incomplete; cash/bank
  generic transaction party/branch validation incomplete;
  dashboard/receivables/payables paths call report services
  requiring `accounting.reports` — verify graceful behaviour for
  restricted staff. Recurring expenses are configuration only,
  never auto-generated. Reversal of a reversal is permitted.
- HR: manual attendance only; no shift rostering beyond
  configured shift start/working days; leave is calendar-year
  with no carry-forward; leave `total_days` counts inclusive
  calendar days while payroll counts working days; payroll daily
  rate = gross / working days; deductions capped at gross;
  configured deductions reduce salary expense; payslips are HTML
  only (no PDF); existing-tenant salary account backfill relies
  on `bikrify:init-accounting`.
- Pharmacy: prescription gate authoritative only when a
  prescription record is linked; refills have no separate
  authorisation workflow; expiry notifications are settings/
  reports/dashboard counts only (no scheduled messaging); recall
  customer list is sale IDs for manual follow-up; recall/expired
  supplier returns reuse the purchase return flow; branch-wise
  pharmacy report is a branch filter/scope; MedicineManager
  load-product interaction and shared quarantine-reason input
  are clunky (UI).
- Manufacturing: no scheduling/capacity/machine management; no
  MES integration; overhead is explicit charges/estimates only;
  labour has no automatic payroll-run linkage; batch QC hold
  requires batch-tracked FG; by-product has no dedicated
  receipt/cost workflow; QC attachments lack a full upload/access
  workflow; OrderManager lacks issue batch selection and cost
  source fields; QualityManager lacks per-checkpoint result
  inputs; materials issued during active rework strand in WIP
  until a later ordinary completion; zero-value rejections
  create no scrap record; material returns use current average
  cost; sourceless actual costs can enter allocation without a
  WIP debit; produced quantity can exceed planned via recovery.
- Security review items O1–O7: see `docs/SECURITY_AUDIT.md`.
  This handbook is not a security clearance and the codebase has
  not had an external penetration test.

**When in doubt:** read the code, check the phase verification
report for the module, run the tests on MySQL, and ask the
founder before changing a foundational choice (framework
version, tenancy model, ledger design, accounting rules) or
claiming a new capability.

---

## Appendix A — Command reference

```bash
# Development
composer install | composer dev | composer test | composer setup
npm install | npm run dev | npm run build
php artisan serve | php artisan tinker | php artisan pail
php artisan route:list --name=app | php artisan schedule:list | php artisan config:clear

# Database
php artisan migrate --force | php artisan migrate:status | php artisan migrate:rollback --step=1
php artisan db:seed | php artisan migrate --seed
php artisan migrate:fresh --seed        # dev/test ONLY

# Bikrify commands
php artisan bikrify:create-super-admin --email=<email>
php artisan bikrify:init-accounting --tenant=<id> | --all
php artisan bikrify:integrity-check [--tenant=<id>] [--json]

# Queues
php artisan queue:work [--once] | php artisan queue:failed | php artisan queue:retry all
```

## Appendix B — Verification status at handover (Phase 10)

Full evidence: `docs/PRODUCTION_READINESS.md`,
`docs/MYSQL8_VERIFICATION.md`, `docs/CONCURRENCY_TESTING.md`,
`docs/SECURITY_AUDIT.md`, `docs/BACKUP_RESTORE.md`.

- MySQL 8.0.46: fresh migration/rollback/reapply/seed verified;
  113 tables; full suite 292 passed / 13 skipped / 1297 assertions.
- Concurrency: 13 two-process races passed (82 assertions); 6
  High defects fixed.
- Integrity: 14/14 checks on populated + restored databases.
- Queues (database + Redis), scheduler registration, security
  headers/sanitisation/upload guards, password reset: verified.
- Backup + genuine restore to a separate database: verified.
- NOT VERIFIED: production readiness, staging proof, mail
  delivery, off-server backup, monitoring, CSP, registration
  throttle, `composer audit`, Bangla fixtures, larger scale.

## Appendix C — Source files this handbook relies on

`composer.json`, `package.json`, `vite.config.js`, `.env.example`,
`phpunit.xml`, `bootstrap/app.php`, `routes/web.php`,
`routes/console.php`, `config/{app,database,queue,cache,session,
filesystems,mail,auth}.php`, `app/Support/Tenancy/*`,
`app/Services/*.php` (31 files), `app/Http/Middleware/*`,
`app/Http/Controllers/*`, `app/Livewire/{Admin,Tenant}/*`,
`app/Models/*.php`, `database/migrations/*` (19 files),
`database/seeders/PlatformSeeder.php`, `app/Console/Commands/*`,
`resources/views/layouts/app.blade.php`,
`resources/views/layouts/admin.blade.php`, `scripts/backup.sh`,
`scripts/restore.sh`, `docs/{ARCHITECTURE,ER_DIAGRAM,ACCOUNTING,
HR_PAYROLL,PHARMACY,MANUFACTURING,PRODUCTION_READINESS,
MYSQL8_VERIFICATION,CONCURRENCY_TESTING,SECURITY_AUDIT,
BACKUP_RESTORE,DEPLOYMENT,RELEASE_CHECKLIST}.md`.
