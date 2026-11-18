# Release Notes - V2 (historical reconstruction)

> **Reconstructed historical snapshot - not an official release.** "V2" is an analyst label for the commit below. The only Git tag in the repository is the annotated `v1.0.0`, which points to `19bd7d3` (= V6); it was created on 2026-11-18, **after** this investigation, at the repository owner's request. None of V1-V5 carries a tag or a recorded release.
> Written retrospectively from Git objects only; nothing was built or executed.

| | |
|---|---|
| **Commit** | `0810cd19f1a2e553c8a30803cf3e0278089b8d4c` (`0810cd1`) |
| **Author date** | 2025-11-20 18:40:37 UTC, author `lankyghana` |
| **Subject** | docs: remove duplicate content from README |
| **Previous version** | V1 `c0fe1e1` (5 calendar days, 98 mainline commits, 4 active days) |
| **Next version** | V3 `ecff53f` (5 days later) |
| **Architecture** | React SPA + Supabase (BaaS) + Supabase edge functions - **last state before the Laravel rewrite** |

The commit is a documentation touch-up; it was chosen because it is the final state of the Supabase-era code.
The span's commit count is misleading: **89 of its 98 mainline commits are dated 2025-11-20** and are tiny per-file
commits (messages like "Updated Button.tsx: updated UI structure, ..." match the script `commit_each.sh`, which is itself
committed in `e105b30`).

## Snapshot metrics (see `metrics/VERSION_METRICS.csv`)

| Total LOC | Frontend | Backend (Supabase) | Other | Source files | Modules | Direct deps | Migrations | Test cases |
|---|---|---|---|---|---|---|---|---|
| 9,440 (+6,690 vs V1, +243%) | 8,073 | 1,104 | 263 | 114 (+59) | 30 (+14) | 31 (+6) | 3 | 1 (1 file, 14 LOC) |

## Features available (verified from `src/App.tsx`, page and service source)

Everything in V1, plus:

Instructor role and portal (`/instructor/...`) - **new**
* Instructor login (`/instructor-login`), admin login/registration (`/admin-login`, `/admin-register`), a `/creator` page.
* Instructor dashboard, course list/create/edit, **curriculum editor** (`/instructor/courses/:id/curriculum`) with
  sections and lessons, thumbnail preview/upload, `useCurriculum` and `useCourses` hooks, `services/instructor.ts`.
* Instructor routes for students, schedule and certificates re-use the *admin* `StudentManagement`,
  `ScheduleManagement` and `CertificateManagement` components (`App.tsx` lines 136-138) - they are not
  instructor-specific implementations.

Assignments (MVP, `cf2768e`) - **new**
* Student: assignment list and view/submit (`/dashboard/assignments`, `/dashboard/assignments/:id`).
* Instructor: list, create (`/instructor/assignments/new`), view submissions (`/instructor/assignments/:id`),
  `services/assignments.ts`. (The `GradeSubmissionModal` component first appears in V3; the V2 submissions page
  mentions "grade" once - the depth of grading support at V2 was not examined.)

Payments
* **Paystack inline checkout** is now implemented in `CourseDetails.tsx` (loads `js.paystack.co/v1/inline.js`,
  calls `PaystackPop.setup`) and verifies through the Supabase edge function `verify-paystack` (`80e3129`).

Admin / student refinements
* Admin dashboard uses server-side metrics (`useAdminMetrics` calls `rpc('admin_get_metrics')` and
  `rpc('admin_enrollments_by_month')`); larger `StudentManagement`, `CreateEditCourse`, `CourseManagement`.
* Student profile area split into card components with **avatar upload** (`8b5646d`; an `avatars` storage bucket is referenced);
  Supabase Storage is referenced in 4 files.
* Restyled landing page (7 `landing/*` section components), instructor/admin/dashboard layouts ("SaaS redesign",
  `bfd004d`), UI primitives (`Tabs`, `AnimatedMetricCard`, `CourseThumbnail`, `ResourcesTable`, `UpcomingSessionCard`).

Routes: 41 `path=` entries (+17); 35 page components (+13).

## New functionality since V1 (headline items, by commit)
| Commit | Date | Item (as evidenced by the diff) |
|---|---|---|
| `80e3129` | 2025-11-15 | Message says "resolve TS/ESLint errors", but the diff (21 files, +1,820) also adds the `verify-paystack` edge function (`.ts` and a 229-line `.js` twin), the analytics-RPC migration, `useAdminMetrics`, `docs/PAYMENT_SETUP.md` and large expansions of admin/student pages. **Commit message under-describes the content.** |
| `7f9a7b0` | 2025-11-17 | Instructor portal, curriculum editor, thumbnail preview/upload, `instructor.ts` service; first tests (`AdminRoute.test.tsx`, `CourseCatalog.test.tsx`), `vitest.config.ts`; two DB-rule migrations. 54 files, +4,819/−192. |
| `bfd004d` | 2025-11-17 | UI restyle for instructor/admin pages and micro-interactions. |
| `cf2768e` | 2025-11-18 | Assignments MVP (pages + `assignments.ts` service). |
| 2025-11-20 batch | 2025-11-20 | ~85 per-file commits: restyle of landing/layout/UI/admin/auth/student pages, `schema.sql` +239 lines, `database.ts` +1,107 lines, `scripts/typecheck.ts`, new `AdminPageHeader`, `config/app.ts`, README/CONTRIBUTING/LICENSE. |

## Backend
* Still no application server. Logic = Supabase Postgres + RLS policies + SQL functions/triggers + edge functions.
  `schema.sql` defines 5 functions and 11 triggers (e.g. `update_*_updated_at`, `on_auth_user_created`); the 3 migrations add 4 more
  functions (2 analytics RPCs, 2 trigger functions) and 2 triggers (single-admin, max-two-instructors).
* `supabase/schema.sql`: 14 tables (+4: `assignments, submissions, submission_files, grades`), 50 `CREATE POLICY` statements (+19).
* Edge functions: `final-save` (service-role insert/update of a course payload, per its header comment) and `verify-paystack`.
* `tools/test-verify-paystack.js` - a script for the verify function (lives under `tools/`, outside the test suite; not counted as a test).

## Frontend
* 99 `src/` files (+49) in 23 directories; 35 pages; `services/` now has `assignments.ts`, `instructor.ts`,
  `sessions.ts` besides `supabase.ts`; hooks `useAdminMetrics, useCourses, useCurriculum, useInView`.
* New guards: `InstructorRoute`, `ProtectedInstructorRoute`.
* `src/types/database.ts` grows to 1,252 non-blank lines - the **largest file in the repository at this version** -
  a hand-maintained mirror of the SQL schema.

## Database changes
Migrations folder introduced (`supabase/migrations/`, 3 files):
| File | Content (from the SQL) |
|---|---|
| `20251115_add_analytics_rpcs.sql` | `admin_get_metrics()` and `admin_enrollments_by_month(p_months)` functions |
| `20251116_add_single_admin_enforcement.sql` | trigger `enforce_single_admin` - "Only one admin account is allowed" |
| `20251117_add_max_two_instructors.sql` | trigger `enforce_max_two_instructors` |

Also: `schema.sql` was changed by `74b5224` (per message: "make payments/enrollments FK idempotent; optimize RLS policies; add
enrollments composite index"; 62 insertions/25 deletions across `schema.sql` and README), by `8b5646d` (118 changed lines;
per message "RLS/persistence fixes") and by `24f3805` (+239 lines).
**Schema/code drift (verified by text search):** `src/services/instructor.ts` queries tables `course_sections` and
`lessons`, and `src/services/sessions.ts` queries `notifications`; none of these tables is defined anywhere under
`supabase/` at this commit.

## Dependencies
* Added (all dev, +6): `vitest`, `jsdom`, `@testing-library/react`, `@testing-library/jest-dom`,
  `@testing-library/user-event`, `@types/dompurify`. No runtime dependency added or removed.
* `dompurify` is **imported** (`src/pages/instructor/Assignments.tsx`) but only its *types* package is declared -
  an undeclared direct dependency (it may be installed transitively; not verified). Same at V3-V6.
* Still declared but unreferenced: `date-fns`, `jspdf`, `recharts`. Lock file: 574 npm packages (+176).
* `package.json` gains `test`, `test:run` and `test:coverage` scripts.

## Bug fixes (evidence level in brackets)
* TS/ESLint errors resolved and admin update flows tightened - `80e3129` [message + large diff].
* `{}` → `Record<string, never>` in generated DB types to satisfy `ban-types` - `8a861a1` [diff verified, 3 lines].
* Profile avatar persistence and RLS fixes - `8b5646d` [message + diff: `authStore.ts`, `ProfileSettings.tsx`, `schema.sql`].
* Idempotent FK creation / RLS policy optimisation / composite index on enrollments - `74b5224` [message + `schema.sql` diff].
* Local working-tree deletions recorded before merge - `6d2797e` (3 files, 129 deleted lines, including `AdminRoute.test.tsx`) [diff].
* Many one-line "fix:"/"refactor:" labelled per-file commits on 2025-11-20: prefixes appear to be assigned by the commit script,
  and several (`+3/−3`) are import-path edits; treat the label as **unreliable**.

## Architectural changes
* Feature-oriented front end grows a **service layer** (`src/services/*`) and **custom hooks** next to the Supabase client,
  but components still talk to Supabase directly in places (28 `src/` files reference `supabase` text).
* Business invariants (one admin, ≤2 instructors) are enforced in the database via triggers, not in application code.
* Third-party compute moves to **Deno edge functions** for payment verification and privileged writes.
* Workflow: a branch `origin/copilot/update-github-actions-workflow` (bot commits `735c936`, `d9ec09b`, 2025-11-17) proposes splitting the
  GitHub Actions workflow into build and deploy jobs; it was **never merged** into `main`.
* A history-merge `c5e210c` reconciles local `main` with `origin/main` (which had the licence-text commit `bac56fc`).

## Quality indicators
* Tests: 1 defined case (`CourseCatalog.test.tsx`; 14 lines). The earlier `AdminRoute.test.tsx` was deleted in `6d2797e`.
  Test results: **unavailable**.
* Lint/type-check CI still present from V1. Temporary lint output (`tmp-eslint-output.json`, `tmp-sm-eslint.json`) and a
  `temp_database_ts` file were committed - repository hygiene issue (non-source files, not counted in LOC).

## Known limitations at this version
* Instructor "students / schedule / certificates" pages are the admin components re-used.
* No server-side API; secrets handled through Supabase RLS + edge functions.
* Grading UI and submission-file handling are incomplete (grading modal appears at V3).

## Evidence
`80e3129`, `7f9a7b0`, `6d2797e`, `c5e210c`, `bfd004d`, `74b5224`, `8b5646d`, `cf2768e`, `24f3805`, `f301e31`, `007957d`,
`e105b30`, `b6ffb91`, `0810cd1`. Full list: `evidence/GIT_HISTORY.md`.
