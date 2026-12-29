# Yazd Zaban | یزد زبان

An English learning platform for Persian speakers (levels B1–C2). Built with Laravel 13, Blade, plain CSS and vanilla JavaScript. It has no Vite step and no paid services, so it runs on shared hosting.

## Features

- Public site: home, courses, resources, blog, free discussion sessions, classes, community, placement test, about, contact, FAQ and footer pages.
- Persian (RTL) and English (LTR). Default is Persian.
- Three themes: light, dark and brand. The choice is saved in the browser and in the session.
- Login with mobile number and one-time code (OTP). Codes are hashed, expire, have attempt limits, resend cooldown and rate limits. The OTP and an encrypted delivery payload are saved before the SMS is sent; failed deliveries are retried with bounded backoff.
- Student area: dashboard, learning with progress rules, exercises, writing and speaking submissions, vocabulary with spaced repetition (Leitner boxes), bookings, orders, certificates, notifications, messages, quizzes and profile.
- Teacher area: courses, lessons, sessions, submissions grading, schedule and availability.
- Admin panel: dashboard, courses/chapters/lessons, media library, settings with feature flags, moderation, orders and refunds, newsletter, audit logs, certificates, contact messages, and generic CRUD for 15 content resources.
- Payment: provider-independent interface. Real Zarinpal driver and a `test` gateway that works only in the testing environment. When no gateway is configured, orders stay pending; no fake payment is recorded.
- SMS: `null` driver (safe default) and Kavenegar driver.
- Certificates: HTML page with a print view. There is no PDF library. Certificates belong to enrollment cycles; one certificate per cycle, and a revoked certificate cannot be reissued in the same cycle.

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
- Private files (resources, lesson attachments, submissions, media) use the private `local` disk and are served only through authorized controllers. Lesson, exercise and question media go through the centralized `/media/protected/{type}/{id}/{field}` route, which checks entitlement on every request and supports HTTP Range/206 responses with `private, no-store` headers. Paid resources and lesson attachments have no public-disk fallback. Audio, video and documents uploaded in the media library default to private. Migrations `2026_01_01_001200` and `2026_01_01_001400` copy legacy public paid files to private storage, verify both copies with SHA-256 and remove the public original only after a verified match. A hash conflict or unresolved reference stops the migration with an error; run `php artisan media:privatize --dry-run` to inspect issues, resolve them, then migrate again. The pass is repeatable.
- Direct lesson, progress and attachment routes check the `courses` feature flag, course publication and enrollment. Admin and the course teacher may preview unpublished courses; other teachers may not.
- Archived courses stay accessible to students with active enrollment. Draft and unpublished courses stay hidden. New purchases and public catalog access stop when a course is archived.
- Enrollment cycles are stored in `enrollment_cycles` with `cycle_id` on progress, attempts and certificates. Repurchasing or reactivating a revoked enrollment starts a new cycle without deleting old progress or exercise attempts. Old cycles cannot complete or issue certificates again. Preview progress is stored with `cycle_id = null` and never counts toward a later cycle. Revoked certificates stay in history and are not reissued in the same cycle; a new completed cycle creates a new row and code, and old revoked codes never verify again.
- Exercise pages never start an attempt on GET. Starting an attempt requires an explicit POST with locks on the exercise and user row. Every attempt stores an immutable question snapshot, exercise snapshot and content version; grading and results use the snapshot, so later edits do not change an in-progress or finished attempt. Submissions require the `attempt_id`; a repeated submit returns the original finalized attempt idempotently. Questions and exercises with learner attempts cannot be moved to another exercise/course/lesson. Question types are validated separately (multiple choice answers must be in options; true/false is normalized). Submissions for standalone exercises are visible and gradable only to the creating teacher or an administrator; regrades keep a score history.
- Newsletter unsubscribe links change state only after a POST confirmation. Community duplicate reports are blocked by a unique open-report key. Message lists are paginated and mark visible messages as read.
- Paid lesson PDF iframes are allowed only for known HTTPS embed hosts and run with a sandbox. Other links open as plain links. Protected media privatization runs in bounded 200-row chunks and updates `media_assets.disk/path` after a verified move. Deleting a media asset refuses a path shared by another record or still referenced by content/snapshots, and keeps the database row if physical deletion fails.
- Enrollment cycles store an immutable curriculum snapshot (lesson IDs, lesson durations, published exercise IDs, completion policy, watch threshold, certificate policy). Adding or removing lessons or changing completion settings affects new cycles only. Lessons referenced by a cycle snapshot cannot be deleted. Course/lesson ordering and deletion lock the course first. Exercise compatibility is validated before publish; moving a question increments both source and target content versions.
- Lesson progress is computed on the server. The first report in a cycle gets a single small grace value; every later report can add only the server wall-clock time elapsed since the previous report, so fast repeated or forged reports cannot accumulate credit. Seeking adds nothing. Video/audio lessons need a positive duration to auto-complete and are checked against the completion watch percentage. The progress endpoint is rate limited to 30 requests per minute per user/IP.
- All prices are stored in Toman. Zarinpal v4 always receives Rial (Toman x 10), converted only inside `ZarinpalGateway` on request and verify. The gateway rejects any configured currency other than IRR instead of sending a mismatched amount.
- Orders have an explicit state machine. Only `pending` orders are payable. Paid, refunded, cancelled and expired orders cannot be restarted; zero-value orders also check status and expiry before they become paid.
- Every payment attempt is its own `Payment` row with its own authority. Initialization is serialized per order; a second active attempt is rejected. Callback verification claims a time-limited lease (`verification_started_at`, `verification_attempts`, `verification_next_attempt_at`, `verification_lease_expires_at`) in a short transaction, calls the provider outside row locks, then re-checks the exact payment, order and entitlement before activation. Duplicate callbacks during an active lease see `verifying` and do not verify twice. The scheduled `payments:recover` command retries expired leases with bounded attempts and moves exhausted attempts to `reconciliation_required` with an administrator notification. Database work follows one documented global lock order: user rows → catalog/schedule item → orders → payments (ascending id) → refunds/coupons/reservations → booking holds → enrollments/cycles → progress/attempts/certificates. The callback returns an exact `CallbackResult` so the controller always reports the payment matching the callback authority.
- A verified late or duplicate payment is never discarded: it is stored as `reconciliation_required`, administrators are notified, and no expired or cancelled booking/course is activated. Activation never creates a missing booking or reactivates a cancelled hold. A payment in `verifying` or verified/reconciliation state is never cancelled by expiry or booking cancellation; a successful provider result is recorded even if the order changed concurrently.
- An unresolved `reconciliation_required` payment blocks every new payment attempt for that order, including direct `POST /orders/{order}/pay`. An untrusted non-OK browser callback no longer fails the payment or consumes verification retries: the service asks the provider API and reverts to the prior state when the provider does not confirm. Verification leases use a monotonic fencing token so a stale worker cannot overwrite a newer lease. Administrators resolve reconciliation on the admin order page with `verify` (provider API only) or `release` (only when the provider has not verified the payment); each decision stores the admin, reason and time in the audit log.
- Paid lesson, resource, exercise and question media cannot use public external URLs. Admin validation rejects external URLs for paid content, and student views hide any legacy external URL on paid content. Free previews and free resources may keep documented public external media. Protected media streams return correct empty-file and HEAD responses, reject invalid or multi-range requests, and send `private, no-store`.
- Coupons are reserved for pending orders and counted only after successful payment. Reservations expire with the order. Cancelling a pending booking also cancels its order and open payment attempts and releases the coupon reservation and seat hold.
- Refunds use a strict state machine (`requested`, `approved`, `processing`, `processed`, `rejected`, `failed`). Outstanding requests reserve refundable amount, so concurrent or repeated requests cannot exceed the paid total. Processed refunds cannot move backwards. Partial refunds keep access; full processed refunds revoke enrollment, clear old completion and revoke certificates. Money is still returned manually in the gateway panel.
- Exercises: attempts belong to one user and one exercise; finalized and graded attempts are immutable. Time limits and randomized question order are bound to the attempt on the server. Answer payloads are validated for unknown IDs, scalar values and length. Manual attempts do not satisfy course completion before a teacher or administrator grades them; grading is available in the teacher panel at `/teacher/exercise-attempts`. The 60% passing threshold applies only to graded attempts. Pending manual results hide answer keys and explanations.
- Courses without a course teacher and all exercise attempts follow the documented rule: a course teacher, the exercise creator (if a teacher) or an administrator may grade.
- Scheduling checks and writes share one transaction with a locked teacher row. Only published, non-cancelled records block a calendar. Capacity cannot be reduced below occupied seats, and records with bookings or payment history cannot be moved, unpublished or deleted.
- Courses with enrollments, orders, payments, submissions, attempts, certificates, protected resources or progress are archived instead of hard-deleted. Class slots and discussions with booking, record or payment history cannot be deleted.
- Phone number changes need an OTP sent to the new number.
- The last active administrator cannot be deleted, deactivated or demoted. The check locks active administrator rows in one transaction. Users with orders cannot be deleted.
- OTP codes are stored hashed with an encrypted delivery payload before any SMS call, so a database failure cannot leave the user with an unverifiable code. Delivery status, attempt count, last error and next retry time are stored on the row; `otp:deliver` retries pending/failed deliveries with bounded backoff and never logs the code. The send lock TTL (`OTP_LOCK_SECONDS`, default 60) exceeds the SMS timeout; IP and phone locks use a fixed order. OTP codes are consumed atomically with a row lock. Verification limits are never cleared after a successful login, and the hourly send quota is not reset by login. Per-phone and per-IP send/verify limits, resend cooldown and maximum attempts apply.
- `registration_open` controls new account creation after OTP proof. Existing users can still log in while registration is closed. The phone number is not disclosed before OTP verification.
- All forms use CSRF tokens. Uploads are checked by extension and detected MIME type.
- The service worker (cache `yz-shell-v5`) uses a positive public-cache policy: it caches a response only when the server sends `X-Public-Cache: 1`. Anonymous public HTML pages receive that marker. Every authenticated or personalized response receives `X-Private-Response: 1` and `Cache-Control: private, no-store`, and is never cached; `/media/protected` is treated as private. Shell assets are cached independently with `Promise.allSettled`, so one failed asset does not abort installation. The offline page is standalone static HTML with no CSRF token, user data or layout. Logout posts `CLEAR_CACHES` to the active service worker. Old caches are deleted on activation.
- OTP delivery claims are atomic with a claim token. Consumed or expired codes are never sent by retry jobs. Provider errors are sanitized before storage/logging so Kavenegar URLs and API keys are not persisted. If the first SMS send fails, the verification session and phone stay active and a later retry can deliver the stored code.
- Vocabulary authorization runs in the service: students cannot add words from private decks even with a direct word ID. Reviews lock the row, ignore submissions before `due_at`, and create one history row per due review. Concurrent duplicate adds return the existing entry.
- Message conversations open on the newest page and mark only visible messages read. Notification read uses POST. Placement grading uses one consistent active question set; placement results are private/no-store and only students receive an account-level CEFR update. Profile avatars and submission uploads clean up failed/orphan files; submission uploads are rate limited.
- Certificate issuance and printing require the `certificates` feature flag; historical public verification remains available. A revoked certificate is never revived: after a repurchase and fresh completion, a new code is issued and the old revoked code stays invalid.
- Security headers (nosniff, frame options, referrer policy, permissions policy, HSTS, CSP in production) are added by middleware. Production CSP uses a per-response nonce for inline scripts (`script-src 'self' 'nonce-…'`, no `unsafe-inline` for scripts); inline JSON-LD and the theme script carry the nonce, and the certificate print button uses an external listener.
- Audit logs record admin actions without secrets.

## Testing

```bash
php artisan test
./vendor/bin/pint --test
```

The test suite uses an in-memory SQLite database and the `array` SMS driver. It covers public pages, OTP auth and durable delivery/retry, access control, enrollment cycles and progress anti-cheat, exercises snapshots/attempts and vocabulary, bookings and waitlists, payments with leases/recovery/exact callbacks, Zarinpal currency conversion, coupons and reservations, refunds, protected media routing with Range, protected-file privatization and migration fail-safety, phone change OTP, last-admin lockout, scheduling conflicts, timezone conversion, community moderation/pagination and reports, admin CRUD, settings, media uploads, profile, notifications and messaging. Local SQLite run: `158 tests, 1015 assertions` (PHP 8.4). CI runs the same suite on PHP 8.3 and 8.4 with SQLite, PHP 8.3 and 8.4 with MySQL 8, and PHP 8.4 with MariaDB 10.11. Composer is locked with `config.platform.php = 8.3.6` so the lock stays installable on PHP 8.3. A Playwright Chromium workflow (`.github/workflows/browser.yml`) runs desktop, mobile, RTL/LTR, OTP login, student/teacher/admin and PWA smoke checks.

## Scheduler

Add this cron entry on shared hosting: `* * * * * php /path/to/artisan schedule:run >> /dev/null 2>&1`.

It runs `orders:expire` every minute (expires unpaid orders, releases seat and coupon holds, promotes waitlists), `payments:recover` every minute (retries expired verification leases and notifies admins on exhaustion), `otp:deliver` every minute (retries failed OTP SMS deliveries) and `otp:prune` daily. Notifications are sent synchronously, so a queue worker is not required.

## Limitations

- Browser end-to-end checks run in GitHub Actions with Playwright Chromium (`.github/workflows/browser.yml`). The local build environment has no browser, so the local agent cannot run them. Check the latest Actions run for the actual browser result. The browser smoke suite does not cover every admin form or the complete PWA account-switch/offline sequence.
- MySQL 8 and MariaDB 10.11 are tested in GitHub Actions with fresh migrations, seed and the full test suite (`.github/workflows/ci.yml`). A local MySQL/MariaDB server is not available in the build environment. True multi-connection concurrency races are protected by transactions, row locks and unique constraints, but are not exercised by a multi-process test in this repository.
- No automated test checks JavaScript interactions (theme toggle animation, media player, PWA logout in a real browser). Feature tests cover the server side of theme, progress, offline page and service-worker policy.
- Legacy paid resource files are copied to private storage by migration. The public original is removed only after a matching SHA-256 check. Conflicting, missing or unreadable references block the migration and are logged. Run `php artisan media:privatize --dry-run` to inspect them, resolve the files, then run `php artisan migrate --force`.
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
