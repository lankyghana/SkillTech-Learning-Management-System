# Feature timeline

Chronological list of functional/architectural events, each tied to the commit where it first appears in the tree.
"Evidence" says how the item was established: **diff** = seen in the commit's diff or first appearance in the tree (`git log -S`/`ls-tree`), **msg** = only stated in the commit message,
**inferred** = deduced from file names/structure without tracing the logic. Dates are UTC author dates.
Version labels are the spans of the six selected versions (analyst snapshots, not releases; the later tag `v1.0.0` marks only V6) (V1 `c0fe1e1` … V6 `19bd7d3`); see `SELECTED_COMMITS.md`.

| Date | Commit | Event | Layer | Evidence | Span |
|---|---|---|---|---|---|
| 2025-11-15 | `c0fe1e1` | Baseline: React/Vite/TS SPA; Supabase schema (10 tables, 31 RLS policies); student, admin and public pages (24 routes); CI + Vercel deploy workflow; no tests | all | diff | **V1** |
| 2025-11-15 | `8a861a1` | `{}` → `Record<string, never>` in DB types (lint rule) | frontend types | diff | V1→V2 |
| 2025-11-15 | `80e3129` | Paystack **inline checkout** in `CourseDetails`; Supabase edge function `verify-paystack` (+ `.js` twin, test script); analytics SQL functions (`admin_get_metrics`, `admin_enrollments_by_month`); larger admin/student pages. *Message says only "resolve TS/ESLint errors"* | frontend + Supabase | diff | V1→V2 |
| 2025-11-16 | `bac56fc` | Licence/support-contact text edit by a second author identity (side branch, merged by `c5e210c`) | docs | diff | V1→V2 |
| 2025-11-17 | `7f9a7b0` | **Instructor role & portal**: course CRUD, curriculum editor (sections/lessons), thumbnail preview/upload, hooks, `instructor.ts`; **first tests** + Vitest; DB triggers "one admin", "max two instructors" | frontend + Supabase | diff | V1→V2 |
| 2025-11-17 | `6d2797e` | Working-tree deletions recorded before merge (incl. `AdminRoute.test.tsx`) | tests | diff | V1→V2 |
| 2025-11-17 | `c5e210c` | Merge of local `main` with `origin/main` | repo | diff | V1→V2 |
| 2025-11-17 | `bfd004d` | "SaaS redesign" restyle of instructor/admin UI | frontend | diff | V1→V2 |
| 2025-11-17 | `735c936`, `d9ec09b` | Copilot branch: split GitHub Actions workflow into build and deploy jobs - **never merged** | CI | diff | - |
| 2025-11-18 | `74b5224` | Schema: idempotent FKs, RLS optimisation, composite index on enrollments | Supabase | msg + `schema.sql` diff | V1→V2 |
| 2025-11-18 | `8b5646d` | Student profile cards, avatar upload, RLS/persistence fixes | frontend + Supabase | diff | V1→V2 |
| 2025-11-18 | `cf2768e` | **Assignments MVP** (student view/submit, instructor create/list) | frontend | diff | V1→V2 |
| 2025-11-20 | `510ca0a` … `b6ffb91` (89 commits) | Per-file commits: restyle of ~60 files, `schema.sql` +239, `database.ts` +1,107, `scripts/typecheck.ts`, `commit_each.sh`, README/CONTRIBUTING/LICENSE | all | diff | V1→V2 |
| 2025-11-20 | `0810cd1` | **V2**: end of Supabase era (114 files, 14 tables, 50 policies, 3 migrations, 1 test) | - | diff | **V2** |
| 2025-11-25 | `ecff53f` | **Laravel 12 API replaces Supabase**: Sanctum auth, CORS/CSRF, users/courses/assignments/submissions/enrollments/uploads controllers, 21 migrations, PHPUnit scaffold; Axios client; admin user management; grading modal; Supabase code & docs deleted. Payments/sessions/certificates/metrics have **no backend yet** (stubs, 10 unmatched endpoint families). Registration accepts a client-chosen `role` | all | diff | **V3** |
| 2025-11-27 | `af6276c`, `60779a8`, `3105b4a` | Small test/footer/user-management fixes | frontend | diff | V3→V4 |
| 2025-11-27 | `b73e14b` | Landing sections merged into `LandingPage.tsx`; `AuthTest.php`, `LoginForm.test.tsx` | frontend + tests | diff | V3→V4 |
| 2026-01-02 | `bf04492` | Admin metrics API, payment-gateway settings (Paystack/Bulkclix) with `.env` editing, student dashboard API, admin seeder, auth/UI refresh | all | diff | V3→V4 |
| 2026-01-07 | `3e8cb40` | **Payments & enrollment subsystem**: gateway strategy, PaymentController (566 lines), balances / part-payments, enrollment intents, access middleware, certificates (PDF), sessions, curriculum API, settings table, e-mail, 13 migrations, 5 feature-test files, committed SPA build in `backend/public/app`, registration restricted to `student` | all | diff | V3→V4 |
| 2026-01-07 | `286da79` | Shared-host MySQL compatibility (key lengths), `app:bootstrap-admin` command | backend | diff | V3→V4 |
| 2026-01-07 | `e81f273` | **V4**: admin metrics query portable across MySQL/PostgreSQL/SQLite | backend | diff | **V4** |
| 2026-01-14 | `944c155` … `ae85527` (12 commits) | Slug-based course URLs (model, API, route, links, migration), hide public enrollment count, fixed header + layout/CSS fixes, viewport meta | all | diff | V4→V5 |
| 2026-01-15 | `ba15932`, `55bc837`, `5cb9cf3` | `slug` type fix, build output refresh, `BackfillCourseSlugs` artisan command | all | diff | V4→V5 |
| *141-day gap with no commits* | | | | | |
| 2026-06-05 | `a7cd864` | Image compression (`sharp`, webp), LCP preload, font trimming, `manualChunks`, API rate limiting (60/min), page edits. **`src/App.tsx` emptied (−187 lines)**; build chunks regenerated | all | diff | V4→V5 |
| 2026-06-06 | `3cfc2ba`, `ce3296d`, `11ba28d` | `.cpanel.yml` (template only), curriculum controller + `Course` model tweaks, thumbnail accessor fix | deploy + backend | diff | V4→V5 |
| 2026-06-09 | `5822bb0` | **V5**: Paystack **webhook** (`POST /api/webhooks/paystack`, HMAC-SHA512), shared `fulfillPayment` | backend | diff | **V5** |
| 2026-06-12 | `7fe4b79` | Admins may set/edit course start date without the "after now"/"not started" restriction | backend | diff | V5→V6 |
| 2026-07-09 | `10ccfc6` | `@types/node` + `types: ["node"]` | tooling | diff | V5→V6 |
| 2026-07-19 | `3c49b6e` | Asset routing: no `?v=time()` cache-buster, SPA fallback excludes `api\|storage\|app\|favicon.ico\|manifest.json`, `assets/.htaccess` | backend + deploy | diff | V5→V6 |
| 2026-07-20 | `1674d35` | **`App.tsx` restored (lazy routes ×45)**; enrollment-fee endpoint + settings cache; gateway-settings page +63. *Message mentions only "payment gateway settings"* | all | diff | V5→V6 |
| 2026-07-20 | `5da3aeb` | Composite index on `payments(student_id, course_id, status)` | database | diff | V5→V6 |
| 2026-07-20 | `508a943`, `ceea53e`, `44b6d4a` | Deployment config, refreshed build assets, `public/assets/.htaccess` | deploy / build | diff | V5→V6 |
| 2026-07-20 | `19bd7d3` | **V6** (latest application-source commit): `.cpanel.yml` copies prebuilt `backend/public/app` to the web root | deploy | diff | **V6** |
| 2026-11-18 | `v1.0.0` | Annotated tag `v1.0.0` created on `19bd7d3` after this investigation, at the owner's request (message: "Initial stable release of the Cohort Enrollment Management System"). Not a reconstructed version | repo | `git tag -n` | - |
| 2026-11-18 | - | **121 days without an application-source commit** (`19bd7d3` is the latest one; `git ls-remote` 12:19Z showed `main` there). Later commits only add `software-evolution-research/` | - | remote check + `git diff --name-only` | - |

## README claims versus evidence (selected)

| Claim in a historical README | Version | What the tree shows |
|---|---|---|
| "Course enrollment with secure payments (Paystack)" | V1 | Only database fields, an env-var type and a display column; **no payment-initiation code** until `80e3129` (V1→V2). |
| "Recharts data visualisation", "jsPDF certificate generation" | V1 (still listed later) | Packages declared; **no file in `src/` imports them** at V1, V2 or V6 (V4 certificates use server-side `laravel-dompdf`). |
| "Communication hub", "Bulk communications" | V1 | `messages`/`announcements` tables exist but no code queries them (V1, V2); no "bulk" in `src/`. |
| Laravel/Paystack payments documented in 10 `docs/` files | V3 | Backend has **no payments controller or route** at V3; arrives at V4. |
| README at V6 | V6 | Does not mention webhooks, slug URLs, rate limiting or the platform fee; README/docs not edited since `3e8cb40` (2026-01-07). |
| "Live session scheduling and notifications" | V6 README | Session endpoints exist (V4). For notifications, a text search of `backend/app`, `backend/database`, `backend/routes` at V6 (`19bd7d3`) finds only the framework `Notifiable` trait on `User` - no notification table, controller or route; the frontend has a header notification dropdown toggle. (V2's `sessions.ts` queried a `notifications` table that no Supabase file defined.) Whether notifications work end-to-end is **unverified**. |
