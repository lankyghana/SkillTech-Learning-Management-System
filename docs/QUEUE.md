# Queue and the scheduler

Mail that does not need an answer in the request is queued: the enrolment confirmation (`EnrollmentConfirmed`) and the email copy of a notification (`PlatformNotificationMail`, only when `NOTIFICATIONS_MAIL_ENABLED=true`). With `QUEUE_CONNECTION=sync` they are sent inside the request, which holds a database connection while the mail server answers. On the production host that added to the MySQL "Too many connections" (1040) errors.

Not queued, on purpose: the admin activation email (`AdminInvitations`) and the email verification message (`EmailVerification`). Their callers report at once whether delivery worked (`admin.invitation_not_delivered`), so they are sent in the request.

## How it runs

The host has no long-running worker and disables `proc_open`, so the queue is worked from the scheduler:

- `php artisan queue:drain` runs `queue:work --stop-when-empty --max-time=25 --tries=3 --backoff=60` and returns. A run with nothing waiting costs a couple of queries and ends.
- It is scheduled every minute in `routes/console.php` as `queue:drain`, with `call()` (not `command()`), `withoutOverlapping(2)`, and a filter that skips it while `QUEUE_CONNECTION` is `sync`.
- It needs the cron job that is already installed: `php artisan schedule:run` every minute.

A queued mail is sent within about a minute. A job that fails is put back for a minute and tried three times in all; after that it stays in `failed_jobs`.

## Switching it on in production

1. Deploy this code (the `jobs`, `job_batches` and `failed_jobs` tables already exist from the first migration).
2. In `backend/.env` set `QUEUE_CONNECTION=database` and `MAIL_TIMEOUT=10`, then clear the cached config if it is cached: `php artisan config:clear` (or `config:cache` again).
3. Nothing else: the existing cron starts working the queue on its next minute.

To go back, set `QUEUE_CONNECTION=sync`. Jobs already waiting stay in the `jobs` table; set it back to `database` later and they are sent, or empty the table if they are no longer wanted.

## Looking after it

- Waiting: `SELECT COUNT(*) FROM jobs;` (should be near 0 within a minute or two).
- Failed: `php artisan queue:failed`. Send them again with `php artisan queue:retry all`; remove them with `php artisan queue:flush`.
- A failed enrolment confirmation is not retried by itself after the three tries: the enrolment is already marked as emailed (`confirmation_sent_at`). With `sync` a failure released that mark so a later verification tried again. Use `queue:retry` for these.
- `php artisan queue:restart` is not needed: no worker stays running, so every run uses the current code.

Tests: `tests/Feature/QueueDrainTest.php`, `tests/Feature/ScheduleTest.php`.
