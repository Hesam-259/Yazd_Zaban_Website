# Deployment guide — Yazd Zaban

This guide covers shared hosting with cPanel or a similar panel. The app has no Node build step: upload the files, set environment values and run Artisan commands.

## 1. Server requirements

- PHP 8.3 or newer (tested on PHP 8.3.6 and PHP 8.4.28; Composer is locked for PHP 8.3 compatibility).
- PHP extensions: `pdo_mysql` (or `pdo_sqlite`), `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `fileinfo`, `intl`, `gd`, `zip`, `curl`.
- Composer 2 (often available through SSH or a panel button).
- A database: MySQL 8 or MariaDB 10.6+ is recommended; SQLite works for small sites.
- HTTPS certificate (Let's Encrypt through the panel).

## 2. Fresh installation

Use this section only for a new installation with an empty database. Existing installations must follow section 6 instead and must not replace `.env` or regenerate `APP_KEY`.

1. Upload the project files to a folder outside `public_html` if possible, for example `~/yazd-zaban`. Point the domain document root to `~/yazd-zaban/public`.
   If the host does not let you move the document root, put the app above `public_html` and copy the contents of `public/` into `public_html`. Then edit `public_html/index.php` so the two `require` paths point to `../yazd-zaban/vendor/autoload.php` and `../yazd-zaban/bootstrap/app.php`.
2. Run:

```bash
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

3. Create the database and user in the panel. Edit `.env` (see section 3).
4. Set writable permissions for `storage/` and `bootstrap/cache/` (for example `chmod -R 775 storage bootstrap/cache`).
5. Run:

```bash
php artisan migrate --force
php artisan db:seed --force   # inserts only missing default settings; preserves admin settings; no demo users
php artisan admin:create 09xxxxxxxxx --name="Administrator"   # first admin, OTP login
php artisan storage:link
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Do not set `OTP_DEV_CODE` in production. It is ignored when `APP_ENV=production`, but remove it anyway.

## 3. Environment variables

| Variable | Production value | Notes |
|---|---|---|
| `APP_NAME` | `Yazd Zaban` | |
| `APP_ENV` | `production` | |
| `APP_KEY` | from `php artisan key:generate` | Never commit it. |
| `APP_DEBUG` | `false` | |
| `APP_URL` | `https://your-domain.example` | |
| `APP_LOCALE` | `fa` | Default language. |
| `DB_CONNECTION` | `mysql` | Or `sqlite`. |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | from panel | |
| `SESSION_DRIVER` | `database` | Or `file`. |
| `CACHE_STORE` | `database` | Or `file`. |
| `QUEUE_CONNECTION` | `database` | Or `sync` if cron is not available. |
| `MAIL_MAILER` | `smtp` | Set the `MAIL_*` values for your mailbox. |
| `SMS_DRIVER` | `kavenegar` | Or `null` to disable SMS login. |
| `KAVENEGAR_API_KEY`, `KAVENEGAR_SENDER` | from Kavenegar panel | Needed for real OTP SMS. |
| `PAYMENT_GATEWAY` | `zarinpal` | Or `unconfigured` to keep orders pending. |
| `ZARINPAL_MERCHANT_ID` | from Zarinpal panel | |
| `ZARINPAL_SANDBOX` | `false` | `true` only for gateway tests. |
| `ZARINPAL_CALLBACK_URL` | `https://your-domain.example/payments/callback/zarinpal` | Must be reachable. |
| `OTP_TTL_SECONDS` | `120` | Code lifetime. |
| `OTP_RESEND_COOLDOWN` | `60` | Seconds between sends. |
| `OTP_SENDS_PER_HOUR` | `5` | Per phone number. |
| `OTP_LOCK_SECONDS` | `60` | Send lock TTL; must exceed the SMS timeout. |
| `PAYMENT_VERIFICATION_LEASE_SECONDS` | `120` | Stale `verifying` lease recovery window. |
| `PAYMENT_VERIFICATION_RETRY_DELAY_SECONDS` | `30` | Delay before a failed verification retry. |

The `test` payment gateway and the `array` SMS driver are rejected outside the testing environment. You cannot enable them in production.

## 4. Cron

Add one cron entry to run the scheduler every minute:

```
* * * * * cd /home/USER/yazd-zaban && php artisan schedule:run >> /dev/null 2>&1
```

The scheduler runs `orders:expire` every minute (expires unpaid orders and promotes waitlists), `payments:recover` every minute (retries stale verification leases with bounded attempts, moves exhausted attempts to `reconciliation_required` and notifies admins), `otp:deliver` every minute (retries pending/failed OTP SMS deliveries with bounded backoff), `certificates:reconcile` hourly (issues missing certificates for completed cycles using the frozen cycle policy) and `otp:prune` daily. Notifications are sent synchronously (`NotificationService` logs delivery failures), so a queue worker is not required. If you enable queued mail later, add a worker every minute:

```
* * * * * cd /home/USER/yazd-zaban && php artisan queue:work --stop-when-empty --max-time=50 >> /dev/null 2>&1
```

## 4.1 Currency

All database amounts are in Toman. `ZarinpalGateway` converts to Rial (x10) for Zarinpal v4 on both request and verify. The gateway enforces `IRR` and rejects any other configured currency instead of sending a mismatched amount.

## 4.2 Payment, refund and booking policy

- Only `pending` orders are payable. Paid, refunded, cancelled and expired orders cannot be restarted. A 100%-coupon (zero-value) order checks status and expiry before activation.
- Only one active payment attempt is allowed per order. Callback verification calls the provider outside locked database transactions, then re-checks the attempt, order, booking, expiry and capacity before activation.
- Callback verification uses a time-limited lease stored on the payment row. Duplicate callbacks during an active lease show `verifying` and do not call the provider again. After a crash, `payments:recover` retries expired leases up to `PAYMENT_VERIFICATION_MAX_ATTEMPTS`; exhausted attempts become `reconciliation_required` with an admin notification. Gateway calls happen outside database transactions.
- Database work uses one global lock order to avoid deadlocks: user rows -> catalog/schedule item -> orders -> payments (ascending id) -> refunds/coupons/reservations -> booking holds -> enrollments/cycles -> progress/attempts/certificates. Keep this order when adding new transactional code.
- A late successful callback for an expired or cancelled order is stored as `reconciliation_required`. The item is not activated. Administrators get a notification and must check the payment in the gateway panel and return the money manually. Review these payments on the admin order page.
- While a payment is `verifying`, expiry and booking cancellation leave that attempt open. If the provider succeeds but the order changed at the same time, the payment is stored as `reconciliation_required` with its reference and the order stays cancelled. The customer order page shows the review state and does not offer a new pay button.
- `reconciliation_required` blocks all new payment attempts for that order, including direct POST requests. A non-OK browser callback is untrusted: the service checks the provider API and does not fail a paid attempt. Verification leases use a fencing token. On the admin order page, an administrator resolves each unresolved payment with a reason: `verify` asks the provider API; `release` is allowed only when the provider has not verified the payment. Both decisions are written to the audit log.
- Refund money is returned manually in the gateway panel. Update the refund status in the admin panel through the allowed states: `requested -> approved -> processing -> processed` (reject at `requested`/`approved`, fail at `processing`). A gateway refund reference is required to mark a refund `processed`. Processed refunds cannot move backwards. Partial refunds keep access; full processed refunds revoke enrollment and certificates.
- Cancelling an unpaid booking cancels its order and open payment attempts and releases the seat, coupon reservation and waitlist hold. Paid booking cancellation creates a refund request.
- Course completion requires all lessons and, if enabled, a fully graded exercise attempt with at least 60%. Pending manual attempts do not count.

## 4.3 Private files and OTP/registration policy

- Paid resource files, protected lesson/exercise/question media and lesson attachments live on the private `local` disk. Lesson, exercise and question media are served only through `/media/protected/{type}/{id}/{field}`, which checks entitlement per request and supports HTTP Range/206 with `private, no-store` headers. Migrations `2026_01_01_001200_privatize_protected_files` and `2026_01_01_001400_remove_legacy_public_protected_files` copy legacy public files to `storage/app/private/...`, compare SHA-256 hashes and delete each public original only after a verified match. When a free resource or course becomes paid, the admin update locks the course, stages copies for all non-preview media, verifies every SHA-256 copy, updates database references, and only then removes old public copies. Shared public files are detected by exact normalized path, never by basename or SQL `LIKE`. Lesson, exercise, question and resource writes take the same course lock order. If any step fails, the transaction rolls back and the old public copies are restored so the operator can fix the file and retry safely. The pass is repeatable. Conflicts, missing files, skipped paths and failures are logged and block the migration. Before deploying legacy media, run `php artisan media:privatize --dry-run`, resolve every issue it lists, then run `php artisan migrate --force`. Check that the web server serves nothing directly from `storage/app`.
- Paid resource detail pages show only teaser text to unauthorized visitors. Admin resource forms now include a course selector; paid resources without a course are admin-only. Paid lessons, resources, exercises and question media reject public external URLs in admin validation; student views hide any legacy external URL on paid content. Free previews and free resources can still use public external media.
- The media library stores images on the public disk by default, and audio/video/documents on the private disk. Choose visibility explicitly on upload.
- OTP codes are hashed with an encrypted delivery payload saved before the SMS call. Delivery failures are retried by `otp:deliver` with bounded backoff; codes are never logged. OTP codes are consumed atomically and never returned in production. `OTP_DEV_CODE` is ignored in production. The hourly send quota is not reset by a successful login. `registration_open=0` blocks new accounts after OTP proof but allows existing users to log in; the OTP is not consumed when registration is closed or the account is disabled.
- The service worker (shell cache `yz-shell-v6`, public page cache `yz-public-v6`) uses `X-Public-Cache: 1` as a positive cache marker. Authenticated responses send `X-Private-Response: 1` and `Cache-Control: private, no-store`. `/media/protected` is always private. The offline page is static HTML with no CSRF token or user data. Do not remove these headers.
- Production CSP uses a per-response nonce for inline scripts (`script-src 'self' 'nonce-…'`, no `unsafe-inline` for scripts). Inline JSON-LD and the theme script carry the nonce. Do not add un-nonced inline scripts or inline event handlers.

## 4.4 PHP and database compatibility

`config/database.php` supports PHP 8.3 and PHP 8.4+: it uses `Pdo\Mysql::ATTR_SSL_CA` on PHP 8.4+ and falls back to `PDO::MYSQL_ATTR_SSL_CA` when `pdo_mysql` is enabled. Set `MYSQL_ATTR_SSL_CA` in `.env` only when your database requires a CA certificate. Composer's `config.platform.php` is set to `8.3.6`, so `composer install` resolves Symfony 7.4 packages compatible with PHP 8.3 while keeping Laravel 13.49. GitHub Actions verifies fresh migrations, seed and the full suite on PHP 8.3/8.4 with SQLite, PHP 8.3/8.4 with MySQL 8 and PHP 8.4 with MariaDB 10.11. Migration `2026_01_01_001300`, `001500`, `001600` and `001700` use ordered, idempotent checks. Cycle schema additions, backfill and MySQL foreign keys live in `App\Support\ProductionSchema`; `001600` and `001700` both call it so a partially applied MySQL migration can rerun safely.

## 5. Backups

Back up these three items on a schedule:

1. The database. For MySQL: `mysqldump -u USER -p DB_NAME | gzip > backup-$(date +%F).sql.gz`. For SQLite: copy `database/database.sqlite`.
2. `storage/app` (uploads and private files) and `storage/app/public` (media library).
3. `.env` (store it encrypted, not in the web root).

Keep backups off the server. Test a restore at least once.

## 6. Existing installation upgrade

Never replace `.env` on an existing installation and never run `php artisan key:generate` during an upgrade. Keep the current `.env` and `APP_KEY`. Do not delete uploads or production data.

Take a database backup before any update. On a production upgrade, first run the read-only media check and resolve every reported issue:

```bash
mysqldump -u USER -p DB_NAME | gzip > backup-$(date +%F-%H%M).sql.gz
tar -czf storage-backup-$(date +%F-%H%M).tar.gz storage/app .env
php artisan media:privatize --dry-run
```

Then deploy the new files and run:

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan db:seed --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

If `php artisan migrate --force` fails on MySQL after partial DDL, fix the reported rows/files (do not delete payment, enrollment, attempt or certificate history), then run `php artisan migrate --force` again. Also run `php artisan media:privatize` after deployment to confirm `unresolved=0`. If the deployment fails, restore the backup database and `storage/app` archive, then keep maintenance mode on until the schema and files agree.

### 6.1 Recovery and rollback

1. Put the site in maintenance mode: `php artisan down`.
2. Restore the pre-upgrade database backup and the `storage/app` archive taken before the update.
3. Check out the previous application release code and run `composer install --no-dev --optimize-autoloader`.
4. Clear stale caches with `php artisan optimize:clear`, then rebuild config/route/view caches.
5. Verify `php artisan migrate:status`, the media check and the login page before running `php artisan up`.
6. Do not reverse new migrations destructively while real data exists. Keep the old database backup until the restored release is confirmed healthy.

Scheduler and cache requirements: add the cron entry in section 4. Use a shared database or file cache store (`CACHE_STORE=database` or `file`) so `withoutOverlapping()` locks work across multiple PHP workers. If you run multiple application servers, point all of them to the same database and shared cache; do not use per-process array cache. Check `php artisan schedule:list` after deployment.

## 7. Security checklist

- `APP_DEBUG=false` and `APP_ENV=production`.
- Take a database backup, run `php artisan media:privatize --dry-run` for legacy media, resolve any listed issue, then run `php artisan migrate --force` before the first request after upload. Migrations `001100`, `001300`, `001500`, `001600` and `001800` add or enforce integrity/schema changes; `001200` and `001400` fail loudly on unresolved protected media. Check `storage/logs/laravel.log` for `media.privatize_*` entries.
- Ensure `storage/app/private` (the private local disk) is writable by PHP and is not inside the public document root.
- Keep `X-Public-Cache`, `X-Private-Response` and security headers enabled; check them on the live site.
- No `OTP_DEV_CODE`, `SMS_DRIVER=array` or `PAYMENT_GATEWAY=test` in `.env`.
- HTTPS on the whole site. Set `SESSION_SECURE_COOKIE=true` in `.env` if your host requires it.
- Remove or change the demo admin. Grant admin role only to real managers.
- Replace all demo courses, articles and pages before launch.
- Keep `storage/` and `bootstrap/cache/` writable, but not `world-writable` if the host allows a stricter mode.
- Verify that `public/.htaccess` is uploaded; it is hidden in some file managers.
- Configure real SMTP before enabling email notifications.

## 8. Known limitations

- Certificates are HTML pages with print styles. There is no PDF generator. The student or admin uses the browser print dialog to save a PDF.
- Browser smoke tests run in GitHub Actions with Playwright on Chromium, Firefox and WebKit (`.github/workflows/browser.yml`). They cover desktop and mobile layouts, RTL/LTR, OTP login, public pages, placement, student/teacher/admin pages, media progress, recorder MIME/extension behavior, logout and PWA cache/account-switch checks. They do not cover every admin form. Check the latest Actions run for the exact result.
- No real SMS, payment or email flow was tested against live provider accounts. Zarinpal sandbox, Kavenegar and SMTP were not run here. Those flows need real credentials and a sandbox or small live check after setup.
- MySQL 8 and MariaDB 10.11 are tested in GitHub Actions with fresh migrations, seed, the full PHP test suite and the multi-process `tests/Concurrency/run.php` checks. Those checks use separate PHP processes and MySQL connections for payment callbacks, refunds, progress, exercise submission and certificate issuance. This build environment has no local MySQL/MariaDB server. Before launch, run `php artisan migrate --force` on a staging copy of the production database and check the schema audit with `php artisan tinker --execute="dump(\\App\\Support\\ProductionSchema::audit());"`. The integrity migrations fail loudly when orphan rows or foreign-key failures exist; resolve the listed rows, then migrate again. Do not delete real data without a backup.
- The scheduler and queue need cron. Without cron, scheduled tasks do not run.


## Deep remediation notes

- `php artisan certificates:reconcile` safely checks completed enrollments and issues missing certificates according to the cycle's frozen `certificate_enabled` policy. It is idempotent and scheduled hourly; a revoked certificate is never reissued in the same cycle.
- Writing, speaking and pronunciation submissions store `cycle_id`, `prompt_media_url` and `exercise_version`. Completion requires a graded submission scoring at least 60 for productive exercises in the current cycle. Regrading recalculates completion and revokes a certificate if requirements are no longer met.
- Required exercises in active cycles cannot be unpublished, deleted, moved or type-changed. Active attempts also remain gradeable from immutable question snapshots.
- Payment verification attempts are bounded for both OK and non-OK browser callbacks; exhausted attempts move to `reconciliation_required` and notify administrators. Admin `verify` always asks the provider API.
- `certificates:reconcile` scans all eligible rows with `chunkById` (default 500 per chunk) and an optional `--limit` for bounded runs. It is idempotent and reports scanned, issued and failed counts.
- Exercise attempts require verified private media snapshots. A missing, invalid or uncopyable local media file blocks attempt creation with a validation error; a corrupted content-addressed snapshot is replaced and SHA-256 verified.
- Speaking recordings choose a supported `MediaRecorder` MIME type, derive the extension from the detected MIME type, stop microphone tracks on stop/error and prevent duplicate submission. The server validates detected MIME type and stores a canonical extension.
- Lesson progress is cycle-scoped and serialized per user/course/lesson. Credited watch time is capped by server elapsed time (one small first-report grace), stale/out-of-order reports cannot lower progress, and seeking/buffering/hidden tabs add no credit. Browser telemetry cannot cryptographically prove real viewing: a logged-in user can simulate plausible heartbeats over real time. Completion also requires graded exercises when enabled, and all completion checks run on the server.
- Certificate policy: a failed regrade revokes an active certificate and records the reason. A later passing regrade restores completion eligibility, but a revoked certificate stays revoked for the same cycle as an audit record; only a new completed cycle can issue a new certificate with a new code. Administrators can revoke certificates, and old verification codes remain invalid after revocation.
