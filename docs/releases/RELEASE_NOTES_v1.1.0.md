# Release Notes — v1.1.0

**Release Date:** 2026-12-18  
**Git Tag / Commit:** `v1.1.0` (`f0a96fa`)  
**Published by:** `lankyghana` as the [GitHub release `v1.1.0`](https://github.com/lankyghana/SkillTech-Learning-Management-System/releases/tag/v1.1.0)  
**Release Owner (CM-08):** Member 2  
**Documentation Owner (DOC-07):** Member 8

> This is a verbatim copy of the GitHub release text, kept in the repository so every release has its notes beside the code. Process notes added afterwards are in the last section.

## Summary

The release after the `v1.0.0` baseline. It covers 100 merged pull requests (#116 to #212) and turns the baseline into three working portals: students, instructors and administrators.

### Admin portal
- Dashboard with live metrics, user search and detail, role assignment, and an audit log of administrative actions.
- Cohorts and course management, course instructors, and curriculum editing (modules and lessons).
- Enrolments, payments and installment plans; payment review, refunds and reconciliation; discount codes; platform settings and payment gateway settings.
- Announcements, account notices and account restrictions (apply, override, release) with automated payment reminders and overdue detection.

### Instructor portal
- Own courses, curriculum, assignments, quizzes and quiz marking, roster, announcements and profile, with a hard boundary so an instructor only reaches their own courses.

### Student portal
- Redesigned portal: dashboard, my courses, course details, lessons with progress, live sessions, resources, assignments and submissions, quizzes, results, certificates, fees and installments, notices, notifications and profile.
- A restricted account keeps access to fees and notices while course content is paused.
- New lesson page with formatted text and one YouTube video per lesson (#212).

### Payments and enrolment
- Course pricing policy, free courses, installment schedules, payment allocation and balances, refunds, and a gateway layer that is independent of the provider for webhooks.
- Financial integrity rules enforced in the database and in code.

### Public website
- Website redesign, with new courses from admin showing on the home page, instructor names and the course picture on the course page, and a hero that fits the first screen on desktop and phones.

### Speed and reliability
- Admin payment lists no longer run a query per row; the first screen of every page now waits less (page code starts downloading while sign-in is checked, skeletons inside the portals, no blank spinner); the public course list can be cached by the browser for 20 seconds (#210, #212).
- Polling pauses in hidden tabs, a database-backed queue worker, a scheduler that works without `proc_open`, and re-runnable migrations.

### Security, quality and documentation
- Role-based access control with tests that every protected route refuses the wrong roles, secure file uploads, and security and regression test suites.
- An API contract with drift checks, architecture and coding standards, a code review checklist, definition of done, a performance review and a debt register.

### Upgrading from v1.0.0
- Run all pending migrations (`php artisan migrate`). The last one, `2026_12_18_000003_add_video_to_course_lessons_table`, adds the lesson video columns and must run before or with the code.
- The frontend is served from the committed bundle in `backend/public/app`; copy it to `public_html/app` (see `docs/DEPLOYMENT.md`).
- Clear and rebuild the Laravel caches after deploying.

**Full list of changes:** https://github.com/lankyghana/SkillTech-Learning-Management-System/compare/v1.0.0...v1.1.0


## Release process notes (added 25 December 2026, #107)

- This release was made before the release procedure in [`../RELEASE_PROCESS.md`](../RELEASE_PROCESS.md) existed.
- **No CI evidence exists for the tagged commit.** GitHub Actions did not run any job from 8 December 2026 onwards (account billing lock; see [`../DEPLOYMENT.md`](../DEPLOYMENT.md), Step 7), so the pull requests in this release that were merged from that date had no automated checks. Runs before 8 December were not reviewed for this note.
- No acceptance (#85) or release-validation (#92) record is linked to it, and the root `package.json` version was not bumped from `1.0.0`; it is corrected to `1.1.0` under #107.
