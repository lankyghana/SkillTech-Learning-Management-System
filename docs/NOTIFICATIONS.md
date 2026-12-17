# Notifications (SYS-05, #7)

One notification service serves the student, instructor and administrator portals. Portal features build on it (#60 students, #76 instructors, #49 payment reminders); they do not add their own tables, endpoints or bells.

## The record

Laravel's standard `notifications` table ([DB_DESIGN §8](./database/DB_DESIGN.md)).

| Need | Stored as |
| --- | --- |
| Recipient | `notifiable_type` / `notifiable_id` (a user) |
| Type | `type`: one of the event names below |
| Subject entity | `data.subject`: `{ "type": "course", "id": "…" }`, or `null` |
| Payload | `data.title`, `data.body`, `data.link` (a path inside the application) |
| Read state | `read_at` |
| Created time | `created_at` |

Dismissing removes the row. Deleting a user removes their notifications. Nothing expires them otherwise.

## Events

The catalogue is `App\Support\Notifications\NotificationType`. **Raised today: `admin.message`, `announcement.published`, `session.scheduled`, the two payment events, `assignment.published`, `quiz.published`, `grade.released`, `submission.received`, `quiz.awaiting_review` and `enrollment.created`.** The rest are defined here for the issue named against each to wire up.

| Type | Raised when | Recipients | Roles allowed | Wired by |
| --- | --- | --- | --- | --- |
| `assignment.published` | An assignment is published for the first time (reopening a closed one does not repeat it) | Students with an active enrolment in that course | Student | #69 (done) |
| `quiz.published` | A quiz becomes available in a course | Students with an active enrolment in that course | Student | #60 (done). Sent when a quiz is first published; publishing it again after a return to draft does not repeat it |
| `grade.released` | A grade is released, or a released grade is amended; a quiz result becomes final and visible, or a visible one is corrected | The student whose work was graded | Student | #71, #73 (done) |
| `announcement.published` | An announcement goes live | The announcement's audience (everyone, students, instructors, one course or one cohort) | Student, instructor, admin | #40 (done) |
| `payment.due_soon` | An installment is approaching its due date, or course access is about to pause | The student who owes it | Student | #49 (done) |
| `payment.overdue` | An installment is past its due date and grace period | The student who owes it | Student | #49 (done) |
| `submission.received` | A student submits or resubmits work | Instructors currently assigned to the course | Instructor | #76 (done) |
| `quiz.awaiting_review` | A quiz attempt ends with questions that need an instructor | Instructors currently assigned to the course | Instructor | #73, #76 (done) |
| `enrollment.created` | A student joins a course (a first payment, or an administrator enrols them) | Instructors currently assigned to the course | Instructor | #76 (done) |
| `course.assigned` | An administrator assigns an instructor to a course | That instructor | Instructor | #76 |
| `payment.review_required` | A payment is flagged for a person to check | Administrators | Admin | Not yet assigned to an issue |
| `session.scheduled` | An administrator schedules a live session, changes its time, length or link, or cancels it | Students with an enrolment in that course that is not withdrawn | Student | Session scheduling (done) |
| `admin.message` | An administrator writes to one account | That account | Student, instructor, admin | #7 (done) |

### Instructor notifications and large classes (#76)

An instructor is told about three kinds of course activity: `submission.received`, `quiz.awaiting_review` and `enrollment.created`. A class of 200 handing in on the same night must not become 200 notifications, so these three are **aggregated**:

- While an instructor has an *unread* notification of one of these types about the same assignment, quiz or course, a new event is added to it instead of creating another. Its `count` goes up, its wording becomes "12 new submissions: Essay", and it moves back to the top of the list.
- Once the instructor reads it, the next event starts a fresh notification, so the unread count always means "something new since you last looked".
- An aggregated update is not emailed again; only the first notification of a group is.
- Only instructors with a *current* assignment to the course are told. The notification carries the course id, and an instructor reads these three types only for courses they teach now, so nothing about a course they no longer teach is shown after the assignment ends.
- Each carries the student's name and nothing about their payments.

A recipient whose role is not allowed for a type is skipped. Reading is narrowed the same way, so an account that changes role no longer sees what was addressed to its old one.

The administrator bell also shows "Needs attention" counts (overdue installments, payment records that disagree). Those are live figures, not notifications: they are not stored and cannot be marked as read.

## Raising a notification

```php
use App\Support\Notifications\NotificationType;
use App\Support\Notifications\Notifier;

Notifier::send(
    $student,                     // one user or a collection
    NotificationType::GradeReleased,
    'Your grade is ready',
    'CSS Grid exercise',
    subject: $submission,
    link: '/dashboard/assignments',
);
```

`send()` stores the notification after the surrounding database transaction commits, never for one that rolls back, and a delivery failure is reported rather than thrown. `send()` does not remember what it has already sent: a scheduled job (such as #49's reminders) must record that itself, because the recipient can dismiss a notification.

A link outside the application, or an empty title, is a programming error and throws at once.

`send()` writes one row per recipient within the current request. A large broadcast (an announcement to every student) should call it from a queued job.

## Payment reminders (PAY-10, #49)

`php artisan payments:send-reminders` runs daily at 07:00 UTC. Each message is both a notification and a `payment` notice on the student's account, so it appears in the bell, in the banner and on the Notices page. All of these stay readable while a course is paused.

### Schedule

| About | Sent | Stage |
| --- | --- | --- |
| An unpaid installment | 7 days before its due date | `before_7` |
| | 1 day before | `before_1` |
| | The first day after the grace period | `overdue` |
| | 7 and 14 days after that, then no more | `overdue_7`, `overdue_14` |
| The payment deadline (when course access pauses) | 7 days and 1 day before | `before_7`, `before_1` |

The days are set in `config/notifications.php` under `payment_reminders`.

- Overdue is decided by the same rule as the student's schedule and the administrators' overdue report (`InstallmentSchedule`). It does not read the stored `student_installments.status` column, which is kept by the overdue detection job (#46, [OVERDUE_DETECTION.md](./OVERDUE_DETECTION.md)); both apply the same rule, so they agree.
- Nothing is sent between the due date and the end of grace.
- **The warning before restriction follows `enrollments.payment_deadline`, not the installment dates**, because that is what pauses access today (#47). It states the whole outstanding balance.
- No warning is possible where the deadline had already passed when the balance arose (for example, enrolling after the course started), or where an administrator restricted access by hand.
- Enrolments without an installment schedule get the deadline warnings only.
- Nobody is told about a withdrawn enrolment or one with nothing outstanding.

### No repeats

`payment_reminders` records each stage sent for each installment and deadline, with a unique key. Dismissing a notification, running twice or re-issuing an identical schedule sends nothing again. A changed date or amount is a new subject. After missed runs only the latest stage reached is sent.

### Taking notices down

A notice is archived when its installment is paid, a later stage replaces it, the schedule changes, the enrolment is withdrawn or the balance reaches zero. A confirmed payment does this at once; other changes wait for the next run. A deadline warning also expires at the deadline. Archiving does not delete the notification in the bell. Amounts in a message are those at the time it was sent: a partial payment does not rewrite it.

### Deploying

1. Run the migrations `2026_12_08_000002_create_notifications_table` and `2026_12_08_000003_create_payment_reminders_table`. The notices and installment tables are needed too.
2. See what the first run would send: `php artisan payments:send-reminders --dry-run`. It includes everything already overdue.
3. Add the scheduler to the server's cron (on cPanel, under Cron Jobs), with the real path:

```
* * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
```

Without that entry no reminder is sent.

## Endpoints

All need a signed-in account and act only on that account's own notifications; another account's id answers `404`. Permission `notification.self` ([RBAC](./RBAC.md)).

| Method and path | Does |
| --- | --- |
| `GET /api/notifications` | Newest first. Query: `unread=1`, `per_page` (1–50, default 20), `cursor`. Returns `data[]` and `meta.next_cursor` (`null` on the last page). |
| `GET /api/notifications/unread-count` | `{ "data": { "unread": 3 } }`, without reading the list. |
| `POST /api/notifications/{id}/read` | Marks one as read and returns it. The first read time is kept. |
| `POST /api/notifications/read-all` | Marks all as read. Returns `data.updated`. |
| `DELETE /api/notifications/{id}` | Dismisses it. `204`. |
| `POST /api/admin/notifications` | Administrators only (`admin.manage`). Body: `user_id`, `title` (150), optional `body` (2000), optional `link` (a path). `201`, audited as `notification.sent`. |

Each item is `id`, `type`, `title`, `body`, `link`, `subject`, `read_at`, `created_at`.

## Frontend

`src/components/notifications/NotificationBell.tsx` is the indicator and list used by all three portal top bars, with `useNotifications` for its data and `src/services/notifications.ts` for the calls. The unread count is read when the portal opens, every minute, and when the window regains focus; the list is read only when it is opened.

## Announcements (#40)

`App\Services\AnnouncementDelivery` holds both the recipient rule and the student dashboard rule.

| Audience | Notified | On a student's dashboard |
| --- | --- | --- |
| `platform` | Every active account | Every student |
| `students`, `instructors` | Active accounts with that role | Students only for `students` |
| `cohort` | Students with an active or completed enrolment in the cohort | The same students |
| `course` | Such students of the course, and its current instructors | The same students |

An active account is one that can use the platform now: not suspended or otherwise restricted, and for a student also `active` with an active enrolment.

- Publishing delivers at once, within the request. A future `publish_at` is delivered by `php artisan announcements:deliver`, scheduled every five minutes, which also retries a delivery that failed.
- Each announcement is delivered once (`announcements.notified_at`). Someone who joins the audience later sees it on the dashboard but gets no notification. Someone who leaves it keeps the notification already sent.
- **Editing** rewrites the delivered notifications. Read state is kept and dismissed ones do not return.
- **Unpublishing or archiving** removes them. Publishing again delivers afresh, as unread.
- **Expiry** takes it off the dashboard only.

### Deploying

Run the migrations `2026_12_08_000002_create_notifications_table` and `2026_12_08_000004_add_notified_at_to_announcements_table` with the release: without the second, announcements cannot be unpublished or archived. For scheduled announcements the server's cron must run `php artisan schedule:run` every minute (on cPanel, under Cron Jobs):

```
* * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
```

## Email

Off by default. With `NOTIFICATIONS_MAIL_ENABLED=true` each new notification is also queued as an email through Laravel Mail. It needs a working mailer and a running queue worker (`php artisan queue:work`). Restricted accounts are not emailed. There are no per-user email preferences.

## Decision: no realtime delivery (8 December 2026)

The PRD mentions Laravel WebSockets or Pusher; #7 makes realtime optional. **Not implemented.** The portals poll the unread count once a minute.

- Production is cPanel shared hosting, where a long-running WebSocket server is not part of the current deployment, and a hosted service such as Pusher adds a paid external dependency and secrets.
- None of the defined events needs to arrive within seconds.

Revisit if a feature such as live messaging needs it. Broadcasting can be added inside `Notifier::create()` without changing the record or the endpoints.

## Deployment

Run the migration `2026_12_08_000002_create_notifications_table` with the release. Until it has run, the notification endpoints and user deletion fail; events that call `send()` carry on and report the error.
