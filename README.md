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

## First administrator in production

The seeder never creates demo users in production. To create the first administrator, run:

```bash
php artisan admin:create 09xxxxxxxxx --name="Administrator"
```

The account logs in with OTP (no default password). Use `--force` only to promote an existing account.

## Security

- Authorization is enforced on the server in controllers, middleware and route groups.
- Paid resources need an active enrollment in the linked course (admins and the course teacher can also access). Paid resources without a course are admin-only. Unauthorized visitors see only the title, summary and purchase/enrollment link; paid body text, media URLs and downloads are hidden. Paid course exercises need enrollment; exercises in unpublished courses are hidden. Admin resource forms include a course selector.
- Private files (resources, lesson attachments, submissions, media) use the private `local` disk and are served only through authorized controllers. Paid resources and lesson attachments have no public-disk fallback. Audio, video and documents uploaded in the media library default to private. Migrations `2026_01_01_001200` and `2026_01_01_001400` copy legacy public paid files to private storage, verify both copies with SHA-256 and remove the public original only after a verified match. A hash conflict or unreadable file is kept and logged for manual review; the pass is repeatable.
- Direct lesson, progress and attachment routes check the `courses` feature flag, course publication and enrollment. Admin and the course teacher may preview unpublished courses; other teachers may not.
- Archived courses stay accessible to students with active enrollment. Draft and unpublished courses stay hidden. New purchases and public catalog access stop when a course is archived.
- Repurchasing a course starts a new study cycle without deleting old progress or exercise attempts. Revoked certificates stay in history; a new issuance creates a new row and code, and old revoked codes never verify again.
- Exercise pages never start an attempt on GET. Starting an attempt requires an explicit POST with locks on the exercise and user row. Submissions for standalone exercises are visible and gradable only to the creating teacher or an administrator; regrades keep a score history.
- Newsletter unsubscribe links change state only after a POST confirmation. Community duplicate reports are blocked by a unique open-report key. Message lists are paginated and mark visible messages as read.
- Paid lesson PDF iframes are allowed only for known HTTPS embed hosts and run with a sandbox. Other links open as plain links.
- Lesson progress is computed on the server. A report can add only the elapsed wall-clock time plus a small grace window; seeking adds nothing.
- All prices are stored in Toman. Zarinpal v4 always receives Rial (Toman x 10), converted only inside `ZarinpalGateway` on request and verify. The gateway rejects any configured currency other than IRR instead of sending a mismatched amount.
- Orders have an explicit state machine. Only `pending` orders are payable. Paid, refunded, cancelled and expired orders cannot be restarted; zero-value orders also check status and expiry before they become paid.
- Every payment attempt is its own `Payment` row with its own authority. Initialization is serialized per order; a second active attempt is rejected. Callback verification claims the attempt in a short transaction, calls the provider outside row locks, then re-checks the order and entitlement before activation. Duplicate callbacks are idempotent.
- A verified late or duplicate payment is never discarded: it is stored as `reconciliation_required`, administrators are notified, and no expired or cancelled booking/course is activated. Activation never creates a missing booking or reactivates a cancelled hold. A payment in `verifying` or verified/reconciliation state is never cancelled by expiry or booking cancellation; a successful provider result is recorded even if the order changed concurrently.
- Coupons are reserved for pending orders and counted only after successful payment. Reservations expire with the order. Cancelling a pending booking also cancels its order and open payment attempts and releases the coupon reservation and seat hold.
- Refunds use a strict state machine (`requested`, `approved`, `processing`, `processed`, `rejected`, `failed`). Outstanding requests reserve refundable amount, so concurrent or repeated requests cannot exceed the paid total. Processed refunds cannot move backwards. Partial refunds keep access; full processed refunds revoke enrollment, clear old completion and revoke certificates. Money is still returned manually in the gateway panel.
- Exercises: attempts belong to one user and one exercise; finalized and graded attempts are immutable. Time limits and randomized question order are bound to the attempt on the server. Answer payloads are validated for unknown IDs, scalar values and length. Manual attempts do not satisfy course completion before a teacher or administrator grades them; grading is available in the teacher panel at `/teacher/exercise-attempts`. The 60% passing threshold applies only to graded attempts. Pending manual results hide answer keys and explanations.
- Courses without a course teacher and all exercise attempts follow the documented rule: a course teacher, the exercise creator (if a teacher) or an administrator may grade.
- Scheduling checks and writes share one transaction with a locked teacher row. Only published, non-cancelled records block a calendar. Capacity cannot be reduced below occupied seats, and records with bookings or payment history cannot be moved, unpublished or deleted.
- Courses with enrollments, orders, payments, submissions, attempts, certificates, protected resources or progress are archived instead of hard-deleted. Class slots and discussions with booking, record or payment history cannot be deleted.
- Phone number changes need an OTP sent to the new number.
- The last active administrator cannot be deleted, deactivated or demoted. The check locks active administrator rows in one transaction. Users with orders cannot be deleted.
- OTP codes are stored hashed and consumed atomically with a row lock. Verification limits are never cleared after a successful login, and the hourly send quota is not reset by login. Per-phone and per-IP send/verify limits, resend cooldown and maximum attempts apply.
- `registration_open` controls new account creation after OTP proof. Existing users can still log in while registration is closed. The phone number is not disclosed before OTP verification.
- All forms use CSRF tokens. Uploads are checked by extension and detected MIME type.
- The service worker (cache `yz-shell-v3`) uses a positive public-cache policy: it caches a response only when the server sends `X-Public-Cache: 1`. Anonymous public HTML pages receive that marker. Every authenticated or personalized response receives `X-Private-Response: 1` and `Cache-Control: private, no-store`, and is never cached. Old caches are deleted on activation.
- Certificate issuance and printing require the `certificates` feature flag; historical public verification remains available. A revoked certificate is never revived: after a repurchase and fresh completion, a new code is issued and the old revoked code stays invalid.
- Security headers (nosniff, frame options, referrer policy, permissions policy, HSTS, CSP in production) are added by middleware.
- Audit logs record admin actions without secrets.

## Testing

```bash
php artisan test
./vendor/bin/pint --test
```

The test suite uses an in-memory SQLite database and the `array` SMS driver. It covers public pages, OTP auth, access control, learning and progress, exercises and vocabulary, bookings and waitlists, payments and payment attempts, Zarinpal currency conversion, coupons and reservations, refunds, paid resources and exercises, phone change OTP, last-admin lockout, scheduling conflicts, timezone conversion, community moderation and reports, admin CRUD, settings, media uploads, profile and messaging.

## Scheduler

Add this cron entry on shared hosting: `* * * * * php /path/to/artisan schedule:run >> /dev/null 2>&1`.

It runs `orders:expire` every minute (expires unpaid orders, releases seat and coupon holds, promotes waitlists) and `otp:prune` daily. Notifications are sent synchronously, so a queue worker is not required.

## Limitations

- No browser end-to-end tests were run. Chromium/Playwright was not available in the build environment. UI is checked by feature tests that render every page, not by a real browser. No automated test exercises clicking through the PWA account-switch scenario in a real browser.
- MySQL/MariaDB was not installed in the build environment. Concurrency protections are implemented with transactions, row locks and database-backed cache locks, but were only exercised on SQLite in the automated suite.
- No automated test checks JavaScript interactions (theme toggle animation, media player). Feature tests cover the server side of theme and progress.
- Legacy paid resource files are copied to private storage by migration. The public original is removed only after a matching SHA-256 check. Conflicting or unreadable files stay in place and are logged for manual review. Run `php artisan migrate --force` and check the log for `media.privatize_*` entries.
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
