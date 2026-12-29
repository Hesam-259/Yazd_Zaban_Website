# Deployment guide — Yazd Zaban

This guide covers shared hosting with cPanel or a similar panel. The app has no Node build step: upload the files, set environment values and run Artisan commands.

## 1. Server requirements

- PHP 8.3 or newer (tested on PHP 8.3.6 and PHP 8.4.28; Composer is locked for PHP 8.3 compatibility).
- PHP extensions: `pdo_mysql` (or `pdo_sqlite`), `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `fileinfo`, `intl`, `gd`, `zip`, `curl`.
- Composer 2 (often available through SSH or a panel button).
- A database: MySQL 8 or MariaDB 10.6+ is recommended; SQLite works for small sites.
- HTTPS certificate (Let's Encrypt through the panel).

## 2. Upload and install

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
php artisan db:seed --force   # production only writes default settings; no demo users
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

The scheduler runs `orders:expire` every minute (expires unpaid orders and promotes waitlists), `payments:recover` every minute (retries stale verification leases with bounded attempts, moves exhausted attempts to `reconciliation_required` and notifies admins), `otp:deliver` every minute (retries pending/failed OTP SMS deliveries with bounded backoff), and `otp:prune` daily. Notifications are sent synchronously (`NotificationService` logs delivery failures), so a queue worker is not required. If you enable queued mail later, add a worker every minute:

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
- Refund money is returned manually in the gateway panel. Update the refund status in the admin panel through the allowed states: `requested -> approved -> processing -> processed` (reject at `requested`/`approved`, fail at `processing`). Processed refunds cannot move backwards. Partial refunds keep access; full processed refunds revoke enrollment and certificates.
- Cancelling an unpaid booking cancels its order and open payment attempts and releases the seat, coupon reservation and waitlist hold. Paid booking cancellation creates a refund request.
- Course completion requires all lessons and, if enabled, a fully graded exercise attempt with at least 60%. Pending manual attempts do not count.

## 4.3 Private files and OTP/registration policy

- Paid resource files, protected lesson/exercise/question media and lesson attachments live on the private `local` disk. Lesson, exercise and question media are served only through `/media/protected/{type}/{id}/{field}`, which checks entitlement per request and supports HTTP Range/206 with `private, no-store` headers. Migrations `2026_01_01_001200_privatize_protected_files` and `2026_01_01_001400_remove_legacy_public_protected_files` copy legacy public files to `storage/app/private/...`, compare SHA-256 hashes and delete each public original only after a verified match. The pass is repeatable. Conflicts, missing files, skipped paths and failures are logged and block the migration. Before deploying legacy media, run `php artisan media:privatize --dry-run`, resolve every issue it lists, then run `php artisan migrate --force`. Check that the web server serves nothing directly from `storage/app`.
- Paid resource detail pages show only teaser text to unauthorized visitors. Admin resource forms now include a course selector; paid resources without a course are admin-only.
- The media library stores images on the public disk by default, and audio/video/documents on the private disk. Choose visibility explicitly on upload.
- OTP codes are hashed with an encrypted delivery payload saved before the SMS call. Delivery failures are retried by `otp:deliver` with bounded backoff; codes are never logged. OTP codes are consumed atomically and never returned in production. `OTP_DEV_CODE` is ignored in production. The hourly send quota is not reset by a successful login. `registration_open=0` blocks new accounts after OTP proof but allows existing users to log in; the OTP is not consumed when registration is closed or the account is disabled.
- The service worker (cache `yz-shell-v5`) uses `X-Public-Cache: 1` as a positive cache marker. Authenticated responses send `X-Private-Response: 1` and `Cache-Control: private, no-store`. `/media/protected` is always private. The offline page is static HTML with no CSRF token or user data. Do not remove these headers.
- Production CSP uses a per-response nonce for inline scripts (`script-src 'self' 'nonce-…'`, no `unsafe-inline` for scripts). Inline JSON-LD and the theme script carry the nonce. Do not add un-nonced inline scripts or inline event handlers.

## 4.4 PHP and database compatibility

`config/database.php` supports PHP 8.3 and PHP 8.4+: it uses `Pdo\Mysql::ATTR_SSL_CA` on PHP 8.4+ and falls back to `PDO::MYSQL_ATTR_SSL_CA` when `pdo_mysql` is enabled. Set `MYSQL_ATTR_SSL_CA` in `.env` only when your database requires a CA certificate. The test suite passed on PHP 8.3.6 and PHP 8.4.28 with SQLite. Composer's `config.platform.php` is set to `8.3.6`, so `composer install` resolves Symfony 7.4 packages compatible with PHP 8.3 while keeping Laravel 13.49.

## 5. Backups

Back up these three items on a schedule:

1. The database. For MySQL: `mysqldump -u USER -p DB_NAME | gzip > backup-$(date +%F).sql.gz`. For SQLite: copy `database/database.sqlite`.
2. `storage/app` (uploads and private files) and `storage/app/public` (media library).
3. `.env` (store it encrypted, not in the web root).

Keep backups off the server. Test a restore at least once.

## 6. Updates

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

## 7. Security checklist

- `APP_DEBUG=false` and `APP_ENV=production`.
- Take a database backup, run `php artisan media:privatize --dry-run` for legacy media, resolve any listed issue, then run `php artisan migrate --force` before the first request after upload. Migrations `001100`, `001300`, `001500` and `001600` add or enforce integrity/schema changes; `001200` and `001400` fail loudly on unresolved protected media. Check `storage/logs/laravel.log` for `media.privatize_*` entries.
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
- No automated browser tests were run in the build environment. Verify the theme switch, media player, mobile menu, PWA logout/account switch, offline page and CSP in a real browser once on the real host.
- No real SMS, payment or email flow was tested against live provider accounts. Zarinpal sandbox, Kavenegar and SMTP were not run here. Those flows need real credentials and a sandbox or small live check after setup.
- MySQL/MariaDB was not installed in the build environment. Run `php artisan migrate --force` and a small concurrency check on a staging copy of the production database before launch; the CI workflow includes a MySQL 8 job, but it has not been observed locally. The final integrity migrations fail loudly and stop deployment when orphan rows or a foreign-key failure exist; resolve the listed rows, then run `php artisan migrate --force` again. Do not delete real data without a backup.
- The scheduler and queue need cron. Without cron, scheduled tasks do not run.
