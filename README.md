# Yazd Zaban | یزد زبان

An English learning platform for Persian speakers (levels B1–C2). Built with Laravel 13, Blade, plain CSS and vanilla JavaScript. It has no Vite step and no paid services, so it runs on shared hosting.

## Features

- Public site: home, courses, resources, blog, free discussion sessions, classes, community, placement test, about, contact, FAQ and footer pages.
- Persian (RTL) and English (LTR). Default is Persian.
- Three themes: light, dark and brand. The choice is saved in the browser and in the session.
- Login with mobile number and one-time code (OTP). Codes are hashed, expire, have attempt limits, resend cooldown and rate limits.
- Student area: dashboard, learning with progress rules, exercises, writing and speaking submissions, vocabulary with spaced repetition (Leitner boxes), bookings, orders, certificates, notifications, messages, quizzes and profile.
- Teacher area: courses, lessons, sessions, submissions grading, schedule and availability.
- Admin panel: dashboard, courses/chapters/lessons, media library, settings with feature flags, moderation, orders and refunds, newsletter, audit logs, certificates, contact messages, and generic CRUD for 15 content resources.
- Payment: provider-independent interface. Real Zarinpal driver and a `test` gateway that works only in the testing environment. When no gateway is configured, orders stay pending; no fake payment is recorded.
- SMS: `null` driver (safe default) and Kavenegar driver.
- Certificates: HTML page with a print view. There is no PDF library.

## Requirements

- PHP 8.3 or newer with `pdo_sqlite` (or `pdo_mysql`), `mbstring`, `intl`, `gd`, `zip`, `fileinfo`.
- Composer 2.
- No Node.js is needed for runtime.

## Local setup

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed --force
php artisan serve
```

Then open http://127.0.0.1:8000.

You can also run `composer setup`. It does the same steps.

## Demo data and login

`php artisan db:seed` creates demo content and three users with no password. They log in with a mobile number and OTP:

| Role    | Name         | Mobile number |
|---------|--------------|---------------|
| Admin   | Admin demo   | 09120000000   |
| Teacher | Teacher demo | 09120000001   |
| Student | Student demo | 09120000002   |

In local development, `OTP_DEV_CODE=123456` in `.env` lets you log in with the fixed code `123456`. The fixed code is ignored unless `APP_ENV` is `local` or `testing`. Never set `OTP_DEV_CODE` in production.

All seeded content is demo content. It is marked as demo in the footer note and in page text, and must be replaced before launch.

Login codes and emails are written to the log file in local mode. No real SMS or email is sent.

## Themes and language

- Theme: the header switch sends `POST /theme` and stores the value in `localStorage` under `yz-theme`.
- Language: `/locale/fa` and `/locale/en` switch the language.
- Brand colors and other public settings are changed in the admin panel under Settings.

## Security

- Authorization is enforced on the server in controllers, middleware and route groups.
- OTP codes are stored hashed. They have a time limit, a maximum number of attempts, resend cooldown and per-phone/IP rate limits.
- All forms use CSRF tokens. Uploads are checked by extension and detected MIME type.
- Payment callbacks are idempotent and bound to the order authority.
- Audit logs record admin actions without secrets.

## Testing

```bash
php artisan test
./vendor/bin/pint --test
```

The test suite uses an in-memory SQLite database and the `array` SMS driver. It covers public pages, OTP auth, access control, learning and progress, exercises and vocabulary, bookings, payments, community and newsletter, admin CRUD, settings, media uploads, profile and messaging.

## Limitations

- No browser end-to-end tests were run. Chromium was not available in the build environment. UI is checked by feature tests that render every page, not by a real browser.
- No automated test checks JavaScript interactions (theme toggle animation, media player). Feature tests cover the server side of theme and progress.
- Certificates are HTML pages with print styles. Printing to PDF uses the browser print dialog.
- Seeded courses, articles, resources and social links are demo data.
- Payment and SMS need real credentials to work in production. See [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).

## Structure

- `app/Http/Controllers` — public, student, teacher and admin controllers.
- `app/Http/Controllers/Admin/CrudController.php` — shared base for admin CRUD resources.
- `app/Services` — OTP, SMS, payment (with gateway drivers), media, enrollment, progress, vocabulary, bookings, certificates, notifications, audit.
- `config/yazd.php` — feature list, OTP, SMS, payment and upload settings.
- `resources/views` — Blade views for all areas.
- `public/css/app.css`, `public/js/app.js` — assets without a build step.
- `database/seeders/DatabaseSeeder.php` — idempotent demo data seeder.
- `tests/Feature` — feature tests.

## Deployment

See [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) for shared hosting, environment variables, MySQL, cron, backups and security checklist.
