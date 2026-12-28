# Deployment guide — Yazd Zaban

This guide covers shared hosting with cPanel or a similar panel. The app has no Node build step: upload the files, set environment values and run Artisan commands.

## 1. Server requirements

- PHP 8.3 or newer (the project was tested on PHP 8.4).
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

The `test` payment gateway and the `array` SMS driver are rejected outside the testing environment. You cannot enable them in production.

## 4. Cron

Add one cron entry to run the scheduler every minute:

```
* * * * * cd /home/USER/yazd-zaban && php artisan schedule:run >> /dev/null 2>&1
```

The scheduler runs `orders:expire` every minute and `otp:prune` daily. Notifications are sent synchronously (`NotificationService` logs delivery failures), so a queue worker is not required. If you enable queued mail later, add a worker every minute:

```
* * * * * cd /home/USER/yazd-zaban && php artisan queue:work --stop-when-empty --max-time=50 >> /dev/null 2>&1
```

## 4.1 Currency

All database amounts are in Toman. `ZarinpalGateway` converts to Rial (x10) for Zarinpal v4 on both request and verify. Do not change `config/yazd.php` payment currency without updating the gateway.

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
- No `OTP_DEV_CODE`, `SMS_DRIVER=array` or `PAYMENT_GATEWAY=test` in `.env`.
- HTTPS on the whole site. Set `SESSION_SECURE_COOKIE=true` in `.env` if your host requires it.
- Remove or change the demo admin. Grant admin role only to real managers.
- Replace all demo courses, articles and pages before launch.
- Keep `storage/` and `bootstrap/cache/` writable, but not `world-writable` if the host allows a stricter mode.
- Verify that `public/.htaccess` is uploaded; it is hidden in some file managers.
- Configure real SMTP before enabling email notifications.

## 8. Known limitations

- Certificates are HTML pages with print styles. There is no PDF generator. The student or admin uses the browser print dialog to save a PDF.
- No automated browser tests were run in the build environment. Verify the theme switch, media player, and mobile menu once on the real host.
- No real SMS, payment or email flow was tested against live provider accounts. Those flows need real credentials and a sandbox or small live check after setup.
- The scheduler and queue need cron. Without cron, scheduled tasks do not run.
