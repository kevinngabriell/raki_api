# Raki API

Backend API for **Raki**, a point-of-sale (POS) system for food and beverage outlets, plus the business operations around it: menus, transactions, promos/vouchers, discounts, rewards, finance/cash deposits (setoran), ingredient/supply tracking, member management, driver ("abang") bonus payouts, notifications (WhatsApp recaps, email/WA reports), SSO, and a sales dashboard with statistics and forecasting.

Raki is part of the Movira product family and shares a "core" schema (company/user/role data) with other Movira apps — see [Authentication](#authentication) and [SSO_MOVIRA.md](SSO_MOVIRA.md).

This README is for engineers working on the Raki API codebase. It does not enumerate endpoints — see [Full API docs](#full-api-docs--postman-collection) for that.

## Tech stack

- **Language**: plain PHP (no framework) — each endpoint is a standalone script, e.g. `menu/menu.php`, invoked directly as a URL path
- **Database**: MySQL, accessed via `mysqli` through a small static `DB` wrapper (`connection/db.php`)
- **Auth**: JWT bearer tokens ([firebase/php-jwt](https://github.com/firebase/php-jwt))
- **Email**: [PHPMailer](https://github.com/PHPMailer/PHPMailer) over SMTP
- **WhatsApp**: a [WAHA](https://waha.devlike.pro/) instance, called over HTTP for recap/notification messages
- **QR codes**: [chillerlan/php-qrcode](https://github.com/chillerlan/php-qrcode) (used for static QRIS codes)
- **Env config**: [vlucas/phpdotenv](https://github.com/vlucas/phpdotenv)
- **Server**: PHP's built-in server (`php -S`) kept alive by PM2, fronted by nginx as a reverse proxy

## Prerequisites

- PHP 8.1+ (the code uses `match`, typed properties, constructor promotion-style syntax, `never` return types)
- Composer
- MySQL/MariaDB, with access to both the Raki schema (`DB_SCHEMA`, default `raki`) and the shared Movira core schema (`MOVIRA_CORE_SCHEMA`, default `movira_core`) — company, user, and role data live in the core schema and are joined from Raki endpoints
- A reachable WAHA instance if you need to exercise WhatsApp notification/recap features
- SMTP credentials if you need to exercise email features (daily/weekly report emails, OTP emails, etc.)

## Setup

```bash
composer install
cp .env.example .env   # then fill in the values; the variable list below explains each one
```

Apply the SQL files under `migrations/` (including the `v1.2.0/` subfolder; `migrations/legacy/` is history only and must not be run again) to your database manually, in order — there is no migration runner; these are plain numbered `.sql` files.

## Environment variables

`config.php` loads `.env` via `phpdotenv` and defines a few constants from it; everything else is read ad hoc from `$_ENV` across the codebase. Variable names below are gathered from the source — **set your own values**, do not reuse the placeholders:

| Variable | Used for | Example / default |
|---|---|---|
| `APP_ENV` | App environment flag | `local` (defaults to `production` if unset) |
| `DB_HOST` | MySQL host | `127.0.0.1` |
| `DB_PORT` | MySQL port | `3306` |
| `DB_USER` | MySQL user | `raki_app` |
| `DB_PASS` | MySQL password | *(no default — set this)* |
| `DB_SCHEMA` | Raki's own schema name | `raki` |
| `MOVIRA_CORE_SCHEMA` | Shared Movira core schema (company/user/role tables) | `movira_core` |
| `JWT_SECRET` | Secret used to sign/verify auth JWTs | *(no default — set this)* |
| `OTP_PEPPER` | HMAC pepper for hashing OTP codes | *(no default — set this; OTP flows throw if unset)* |
| `CORS_ALLOWED_ORIGINS` | Comma-separated list of allowed CORS origins | `http://localhost:3000` |
| `CRON_SECRET` | Shared secret for every scheduled cron script: `notification/daily_summary.php`, `outlet_daily_recap.php`, `wa_recap_cron.php`, `weekly_report_cron.php` and `notification.php`. They run from the CLI; over HTTP they need `CRON_HTTP_ENABLED=1` plus the secret in `X-Cron-Secret` | *(set this)* |
| `MENU_MANAGER_ROLE_IDS` | Comma-separated role ids allowed to manage menu/category/package | `app_role6902bbb67a429` |
| `MOVIRA_SSO_PUBLIC_KEY_PATH` | Path to the Movira Core SSO public key, for verifying SSO assertions | — |
| `MOVIRA_SSO_ISSUER` | Expected issuer claim on Movira SSO assertions | — |
| `SMTP_HOST` | SMTP server for outgoing email | `smtp.sumopod.com` |
| `SMTP_PORT` | SMTP port | `465` |
| `SMTP_USER` | SMTP username | — |
| `SMTP_PASS` | SMTP password | — |
| `SMTP_FROM_EMAIL` | From-address for outgoing email | — |
| `SMTP_FROM_NAME` | From-name for outgoing email | `Raki` |
| `WAHA_BASE_URL` | Base URL of the WAHA (WhatsApp HTTP API) instance | `https://waha.getmovira.com` |
| `WAHA_SESSION` | WAHA session name | `movira_prod` |
| `WAHA_API_KEY` | WAHA API key | — |
| `SUPPORT_WA_NUMBER` | WhatsApp number used for support links/messages | — |
| `S3_ENDPOINT` | S3-compatible endpoint for object storage (menu photos, etc.) | — |
| `S3_REGION` | S3 region | — |
| `S3_BUCKET` | S3 bucket name | — |
| `S3_ACCESS_KEY_ID` | S3 access key | — |
| `S3_SECRET_ACCESS_KEY` | S3 secret key | — |
| `S3_PUBLIC_BASE_URL` | Base URL used to build served image URLs. On R2: `https://getmovira.com/raki-api/media.php?key=` (locally `http://127.0.0.1:8082/media.php?key=`) | — |
| `S3_PREVIOUS_PUBLIC_BASE_URLS` | Previous public base URL(s), comma-separated, kept so old stored image URLs still resolve/delete correctly | — |
| `S3_OBJECT_ACL` | ACL applied to uploaded objects. Use `none` for Cloudflare R2 (private bucket, served through `media.php`) | `public-read` |
| `S3_KEY_PREFIX` | Prefix for every object key (`raki` on R2). `media.php` only serves keys under this prefix | — |
| `PUSAT_COMPANY_ID` | Company that receives supply orders (`supply/order.php`) | `company6902bb9927d0a` |
| `IMAGE_MAX_BYTES` | Max upload size for menu images, in bytes | `10485760` (10 MB) |
| `IMAGE_MAX_SIDE_PX` | Max width/height accepted for an uploaded image, in pixels | `4000` |

Note: the DB layer (`connection/db.php`) connects using `DB_USER`/`DB_PASS`/`DB_HOST`/`DB_PORT` with `MOVIRA_CORE_SCHEMA` as the connection's default database, then individual queries reference `DB_SCHEMA`-qualified or `MOVIRA_CORE_SCHEMA`-qualified tables explicitly where needed. It forces the MySQL session time zone to `+07:00` (Asia/Jakarta) on every new connection, and `general.php` additionally calls `date_default_timezone_set('Asia/Jakarta')` for PHP's own date/time functions — this is an Indonesian business and most API response messages/labels are in Indonesian.

## Running locally

```bash
php -S 127.0.0.1:8082 -t . router.php
```

`router.php` exists only so the built-in server behaves like the real nginx deployment: it blocks dotfiles and 404s `/storage`, `/migrations`, `/docs`, `/vendor`, `/core/tests`, `/.claude`, `/.opencode`, and any path ending in `.md`/`.sql`/`.json`/`.jsonl`/`.log`/`.lock`/`.yml`/`.yaml`/`.sh`, then lets the built-in server serve everything else as-is. Without it, `php -S` would serve those files (including `.sql` migrations and `.env`-adjacent files) directly.

Endpoints are plain PHP files served at their path, e.g. a request to `/menu/menu.php` runs `menu/menu.php` directly — there's no front controller or route table beyond that.

## Project structure

Each top-level directory is a feature module made of directly-invoked PHP endpoint scripts (apart from `connection/` and `core/`, which are shared infrastructure):

| Module | Purpose |
|---|---|
| `abang/` | Driver ("abang") bonus payouts |
| `account/` | Login, register, OTP, forgot-password, SSO, company, cashiers, profile (`account_rules.php`) |
| `bonus/` | Bonus logic |
| `connection/` | `db.php` — the `DB` static wrapper around `mysqli` |
| `core/` | Shared framework helpers: `Access.php` (auth/permission checks and role ids), `ApiException.php`, `Cron.php` (guard, targets, log line and send-once claim of the scheduled messages), `ErrorCode.php`, `ObjectStorage.php` (S3-compatible storage), `RequestLogger.php`, `Response.php`. Rules that need no database live next to their endpoint (`supply/lib.php`, `menu/package_lib.php`, ...). Every `*_test.php` is run by `.github/workflows/deploy-api.yml` |
| `dashboard/` | Company/forecast/hourly/payments-live/statistic/weekly-report endpoints, plus `weekly_report_data.php` as the shared data layer behind the weekly report (email, WA, and dashboard view) |
| `discount/` | Discount rules |
| `finance/` | Financial endpoints |
| `member/` | Member management |
| `menu/` | Category, category order, ingredient, ingredient category, menu, package |
| `migrations/` | Numbered `.sql` migration files applied manually (plus a `v1.2.0/` subfolder and a `legacy/` folder of already-applied files) |
| `notification/` | `daily_summary`, `email.php` (mailer wrapper), `feed`, `notification.php`, `outlet_daily_recap`, `settings`, `wa_recap_cron.php` + `wa_recap_lib.php` (scheduled WhatsApp recaps), `weekly_report_cron.php` + `weekly_report_email.php` (scheduled weekly report emails) |
| `pos/` | `history`, `history_lines`, `qris-static.php` (static QRIS codes), `queue-next.php`, `transaction.php` — the core POS transaction flow ("v2") |
| `promo/` | Promo engine |
| `public/` | Publicly reachable assets/endpoints |
| `reward/` | Reward program |
| `session/` | Session handling |
| `setoran/` | Cash deposit / reconciliation |
| `settings/` | App/outlet settings |
| `sso/` | Movira SSO integration (`MoviraSso.php` — see [SSO_MOVIRA.md](SSO_MOVIRA.md)) |
| `storage/` | Local storage (logs, etc. — blocked from public access by the router/nginx) |
| `supply/` | Ingredient/stock supply tracking |
| `transaction/` | `index.php` |
| `voucher/` | Voucher management |
| `docs/` | API reference docs and the Postman collection — see below |
| `deploy/` | Deployment config (nginx) |

Shared top-level files: `general.php` (bootstraps error handling, CORS, request logging, and shared helpers including `requireAuth()`), `config.php` (env loading and constants), `log.php`, `router.php`.

## Authentication

Most endpoints call `requireAuth()` (defined in `general.php`), which:

1. Reads the `Authorization` header and requires a `Bearer <token>` value (401 `ERR_AUTH_002` if missing).
2. Verifies and decodes the JWT with `firebase/php-jwt` using `JWT_SECRET` (HS256). An invalid/expired token returns 401 `ERR_AUTH_003`.
3. Calls `requireActiveAccount()`, which looks up the user's `account_status` in `{MOVIRA_CORE_SCHEMA}.app_user` (by `username` + the Raki app id) and rejects with 401 `ERR_AUTH_002` (`details.reason = "inactive"`) if the account was deactivated since the token was issued — this lets clients detect a revoked session and force a re-login.
4. Returns the decoded token payload (an object with at least `username`, `company_id`, `role`, `app_id`) for the endpoint to use.

Authorization beyond "is this a valid token" is handled by `core/Access.php`, which maps roles to access scope:
- **Owner** (`ACCESS_ROLE_OWNER`): every active Raki outlet (excluding a hardcoded dev/test company) plus their own company.
- **Mitra/Franchise** (`ACCESS_ROLE_MITRA`) and **Abang** (`ACCESS_ROLE_ABANG`): only their own company.

Helpers like `requireCompanyAccess()`, `requireManager()`, and `requireOwner()` build on this to enforce per-outlet and per-role access in individual endpoints.

**SSO**: Raki also accepts single sign-on assertions from Movira Core via `account/sso.php`, which issues the same JWT as password login. Password login is still active in parallel. See [SSO_MOVIRA.md](SSO_MOVIRA.md) for the full design and rollout notes; do not edit `sso/MoviraSso.php` directly — it's a copy of a canonical file maintained elsewhere (`movira_api/docs/sibling_sso/MoviraSso.php`).

## Full API docs & Postman collection

This README intentionally does not list individual endpoints. For endpoint-by-endpoint reference, see `docs/`:

- `docs/API_DOCUMENTATION.md` — main API reference
- `docs/EDC_FLAZZ_PAYMENT_METHOD.md` — EDC/Flazz payment method notes
- `docs/OUTLET_NOTIFICATION_CHANGE.md` — outlet notification change notes
- `docs/PROMO_FRONTEND_GUIDE.md` — promo frontend integration guide
- `docs/RAKI_API.postman_collection.json` + `docs/RAKI_API.local.postman_environment.json` — importable Postman collection and local environment; import both into Postman to try requests against a local instance

Note that `docs/` (like `storage/`, `migrations/`, and `vendor/`) is deliberately blocked from being served over HTTP by both `router.php` and the nginx config — it's for repo/developer use only, not a public path.

## Deployment

Deployment is handled by `.github/workflows/deploy-api.yml` ("Deploy Raki API"), triggered on every push to `main`, running on a self-hosted runner:

1. Checks out the repo.
2. `rsync`s the working tree to `/home/ubuntu/apps/raki_api` on the server, excluding `.git`, `.github`, and `.env` (so the server's own `.env` is never overwritten).
3. Restarts the API process under PM2: `pm2 delete raki_api` followed by `pm2 start php -- -d upload_max_filesize=12M -d post_max_size=16M -S 127.0.0.1:8082 -t "$APP_DIR" "$APP_DIR/router.php"`, then `pm2 save`. It always does a full delete+start (not `pm2 restart`) so the `-d` ini flags are picked up.

The PHP built-in server listens on `127.0.0.1:8082` only; nginx reverse-proxies to it and applies the same path blocklist as `router.php` as defense in depth (see `deploy/nginx-raki-api.conf`).
