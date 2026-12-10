# The Argyle Buzz — Membership Platform

A membership-style web application for **The Argyle Buzz**, serving local businesses and community members in Argyle. Local businesses pay a monthly membership fee to access marketing reports, social media promotion schedules, educational resources, event calendars, and premium marketing upsells — all through a secure, self-service portal. Program administrators manage memberships, upload reports, coordinate promotions, fulfill orders, and track program-wide impact through a dedicated admin dashboard.

---

## Table of Contents

- [Overview](#overview)
- [Tech Stack](#tech-stack)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Environment Configuration](#environment-configuration)
- [Running Locally](#running-locally)
- [Building for Production](#building-for-production)
- [Testing](#testing)
- [Roles & Permissions](#roles--permissions)
- [Database & Migrations](#database--migrations)
- [Key Integrations](#key-integrations)
- [Scripts Reference](#scripts-reference)
- [Contributing](#contributing)
- [License](#license)

---

## Overview

The platform serves three audiences:

| Audience | What they do |
|---|---|
| **Public visitors** | Learn about the initiative, view pricing, sign up |
| **Member businesses** | Access reports, schedules, resources, upsells, billing — their own data only |
| **System Administrator** (platform owner) | Manage all businesses, accounts, roles, permissions, and platform settings |

The frontend is split: **public pages are Blade templates**, while **portals (member + admin) are React dashboards** mounted into Blade via Vite. There is no separate SPA or Next.js app.

---

## Tech Stack

### Backend
- **PHP** `^8.5.12`
- **Laravel** `^12.0`
- **Laravel Fortify** `^1.37` — authentication (Magic Link / email-based login)
- **Laravel Sanctum** `^4.3` — API token auth for the React dashboards
- **Spatie Laravel Permission** `^6.25` — application authorization support; access-role presets are managed in the system administration portal
- **Spatie Laravel Activity Log** `^4.12` — audit trail for member activity tracking
- **Barryvdh Laravel DomPDF** `^3.1` — PDF generation for reports
- **Laravel Tinker** `^2.10` — REPL for debugging

### Frontend
- **React** `^19.3.1` + **React DOM** `^19.3.1` — portal dashboards
- **Tailwind CSS** `^4.0.0` — styling (via `@tailwindcss/vite`)
- **Vite** `^7.0.7` — build tool
- **Laravel Vite Plugin** `^2.0.0` — Blade ↔ Vite integration
- **Axios** `^1.11.0` — HTTP client for React → Laravel API calls

### Dev Tooling
- **PHPUnit** `^11.5.50` — backend testing
- **Laravel Pint** `^1.24` — PHP code style
- **Laravel Pail** `^1.2.2` — real-time log viewer
- **Laravel Sail** `^1.41` — Docker dev environment (optional)
- **Laravel Collision** `^8.6` — pretty error reporting
- **Concurrently** `^9.0.1` — run multiple dev processes at once
- **Faker** `^1.23` — test/seed data
- **Mockery** `^1.6` — mocking for tests

### Infrastructure
- **Database:** MySQL / PostgreSQL / SQLite (configurable via `.env`)
- **Cache & Queue:** Database driver by default (configurable)
- **File Storage:** Local disk by default (reports, resources, logos)

---

## Features

### Public Website (Blade)
- Landing page with initiative overview, benefits, and how-it-works
- Pricing page ($200/month membership)
- Sign-up flow: business info → Magic Link auth → Stripe Checkout
- Login via Magic Link (email)

### Member Portal (React)
- **Dashboard** — welcome message, quick stats (next social highlight, last month's reach, upcoming events), shortcuts
- **Reports** — view and download monthly marketing reports (PDFs), archive of past months
- **Schedule** — social media highlight calendar + community event calendar, RSVP
- **Resources** — how-to guides, branding guidelines, marketing tips, educational event schedule
- **Upsells** — browse and purchase premium marketing services (Google Ads, video promos, boosts)
- **Billing** — view billing history, update payment method, cancel membership (via Stripe Customer Portal)
- **Profile** — update business info, logo, contact details, social links

### System Administration Portal (React)
- **Dashboard** — key metrics (active businesses, MRR, upsells sold, engagement), charts, recent activity
- **Businesses** — view/edit all member businesses, upload reports, view orders, manage status
- **Reports** — upload monthly reports per business (single or bulk), draft → publish, version history
- **Events** — create/edit/delete events, view RSVPs, mark attendance
- **Upsells** — manage product catalog (create, edit, deactivate)
- **Orders** — view all upsell purchases, mark fulfilled, filter by status
- **Metrics** — manual entry for sales tax, marketing reach, engagement; export CSV
- **Settings** — admin user management, branding guidelines, resource library
- **Roles** — configurable permission presets for Administrators and Member business access

### Activity & Engagement Tracking
- Automatic member activity logging (logins, report views/downloads, resource views/downloads)
- Event registration and attendance tracking
- Member dashboard shows recent activity and engagement summary (last 30 days)
- System Administrator dashboard shows global activity feed and per-business engagement summaries
- Cross-business data isolation enforced at the query and authorization layer

---

## Requirements

- **PHP** 8.2 or higher
- **Composer** 2.x
- **Node.js** 20.x or higher
- **npm** 10.x or higher
- **Database** — MySQL 8+, PostgreSQL 14+, or SQLite 3
- **Stripe account** — for subscriptions and one-time payments (test mode is fine for dev)

---

## Installation

### 1. Clone the repository

```bash
git clone https://github.com/zZJoennZz/client-dashboard/
cd client-dashboard
```

### 2. Install PHP dependencies

```bash
composer install
```

### 3. Install Node dependencies

```bash
npm install
```

### 4. Set up environment

```bash
cp .env.example .env
php artisan key:generate
```

Then edit `.env` with your database, Stripe, and mail credentials (see [Environment Configuration](#environment-configuration)).

### 5. Run migrations and seeders

```bash
php artisan migrate
php artisan db:seed
```

> The seeder creates one System Administrator account when `SYSTEM_ADMIN_EMAIL` is configured. Change the initial password immediately in non-local environments.

### 6. Build frontend assets

```bash
npm run build
```

### 7. Start the dev server

```bash
composer run dev
```

This runs **four processes concurrently**:
- `php artisan serve` — Laravel dev server (http://localhost:8000)
- `php artisan queue:listen` — queue worker
- `php artisan pail` — real-time log viewer
- `npm run dev` — Vite dev server (hot reload for React + Tailwind)

Open **http://localhost:8000** in your browser.

---

## Environment Configuration

Key variables in `.env`:

```env
# Application
APP_NAME="The Argyle Buzz"
APP_ENV=local
APP_URL=http://localhost:8000

# Database
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=roanoke_growth
DB_USERNAME=root
DB_PASSWORD=

# Authentication (Fortify Magic Link)
MAIL_MAILER=smtp
MAIL_HOST=127.0.0.1
MAIL_PORT=1025
MAIL_FROM_ADDRESS="hello@roanokegrowth.test"
MAIL_FROM_NAME="${APP_NAME}"

# Sanctum (React → API auth)
SANCTUM_STATEFUL_DOMAINS=localhost:8000

# Stripe (memberships + add-ons)
STRIPE_PUBLISHABLE_KEY=pk_test_...
STRIPE_SECRET_KEY=sk_test_...
STRIPE_WEBHOOK_SECRET=whsec_...

# Membership
MEMBERSHIP_PRICE_MONTHLY=200
```

> **Never commit `.env`.** Use `.env.example` as the template. See `.env.example` for the full list.

---

## Running Locally

### Standard (without Docker)

```bash
composer run dev
```

This is the recommended way. It starts the Laravel server, queue worker, log viewer, and Vite dev server in one terminal with color-coded output.

### Useful URLs

| URL | What |
|---|---|
| `http://localhost:8000` | Public site |
| `http://localhost:8000/login` | Member login (Magic Link) |
| `http://localhost:8000/signup` | Member sign-up |
| `http://localhost:8000/dashboard` | Member portal (after login) |
| `http://localhost:8000/system` | System administration portal (after login) |
| `http://localhost:8000/telescope` | (If installed) Debugging |

---

## Building for Production

```bash
# 1. Install production dependencies
composer install --no-dev --optimize-autoloader
npm ci

# 2. Build frontend
npm run build

# 3. Cache Laravel config, routes, views
php artisan config:cache
php artisan route:cache
php artisan view:cache

# 4. Run migrations
php artisan migrate --force
```

> The `composer run setup` script automates steps 1–4 for a fresh environment (see `composer.json`).

---

## Testing

### Run the full test suite

```bash
composer run test
```

This runs `php artisan config:clear` followed by `php artisan test`.

### Run a specific test file

```bash
php artisan test tests/Feature/ActivityTrackingTest.php
```

### Run with coverage

```bash
php artisan test --coverage
```

### Code style (Pint)

```bash
./vendor/bin/pint
```

### What's tested

- Authentication (Magic Link flow, session handling)
- Activity tracking (logins, report views, deduplication)
- Event registration and attendance
- Cross-business data isolation (member A cannot see member B's data)
- System Administrator access and permissions
- Dashboard rendering and empty states
- Existing registration and event workflows

---

## Roles & Permissions

The system has one **System Administrator** account and configurable access-role presets:

### System Administrator

**Can:**
- Manage the platform, Administrator accounts, role presets, and module permissions
- Access the `/system/*` administration portal

The System Administrator can create named permission presets for Administrator backend modules or Member business dashboard modules. Selecting a preset applies its module permissions to an account; those permissions can be adjusted per account, and the selected preset remains attached to it.

### Administrator and Member access

Administrators receive configurable backend module access. Members may receive dashboard module access based on their business-level roles. The selected access preset is stored with the account.

---

## Database & Migrations

### Key tables

| Table | Purpose |
|---|---|
| `users` | All authenticated users (members + admins) |
| `businesses` | Member business profiles |
| `subscriptions` | Stripe subscription records |
| `reports` | Monthly marketing reports (per business) |
| `report_metrics` | Structured metrics (reach, clicks, etc.) — Phase 2 |
| `events` | Community events and workshops |
| `event_registrations` | RSVPs and attendance |
| `upsells` | Premium service catalog |
| `orders` | Upsell purchases |
| `member_activity` | Activity log (logins, views, downloads) |
| `metrics` | Manually entered program metrics (sales tax, etc.) |

### Migration rules

- **Never** use `migrate:fresh`, `db:wipe`, or destructive commands in shared environments.
- New migrations must have a working `down()` method.
- Use `Schema::hasTable` / `Schema::hasColumn` guards for idempotency.
- Do not modify existing migrations — add new ones.

### Seeding

```bash
# All seeders
php artisan db:seed

# Specific seeder
php artisan db:seed --class=RoleSeeder
```

---

## Key Integrations

### Database and Storage Backups

System Administrators with the `backups` module permission can configure automated backups, run manual database/storage backups, inspect history, download archives, and delete archives from **System Administration → Backup management**. Administrators can turn automation off without affecting manual runs; turning the backup system or an individual backup type off disables those manual operations.

Backup settings and execution history are stored in the database. Archives are private, never served through public URLs, and may be encrypted with AES-256 ZIP entry encryption. Database archives use the configured Laravel database connection: MariaDB/MySQL uses `mysqldump --single-transaction`, PostgreSQL uses `pg_dump`, and file-backed SQLite uses the PHP SQLite3 backup API. Other drivers are reported as unsupported rather than producing a misleading backup. The archive is verified before it is stored.

Storage archives include the private `businesses/`, `admin/`, and `member/` upload roots and all persistent files under the public storage disk. Archive roots are defined in `config/backups.php` as archive-path to storage-relative-path mappings. Add new persistent upload locations there; do not archive the whole application directory. Directory structure is preserved; symbolic links, duplicate files, caches, sessions, logs, and temporary files are skipped.

#### PHP and hosting capabilities

The cPanel account needs PHP CLI matching the web PHP version, the PDO extension for the configured database, `proc_open`, the PHP `zip` and `openssl` extensions, and the database-specific support below:

| Configured database | Backup capability | Restore capability |
|---|---|---|
| MariaDB / MySQL | `proc_open` and `mysqldump` (or compatible `mariadb-dump`) | `proc_open` and `mysql` (or compatible MariaDB client) |
| PostgreSQL | `proc_open` and `pg_dump` | `proc_open` and `psql` |
| SQLite | `pdo_sqlite`, `sqlite3`, and a file-backed database | `pdo_sqlite`, `sqlite3`, a file-backed database, and a writable database directory |

All archive operations require PHP `ZipArchive`; encrypted archives additionally require AES-256 support and a private `BACKUP_ENCRYPTION_KEY` of at least 32 characters. S3-compatible backup storage requires the Composer `league/flysystem-aws-s3-v3` adapter and outbound network access from PHP. The administrator dashboard reports the detected PHP CLI, process execution, database export/import utilities, ZIP/SQLite extensions, workspace permissions, disk space, and PHP runtime limits. Missing requirements disable the corresponding UI actions. The PHP CLI that runs cPanel cron must match the web application's PHP version; the dashboard probe of the web PHP binary does not verify the cron configuration itself.

Check the PHP binary selected in cPanel (not only the web PHP version) before enabling backups:

```sh
/usr/local/bin/php -v
/usr/local/bin/php -m
/usr/local/bin/php -r "var_export([PDO::getAvailableDrivers(), function_exists('proc_open'), class_exists('ZipArchive'), extension_loaded('openssl'), class_exists('SQLite3')]);"
command -v mysqldump
command -v mysql
command -v pg_dump
command -v psql
```

#### cPanel scheduler

Add a cPanel Cron Job that invokes Laravel's scheduler once per minute. Replace the PHP and application paths with those shown by your hosting provider:

```cron
* * * * * cd /home/CPANEL_USER/path-to-laravel-app && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

After deploying the code, run `php artisan migrate --force`. Keep the Laravel application (including `.env`, `storage/`, and `vendor/`) outside `public_html` where possible, and point the document root at Laravel's `public/` directory. Run `php artisan schedule:list` over SSH to confirm `backups:run-scheduled` and `backups:cleanup` are registered. The cPanel cron job must invoke Laravel's scheduler every minute as shown above. The app detects and claims overdue schedule slots on the next invocation, records intended and actual execution times, and prevents duplicate claims. Schedule frequency and intervals remain database-configured, not hard-coded in cron. Backup/restore exclusion uses a shared file-based atomic lock in Laravel's writable `storage/framework/cache/data`; verify that both web PHP and cron PHP can access it. The protected workspace under `storage/app/private/backups` must be writable and have enough free space for a staged archive plus a safety database backup. cPanel PHP execution and memory limits still apply; large database imports may exceed shared-host limits.

#### Environment and remote destination setup

The database driver is taken from the active Laravel connection. `BACKUP_DATABASE_CONNECTION` is optional and, when set, selects a named Laravel connection specifically for backup and restoration. Set `BACKUP_MYSQL_DUMP_BINARY`, `BACKUP_POSTGRES_DUMP_BINARY`, `BACKUP_MYSQL_CLIENT_BINARY`, or `BACKUP_POSTGRES_CLIENT_BINARY` when the required executable is outside the PHP CLI `PATH`.

To enable archive encryption, generate a unique key and set it in the server-side `.env`; do not commit or display it:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Set that value as `BACKUP_ENCRYPTION_KEY`. Losing the key makes encrypted archives unrecoverable. Do not rotate or remove a key while archives encrypted with it are retained.

For S3-compatible off-site storage, set `BACKUP_S3_ACCESS_KEY`, `BACKUP_S3_SECRET_KEY`, `BACKUP_S3_REGION`, and `BACKUP_S3_BUCKET`; set `BACKUP_S3_ENDPOINT` to an HTTPS endpoint for providers that require a custom endpoint and `BACKUP_S3_USE_PATH_STYLE_ENDPOINT=true` when required by that provider. Use a least-privilege bucket identity that can list/write/read/delete only the backup prefix. The S3 bucket must be private. Secrets are read from server configuration, not displayed in the dashboard, and never written to backup settings, audit entries, or API responses. After changing `.env` on a config-cached deployment, run `php artisan config:cache`. Select **Remote S3-compatible storage** in Backup Settings and verify that the dashboard reports the destination available.

#### Scheduling, running, and verifying

The dashboard supports every 2–24 hours, daily, every 1–365 days, weekly, every 1–52 weeks, or monthly (the first day of the month), with a configurable execution time in the application timezone (currently UTC). Weekly schedules can select a weekday. Both retention duration and a minimum number of archives are honored; archives within the configured duration are not deleted, and the last valid archive of each type is protected.

Use the dashboard's database, uploaded-file, or complete backup actions for an immediate authorized run. Verify that the result is marked **succeeded**, has a size and SHA-256 checksum, and is available at the selected destination. A scheduled run can also be checked safely without waiting for the configured time by running `php artisan backups:run-scheduled`; it runs once if the saved schedule is due or overdue. Run `php artisan backups:cleanup` to invoke retention cleanup and recover stale interrupted restore workspaces. These commands do not bypass the stored schedule or generate a manual backup by themselves.

#### Dashboard restoration and manual recovery

Downloads are streamed through an authenticated System Administrator endpoint. Select **Verify & details** before restoring; the application checks the stored SHA-256, ZIP integrity, manifest, archive paths, encryption key, and current database driver. The restore action is only shown when the corresponding hosting capability is detected. Restoring a database first creates and verifies a safety database backup, then requires an explicit typed confirmation (`RESTORE <backup identifier>`). Database import utilities may not provide atomic restore on shared hosting. Pause incoming application writes using a host-level maintenance page or traffic control while keeping the administrator API reachable. If an import fails or its process is interrupted, the service attempts to roll back from its safety archive; the next `backups:cleanup` invocation also recovers stale database restore workspaces. Interrupted storage restoration is recorded in the existing audit log and needs administrator review.

Encrypted ZIP files require the `BACKUP_ENCRYPTION_KEY` used when the archive was created. If database restore capability is unavailable, the archive remains downloadable through the authenticated route and can be restored manually. Create and verify a fresh safety backup, pause application writes, download the archive, and verify its SHA-256 against history before opening it with a trusted archive utility that supports AES-256 ZIP encryption. For MariaDB/MySQL, review the SQL file and import it into the intended database with the host's supported client and a protected client option file. For PostgreSQL, use `psql` to apply the exported plain SQL to the configured database. For SQLite, replace the database file only after stopping application writes. Restore storage paths from the archive to the corresponding configured storage roots, preserve ownership and permissions, run migrations only if appropriate, resume traffic, and verify the site. Never import an archive into a live database without explicit confirmation that overwriting current data is intended. Very large imports, missing client utilities, unavailable process execution, insufficient disk space, or host timeouts require this manual procedure and are not represented as working dashboard restores.

#### Notifications and troubleshooting

Enable the relevant success, failure, destination, and cleanup notifications in Backup Settings and supply a notification email or use an active System Administrator account. Delivery uses Laravel's configured mail transport synchronously. A `log` mailer or missing recipient is not treated as delivered; the execution details indicate unavailable delivery.

If a backup fails, inspect its dashboard execution details and the application log for the backup identifier. Check `php -v`, `php -m`, `function_exists('proc_open')`, the configured PDO extension, `zip`, `openssl`, and the appropriate database utility using the cPanel PHP CLI. Check private storage permissions/free disk space, the configured database connection, cache lock support, S3 bucket/endpoint/permissions, and outbound network access. The application stores only redacted failure summaries, not database credentials or raw dump output. Retention and failed uploads are recorded; a failed/partial archive is removed where the destination allows it. Do not treat a configured schedule or successful HTTP response as proof of a usable backup—verify a completed archive and periodically test a recovery copy in a non-production environment.

### Stripe
- **Membership subscriptions** — monthly or yearly membership plans through Stripe Checkout
- **Add-on products** — one-time payments, recurring monthly subscriptions, setup fees, and quote-based purchases
- **Transaction ledger** — Stripe subscription invoices and add-on payments are recorded in `transactions`
- **Webhooks** — payment success/failure, subscription changes, and refunds are synced from Stripe

**Setup:**
1. Add `STRIPE_PUBLISHABLE_KEY`, `STRIPE_SECRET_KEY`, and `STRIPE_WEBHOOK_SECRET` to `.env`
2. Configure the Stripe endpoint as `https://your-domain.com/stripe/webhook`
3. For local development, run `stripe listen --forward-to localhost:8000/stripe/webhook` and copy its `whsec_...` secret into `.env`
4. Subscribe the endpoint to `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `payment_intent.succeeded`, `payment_intent.payment_failed`, `invoice.paid`, `invoice.payment_succeeded`, `invoice.payment_failed`, `charge.refunded`, `customer.subscription.updated`, and `customer.subscription.deleted`
5. To backfill existing Stripe membership invoices, run `php artisan stripe:backfill-transactions --all`; target one subscription with `--subscription=sub_...`

Add-on catalog management and quote responses are restricted to the System Administrator. Member add-on purchasing and quote requests require an active business membership. The scheduled quote-expiry command runs hourly; configure Laravel's scheduler in production.

### Magic Link Authentication (Fortify)
- Passwordless login via email link
- No password storage or reset flows
- Magic link expiry: 15 minutes (configurable in `config/fortify.php`)

### PDF Generation (DomPDF)
- Private uploads are stored under `storage/app/private` and served only through authenticated, authorized routes. Member-submitted private reports are available to their uploader, an administrator of the associated business, and backend Administrators or the System Administrator.
- Public site assets belong under `storage/app/public`; run `php artisan storage:link` to expose them at `/storage`. Keep private uploads out of this directory.
- Published resources and reports continue to use their configured visibility rules.

### Activity Log (Spatie)
- Member activity tracked in `member_activity` table
- Deduplication: one `login` per session, one `report_viewed` per user/subject/day
- No sensitive data in `metadata` (no passwords, tokens, session IDs, request bodies)

---

## Scripts Reference

### Composer scripts

| Script | What it does |
|---|---|
| `composer run setup` | Full fresh setup: install deps, copy `.env`, generate key, migrate, build frontend |
| `composer run dev` | Start dev environment (server + queue + logs + Vite) |
| `composer run test` | Clear config cache and run PHPUnit test suite |

### npm scripts

| Script | What it does |
|---|---|
| `npm run dev` | Start Vite dev server (hot reload) |
| `npm run build` | Build production assets to `public/build/` |

### Artisan commands (common)

```bash
php artisan migrate              # Run pending migrations
php artisan migrate:status       # Show migration status
php artisan db:seed              # Run seeders
php artisan test                 # Run tests
php artisan route:list           # List all routes
php artisan pail                 # Real-time log viewer
php artisan queue:listen         # Process queued jobs
```

---

## Contributing

### Workflow

1. Create a feature branch: `git checkout -b feature/your-feature`
2. Make changes following existing code style (run `./vendor/bin/pint` for PHP)
3. Add tests for new behavior
4. Run `composer run test` — all tests must pass
5. Run `npm run build` — frontend must compile cleanly
6. Open a pull request with a clear description and test evidence

### Code style

- **PHP:** Laravel Pint (`./vendor/bin/pint`)
- **JavaScript/React:** Follow existing patterns; no linter configured yet — match surrounding code
- **Tailwind:** Use utility classes; avoid arbitrary values unless necessary

### Scope discipline

- Public pages remain **Blade templates** — do not introduce Next.js, Vue, Inertia, or a separate frontend app
- Do not add new dependencies without justification
- Do not use destructive migrations
- Do not implement payment logic outside Stripe integration
- Cross-business data isolation is non-negotiable — every member query must filter by `business_id`

---

## License

This project is proprietary software for **The Argyle Buzz**.

All rights reserved. Unauthorized copying, modification, or distribution is prohibited.

---

## Questions?

Contact the project maintainer or open an issue in the repository.