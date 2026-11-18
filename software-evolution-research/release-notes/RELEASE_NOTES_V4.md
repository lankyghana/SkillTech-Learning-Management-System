# Release Notes - V4 (historical reconstruction)

> **Reconstructed historical snapshot - not an official release.** "V4" is an analyst label for the commit below. The only Git tag in the repository is the annotated `v1.0.0`, which points to `19bd7d3` (= V6); it was created on 2026-11-18, **after** this investigation, at the repository owner's request. None of V1-V5 carries a tag or a recorded release.
> Written retrospectively from Git objects only; nothing was built or executed.

| | |
|---|---|
| **Commit** | `e81f273423027d06fa7c1c98f6d7838a6d315ac2` (`e81f273`) |
| **Author date** | 2026-01-07 16:05:50 UTC, author `lankyghana` |
| **Subject** | Fix admin metrics query for MySQL |
| **Previous version** | V3 `ecff53f` (43 calendar days, 8 mainline commits on 3 active days) |
| **Next version** | V5 `5822bb0` (153 days later) |
| **Architecture** | React SPA ↔ Laravel 12 API (Sanctum, role + enrollment middleware) ↔ MySQL-compatible DB; payment-gateway abstraction; SPA build committed into the Laravel public directory |

The version is the end-of-day state of 2026-01-07: it includes the large feature commit `3e8cb40` (07:56 UTC) and the two
same-day fixes `286da79` and `e81f273`.

## Snapshot metrics (see `metrics/VERSION_METRICS.csv`)

| Total LOC | Frontend | Backend (Laravel) | Other | Source files | Modules | Direct deps | Migrations | Test cases |
|---|---|---|---|---|---|---|---|---|
| 18,879 (+8,451 vs V3, +81%) | 11,447 (+4,379) | 7,102 (+4,029) | 330 | 245 (+61) | 51 (+5) | 50 (+1) | 34 (+13) | 17 (+13: 14 PHP, 3 JS) |

Growth is concentrated in one commit: `3e8cb40` alone is +7,072 net source LOC across 134 source files (162 files incl. build output).
Its message ("Payments: always start new checkout; prod DB env example") describes a small part of its content.

## Features available (verified from `src/App.tsx`, `backend/routes/api.php`, controllers)

Frontend routes: 50 `path=` entries (+8); pages: 45 (+9). Backend: **59 API route declarations** (+31), 22 controllers.

Everything in V3 now has a backend, plus:

Enrollment & payments - **new**
* Public registration always creates a *student*; new students are routed to **select-course → pay → enrollment-success**
  (`/select-course`, `/enrollment-success`, `/api/payments` initiate/verify).
* **Pluggable payment gateways:** `PaymentGatewayContract`, `GatewayManager`, `PaystackGateway`, `BulkclixGateway`,
  `GatewaySettings`; admin screen `/admin/payment-gateway` (`PaymentGatewaySettings.tsx`, `PaymentGatewayController`) to choose the
  active gateway and edit keys (writes through `Support/EnvEditor.php`).
* Enrollment **intents**, **part-payments/balances** (`/pay-balance/:courseId`, `BalanceController`, balance fields on
  `enrollments`, default enrollment fee migration set to 50), currency helper `Support/Currency.php`,
  e-mail `EnrollmentConfirmed`.
* Access-control middleware: `EnsureActiveEnrollment`, `EnsureCourseHasStarted`, `EnsureEnrollmentBalanceCleared` and their
  *session* variants, plus `RoleMiddleware`; a `/course-starts-soon/:courseId` page also exists. (The middleware names and files show the
  intent - gate access on enrollment, start date and cleared balance - but the logic was not traced line by line.)

Course content & learning
* Curriculum (modules/lessons) API (`CurriculumController`, models `CourseModule`, `CourseLesson`) and an admin curriculum page.
* Live-session endpoints (`SessionsController`, `CourseSessionsController`), course resources, student dashboard/courses/assignments
  controllers, `UserProfileController`.
* **Certificates:** `CertificateController` renders a PDF with `barryvdh/laravel-dompdf` from a Blade template.

Admin
* Admin metrics API (`AdminMetricsController`, month bucketing for MySQL/PostgreSQL/SQLite), platform settings
  (`PlatformSettingsController`, `Setting` model + `settings` table), admin user seeder and an Artisan command
  `app:bootstrap-admin` for first-admin creation.

Public site
* About, Help Center, Privacy Policy pages; landing page rewritten as one component.

## Backend (7,102 LOC)
* New controllers (15), middleware (6), models (4: `Certificate, CourseLesson, EnrollmentIntent, Setting`), `Mail/`, `Support/` (7 classes).
* Largest backend class: `PaymentController` - 566 lines; its `initiate()` method alone spans roughly lines 88-315.
* `app.blade.php` hosts the SPA; `routes/web.php` serves it at `/` and via a catch-all (excluding `/api`).
* Sessions/auth: still Sanctum; `AuthController` rewritten (registration restricted to `student`; env-based admin allow-list via
  `syncEnvAdmin`).

## Frontend (11,447 LOC)
* +9 pages, `platformStore.ts`, `utils/assets.ts`. The `src/types/paystack.d.ts` declaration file is removed; checkout is now started through `/api/payments` (the client-side Paystack widget
  code of V2 is no longer type-declared).
* **Landing page consolidation** (`b73e14b`): seven `components/landing/*` section files deleted and folded into `LandingPage.tsx`,
  which becomes the largest source file in the repository (809 LOC at V4).
* `vite.config.ts` builds into `backend/public/app` with base `/app/`; the **production build is committed** (77 files at V6; first
  committed in `3e8cb40`), excluded from all metrics.

## Database changes (13 new migrations)
| Migration | Purpose (from the file) |
|---|---|
| `2026_01_02_000001_add_enrollment_status_to_users_table` | user enrollment-status fields |
| `…000002_add_reference_gateway_to_payments_table` | gateway + reference on payments |
| `…000003_add_payment_link_and_confirmation_to_enrollments_table` | payment link / confirmation |
| `2026_01_03_000001_create_settings_table` | key-value platform settings |
| `2026_01_03_120000_add_published_price_minor_duration_and_image_paths_to_courses` | course price (minor units), duration, images |
| `…120010_add_amount_minor_to_payments` | integer money amounts |
| `…120020_create_course_modules_table`, `…120030_create_course_lessons_table` | curriculum (the `course_modules` table is *also* created at V3 - the new one is guarded by `Schema::hasTable`) |
| `2026_01_04_000001_create_enrollment_intents_table` | enrollment intents |
| `2026_01_06_000001_add_balance_fields_to_enrollments_table`, `…000002_add_payment_type_to_payments_table`, `…120000_set_default_enrollment_fee_to_50` | balance / part-payment support |
| `2026_01_07_000001_add_verify_token_to_payments_table` | one-time verification token |

Two existing migrations were also edited in place (`create_courses_table`, `create_payments_table`) - history-rewriting of
already-"applied" migrations is a deployment hazard (impact not verified).

## Dependencies
* Added: `barryvdh/laravel-dompdf ^3.1` (composer runtime). No npm dependency added or removed (V3 → V4: 50 vs 49 declared).
* `dompurify` remains imported but undeclared; `date-fns`, `jspdf`, `recharts` remain unreferenced in `src/`.
* Lock files: npm 568, composer 119 packages.

## Bug fixes (evidence level in brackets)
* **Privilege issue closed:** public registration no longer accepts a client-chosen `role` (V3 allowed `admin`); it always creates
  `student` - `3e8cb40` [diff verified: `$role = 'student'` with explanatory comment].
* **Shared-host MySQL/MariaDB compatibility:** `Schema::defaultStringLength(191)` in `AppServiceProvider`, `users.email` key length 191 -
  `286da79` [diff verified].
* **Admin metrics query portable across DBs:** replaced SQLite-only `strftime` with driver-specific `DATE_FORMAT` / `TO_CHAR` / `strftime` -
  `e81f273` [diff verified].
* Payment initiation made idempotent/"always start new checkout" - `3e8cb40` [message; `PaymentInitiationIdempotencyTest` was added in the same commit].
* Admin-user bootstrap path for fresh hosts - `286da79` [diff: `app:bootstrap-admin` command in `routes/console.php`].
* `UserManagement.tsx` fix (+14/−6) - `3105b4a` [diff].

## Architectural changes
1. **Payment subsystem as a strategy pattern** (contract + manager + two gateways) instead of provider-specific code.
2. **Policy enforced in middleware** (role, active enrollment, course started, balance cleared) rather than in the UI only.
3. **Server-side money model** (minor units, balances, intents, verify token) replaces client-side Paystack widget logic.
4. **SPA served from Laravel** (`/app/` assets, catch-all route), with the compiled bundle committed to Git.
5. Runtime configuration editable at run-time through an admin UI that rewrites `.env` (`EnvEditor`) - convenient but a security-sensitive
   design (not assessed here).
6. Hosting target moves to **shared hosting with MySQL** (commit messages and compatibility fixes); CI/CD workflows still reference
   Vercel (`deploy.yml` unchanged in substance) - which one was actually used is unavailable.

## Quality indicators
* Tests: **17 defined cases / 12 files** - PHP (14): `AuthRoleMismatchTest` 3, `SessionsApiTest` 5, `AuthTest`, `BalancePaymentInitiationTest`,
  `PaymentBalanceTest`, `PaymentInitiationIdempotencyTest` 1 each, plus Laravel's 2 default `ExampleTest`s; JS (3): `CourseCatalog`, `LoginForm`,
  `LandingPage` 1 each. Test LOC 729 (3.9% of source LOC). Results **unavailable**.
* Payment, balance and session logic have feature tests; the frontend has 3 tests for 45 pages.
* Complexity proxies (crude): files over 300 LOC: 7 (V3: 1); frontend branch tokens/KLOC 119.8 (V3 92.5); backend 138.8 (V3 40.2).

## Known limitations at this version
* Frontend stubs/comments "needs to be rewritten for Laravel API" remain in `useAdminMetrics.ts` and `services/assignments.ts` (files are no longer empty; whether
  the comments are stale was not checked).
* Duplicate/stale files remain: root `CourseController.php`, double CORS middleware, two `course_modules` migrations.
* `dompurify` is not declared as a dependency.

## Evidence
`af6276c`, `60779a8`, `3105b4a`, `b73e14b`, `bf04492`, `3e8cb40`, `286da79`, `e81f273`.
