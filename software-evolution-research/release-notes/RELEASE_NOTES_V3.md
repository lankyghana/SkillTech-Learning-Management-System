# Release Notes - V3 (historical reconstruction)

> **Reconstructed historical snapshot - not an official release.** "V3" is an analyst label for the commit below. The only Git tag in the repository is the annotated `v1.0.0`, which points to `19bd7d3` (= V6); it was created on 2026-11-18, **after** this investigation, at the repository owner's request. None of V1-V5 carries a tag or a recorded release.
> Written retrospectively from Git objects only; nothing was built or executed.

| | |
|---|---|
| **Commit** | `ecff53f820e6fc93b27b40f9e08790acfa0908d8` (`ecff53f`) |
| **Author date** | 2025-11-25 04:53:15 UTC, author `lankyghana` |
| **Subject** | feat: complete Laravel backend implementation with CSRF protection, file uploads, and user management |
| **Previous version** | V2 `0810cd1` (5 calendar days; this version is a **single commit**: 203 files, +6,100/−4,152 lines incl. docs) |
| **Next version** | V4 `e81f273` (43 days later) |
| **Architecture** | React SPA + **Laravel 12 REST API** (Sanctum) - Supabase removed entirely |

## Snapshot metrics (see `metrics/VERSION_METRICS.csv`)

| Total LOC | Frontend | Backend (Laravel) | Other | Source files | Modules | Direct deps | Migrations | Test cases |
|---|---|---|---|---|---|---|---|---|
| 10,428 (+988 vs V2, +10.5%) | 7,068 (−1,005) | 3,073 | 287 | 184 (+70) | 46 (+16) | 49 (+18) | 21 | 4 (2 of them Laravel `ExampleTest` stubs) |

Although the commit adds ~3,000 lines of backend, net growth is small because ~4,150 lines are deleted, mostly the Supabase
layer (`src/types/database.ts` alone was 1,252 non-blank lines).

## Features available (verified from `src/App.tsx` routes and `backend/routes/api.php`)

Front-end routes: 42 `path=` entries (V2: 41; only `/admin/users` added). Back-end API: **28 route declarations**.

Matched by both a frontend call site and a backend route (static text check only - nothing was run):
* Register / login / logout / current user / admin-exists check / password-reset *request* (`AuthController`; Sanctum
  tokens, plus cookie/CSRF flow in `src/lib/api.ts`).
* Public course list, featured courses, course detail; authenticated course create/update/delete.
* User administration CRUD (`UserController`) and the new admin **User Management** page.
* Assignments CRUD, per-assignment submissions listing, student submission, instructor grading endpoint
  (`/submissions/{id}/grade`) with the new **`GradeSubmissionModal`**.
* File uploads (`/uploads`, `UploadController`), enrollments (`apiResource`).

**Partially migrated - frontend calls with *no* backend route at this commit (verified by text search of both trees):**
`/api/admin/metrics`, `/api/payments`, `/api/payments/verify`, `/api/student/dashboard`, `/api/user/profile`,
`/api/enrollment-status/{id}`, `/api/users/bulk-role`, `/api/users/counts`, `/api/users/{id}/role`,
`/api/users/{id}/enrollments`. In addition three source files carry the header comment *"needs to be rewritten for Laravel
API / Temporarily stubbed to prevent import errors"* (`src/services/sessions.ts`, `src/services/assignments.ts`,
`src/hooks/useAdminMetrics.ts`). There are no payment, session, certificate, curriculum or metrics controllers yet, so
**payments, live sessions, certificates, curriculum editing and admin metrics did not have a Laravel implementation at
V3**, even though their pages and routes still exist. (Whether they appeared to work for a user is unavailable.)

## New functionality since V2
* A server-side application: REST API, role-aware auth, validation, file storage endpoint.
* Admin user management (list/create/update/delete users).
* Instructor grading UI + endpoint.
* A frontend `ErrorBoundary`; a `lib/api.ts` Axios client with Sanctum CSRF-cookie handling; `lib/utils.ts`
  (class-name helper; `tailwind-merge` added).

## Backend (new, 69 counted source files, 3,073 LOC)
* Controllers (7): `Assignment, Auth, Course, Enrollment, Submission, Upload, User`.
* Models (9): `Assignment, Course, CourseModule, CourseSession, Enrollment, Grade, Payment, Submission, User`.
* Middleware: `Cors.php` **and** `HandleCors.php` (two CORS middleware classes), CSRF validation registered in
  `bootstrap/app.php`; config files `sanctum.php`, `cors.php`, `session.php`, etc. (largely framework scaffold).
* `routes/api.php` (28 declarations), `routes/web.php`, `DatabaseSeeder`, `UserFactory`, `phpunit.xml`.
* Stray file: a 108-line `CourseController.php` at the **repository root** (a copy that is not wired into anything;
  it remains in the tree through V6 and is a stale duplicate of `backend/app/Http/Controllers/Api/CourseController.php`).

## Frontend
* Files whose text mentions Supabase fall from 28 to 0; `src/services/supabase.ts` and `src/types/database.ts` are deleted
  (some converted files are stubs, see above); 99 → 108 `src/` files; 35 → 36 pages.
* Existing components were touched wholesale (97 files modified in this one commit across the repository).
* One new test file `src/__tests__/pages/public/LandingPage.test.tsx`.

## Database changes
* Supabase `schema.sql` + 3 SQL migrations **removed**; replaced by **21 Laravel migrations**
  (3 framework: `users, cache, jobs`; `personal_access_tokens`; domain tables dated 2025-11-21: `courses, course_modules,
  course_sessions, enrollments, payments, assignments, submissions, submission_files, grades, resources, certificates,
  announcements, messages`; plus 2025-11-24 `attachment_url` on assignments and `file_url` on submissions).
* `add_custom_fields_to_users_table` exists **twice** (`…040211` is an empty `up()`; `…040217` adds `full_name, avatar_url, role,
  phone, bio`) - a leftover from generation.
* Rules that lived in DB triggers at V2 (single admin, ≤2 instructors) are **not carried over**: no trigger/policy/"enforce"
  text exists under `backend/database` at V3, and the `register` action does not restrict the number of admins or instructors.
* 14 PHP *template copies* of migrations are placed under `docs/laravel-migrations/` (documentation; not counted).

## Dependencies
* **Removed (1):** `@supabase/supabase-js`.
* **Added to root `package.json` (3, runtime):** `axios`, `tailwind-merge`, `zod`.
* **Added `backend/package.json` (6 dev):** `@tailwindcss/vite`, `axios`, `concurrently`, `laravel-vite-plugin`,
  `tailwindcss` (**v4**), `vite` (**v7**) - Laravel scaffold; the root app stays on Tailwind 3 / Vite 5, so two
  front-end toolchains coexist.
* **Added `backend/composer.json` (3 runtime + 7 dev):** `laravel/framework ^12`, `laravel/sanctum ^4`, `laravel/tinker`;
  `phpunit ^11.5`, `mockery`, `fakerphp/faker`, `laravel/pail`, `laravel/pint`, `laravel/sail`, `nunomaduro/collision`.
* Lock files: npm 570 packages, composer 112 packages.

## Bug fixes
No fixes are labelled in the commit; the change is a rewrite. Evidence of defects/leftovers *introduced* at V3:
* Registration endpoint validates `role` as `sometimes|in:student,instructor,admin` and stores the client-supplied value
  (`AuthController.php` lines 19, 26) - i.e. a caller could request an admin account. This is **corrected later**: from
  `3e8cb40` public registration always creates a `student` (see V4).
* Stubbed services listed above; duplicate migration; duplicate CORS middleware; stale root `CourseController.php`.

## Architectural changes (the largest in the history)
1. **BaaS → custom API.** Authorisation moves from Postgres RLS policies (50 at V2) to Laravel/Sanctum + controller logic.
2. **Three tiers** (SPA ↔ REST API ↔ relational DB) instead of two; the database engine changes from Postgres (Supabase) to whatever
   Laravel is configured for (`DB_CONNECTION=sqlite` is the default in `.env.example` and `config/database.php`; MySQL-specific
   fixes appear from V4).
3. **Monorepo layout** (`frontend` at root, `backend/` subdirectory; `README_MONOREPO.md` added) - the Laravel app is nested, the SPA
   is still built from the repository root.
4. Deployment/CI workflow files were edited slightly (`ci.yml`, `deploy.yml`) but still build the SPA and deploy to Vercel.
5. Documentation reorganised: Supabase setup docs deleted, six Laravel setup/status docs added (`LARAVEL_SETUP_STATUS.md`,
   `SETUP_COMPLETE.md`, ...). Documentation should not be trusted for this version without checking the code: the README and
   10 files under `docs/` mention Paystack, yet the backend has no payments controller or route.

## Quality indicators
* Tests: 4 defined cases - `CourseCatalog.test.tsx` (1), `LandingPage.test.tsx` (1) and Laravel's two default `ExampleTest`s. Results unavailable.
* Immediately after V3, `af6276c`, `60779a8`, `3105b4a` (+ `b73e14b`, "commit all current changes", 2025-11-27) make small fixes
  and add `AuthTest.php` and `LoginForm.test.tsx`; they are part of the V3→V4 span.

## Known limitations at this version
Partial migration (see above), open `role` on registration, mixed toolchains, stale/duplicate files, no payment backend.

## Evidence
`ecff53f` (this commit); follow-ups `af6276c`, `60779a8`, `3105b4a`, `b73e14b`. Supporting greps: Supabase references
28 → 0 files; frontend call sites vs `backend/routes/api.php`.
