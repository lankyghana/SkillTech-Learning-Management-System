# Cohort Management (#34)

**Date:** 7 December 2026
**State:** implemented on branch `feat/34-cohort-management` and submitted for review; not reviewed, merged or deployed.
**API:** `docs/API.md`, "Cohort management (#34)". **Tables:** `docs/database/ENROLMENT_MODEL.md` (#17).

## 1. Starting point

#17 had added the `cohorts` and `cohort_course` tables, `enrollments.cohort_id`, the `Cohort` model and its relationships. There was no endpoint, rule, validation, audit event or screen.

## 2. What this adds

- **Service** `App\Services\Admin\CohortAdministration`: create, edit, activate, archive, add and remove courses, add and remove enrolments.
- **API:** ten `admin.manage` routes, listed in `config/rbac.php`; `cohort` and a `cohort_id` filter on the administrator enrolment endpoints.
- **Admin Portal:** `/admin/cohorts` (list with Current, Active, Draft, Archived and All) and `/admin/cohorts/:id` (edit, activate, archive, courses, enrolments). Reached from "Cohorts & courses". The enrolment page shows and links its cohort.

## 3. Rules

| Rule | Reason |
|---|---|
| Draft → active → archived; a draft may be archived directly | The states of #17 |
| An archived cohort is read-only and cannot be brought back | It is the history of that intake; #34 asks for no restore |
| No cohort delete | Archiving must not remove enrolments or related records |
| An enrolment joins only a cohort that offers its course, and only one cohort | Prevents associations that contradict each other |
| A course stays while any enrolment of the cohort is for it, including withdrawn and completed ones | Same |
| Only `enrollments.cohort_id` changes | Academic and financial records are untouched |
| Codes are stored in upper case and unique | Same result on SQLite and MySQL |

Each change locks the cohort row first, so an archive, a course removal and an enrolment joining the same cohort run one after another. Enrolment rows are then locked in id order.

## 4. Acceptance criteria

| #34 criterion | How | Checked by |
|---|---|---|
| Create, edit, activate and archive work from the Admin Portal | The two pages above | Frontend tests; a full run in headless Chrome against a local API |
| An archived cohort leaves active listings but stays retrievable | The default list is draft and active; `status=archived`, `status=all` and the detail endpoint return it | `CohortManagementTest`, browser run |
| Courses and enrolments can be associated with a cohort | Course and enrolment endpoints and the cohort page | `CohortManagementTest`, `CohortConcurrencyTest`, browser run |
| Cohort actions are audited | The events listed in `docs/API.md`, written in the same transaction as the change | `CohortManagementTest` |

## 5. Verification (8 December 2026, local, on `main` at `43b7be4`)

| Check | Result |
|---|---|
| `CohortManagementTest` | 12 tests, 203 assertions, passed |
| Full backend suite (SQLite) | 892 tests, 5 failures, all in `ProposedRetentionMigrationTest`; the same 5 fail on `main` |
| All concurrency tests (MySQL 8.4) | 82 tests, 643 assertions, passed (6 are `CohortConcurrencyTest`) |
| Frontend tests | 49 files, 503 tests, passed |
| `tsc --noEmit` | no errors |
| ESLint on changed files | no findings, with `jsx-a11y` left out because the plugin is not installed locally |
| Pint on changed PHP files | only `routes/api.php`, with import findings it already had |
| Production build to a temporary folder | succeeded |

The headless Chrome run in section 4 was made on 7 December and not repeated.

Not run: MariaDB, CI, anything against production.

## 6. Deployment

1. **No new migration.** The #17 migrations `2026_12_05_000001` to `000006` must have run **before** this code is deployed: the existing administrator enrolment endpoints now read `cohorts` and `enrollments.cohort_id`. `000004` inserts instructor assignments; see `ENROLMENT_MODEL.md` §5.
2. Rebuild any cached routes and configuration (`routes/api.php` and `config/rbac.php` changed).
3. The committed frontend bundle in `backend/public/app` was not rebuilt, so the new screens do not appear on the live site until a verified build replaces it.
4. Rolling back is a code revert. Cohort rows and assignments stay in the database.

## 7. Not included

- Capacity limits, cohort pricing, restoring an archived cohort: not asked for by #34.
- Choosing a cohort while enrolling, moving an enrolment in one step, and a cohort filter on the enrolment list screen: #36.
- Cohort announcements: #40.
- Reporting payments by cohort on the dashboard.
- At most 100 enrolments are added per request, and enrolments of any status may be added.
- Deleting a course (possible only when it has no enrolments) also removes it from its cohorts, as the #17 foreign key specifies; that removal is not audited as a cohort event.
