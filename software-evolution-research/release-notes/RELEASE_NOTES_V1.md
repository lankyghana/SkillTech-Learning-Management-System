# Release Notes - V1 (historical reconstruction)

> **Reconstructed historical snapshot - not an official release.** "V1" is an analyst label for the commit below. The only Git tag in the repository is the annotated `v1.0.0`, which points to `19bd7d3` (= V6); it was created on 2026-11-18, **after** this investigation, at the repository owner's request. None of V1-V5 carries a tag or a recorded release.
> Written retrospectively from Git objects only; nothing was built or executed.

| | |
|---|---|
| **Commit** | `c0fe1e10f543058f056a44e7e9c2845c3ef430f0` (`c0fe1e1`) - **root commit** |
| **Author date** | 2025-11-15 02:33:39 UTC, author `lankyghana` |
| **Subject** | chore(docs+comments+ts): redact supabase docs, add comments to CourseDetails, fix tsc unused imports |
| **Previous version** | none (earliest recoverable state; no earlier history exists) |
| **Next version** | V2 `0810cd1`, 5 calendar days later |
| **Architecture** | React SPA + Supabase (Backend-as-a-Service); no server code in the repo |

**What the commit really is.** The message describes a clean-up, but the commit adds 75 files / 11,662 lines
(55 counted source files). It therefore **appears to be** an import of work done before the repository's history
begins (inference from size, not proven). Anything earlier
is **unavailable**.

## Snapshot metrics (see `metrics/VERSION_METRICS.csv`)

| Total LOC | Frontend | Backend (Supabase SQL) | Other | Source files | Modules | Direct deps | Migrations | Test cases |
|---|---|---|---|---|---|---|---|---|
| 2,750 | 2,219 | 455 | 76 | 55 | 16 | 25 (11 runtime + 14 dev) | 0 (one `schema.sql` snapshot) | 0 |

## Features available (verified from `src/App.tsx` routes and page source)

Public
* Landing page, course catalog (`/courses`), course details (`/courses/:id`).

Authentication
* Login, register, e-mail verification page, password-reset page (Supabase Auth via `@supabase/supabase-js`).
* Role-aware client state in a Zustand store (`authStore.ts`); `ProtectedRoute` and `AdminRoute` guards.
* Role values `student | admin | instructor` exist in the data model (`src/types/database.ts`), and `useAuth` exposes
  `isInstructor`, **but no instructor pages or routes exist yet.**

Student area (`/dashboard/...`)
* Dashboard, my courses, course dashboard, live-session page, resources, certificates, profile settings.

Admin area (`/admin/...`)
* Dashboard, course management (list, create, edit), student management, payment management, schedule
  management, certificate management.

Routes: 24 `path=` entries in `App.tsx`; 22 page components under `src/pages/`.

### Claimed but not evidenced in the source at this commit
The V1 `README.md` advertises "secure payments (Paystack)", "communication hub", "bulk communications", "analytics and
reporting", Recharts data visualisation and jsPDF certificate generation. In the V1 tree:
* Paystack appears only as a database column (`paystack_reference`, `paystack_transaction_id`), a `PaymentManagement`
  display and a `VITE_PAYSTACK_PUBLIC_KEY` type declaration - **no payment-initiation code**.
* `recharts`, `jspdf` and `date-fns` are declared in `package.json` but **no file in `src/` references them**
  (textual search; also true at V2 and V6).
* `messages` and `announcements` tables exist in the schema, but no `src/` file queries them (no
  `.from('messages')` / `.from('announcements')`; also true at V2). No file mentions "bulk"; "analytics" appears
  once, in the admin dashboard. (Textual search - "not evidenced", not "proven absent".)

## New functionality
Everything - this is the baseline.

## Backend
* No application server. All server-side logic is the Supabase Postgres schema in `supabase/schema.sql`
  (455 non-blank lines): **10 tables** (`users, courses, course_modules, course_sessions, enrollments, payments,
  resources, certificates, announcements, messages`) and **31 `CREATE POLICY` row-level-security statements**.
* No Supabase edge functions, no migrations folder.

## Frontend
* React 18 + TypeScript + Vite, Tailwind CSS, React Router 6, Zustand, React Hook Form, `lucide-react`, `clsx`.
* 50 `src/` files: 22 pages, layout components (public/dashboard/admin), 5 UI primitives (`Button, Card, Input, Loading,
  Modal`), `useAuth`, `authStore`, `services/supabase.ts`, utilities (`format.ts`, `validation.ts`).

## Database changes
* Initial schema only (this is the first state). Changes after V1 are described in V2.

## Dependencies
* Runtime (11): `@supabase/supabase-js, clsx, date-fns, jspdf, lucide-react, react, react-dom, react-hook-form,
  react-router-dom, recharts, zustand`.
* Dev (14): TypeScript, Vite, `@vitejs/plugin-react`, ESLint + TS-ESLint + react-hooks/refresh plugins, Tailwind +
  PostCSS + Autoprefixer, React type packages.
* Declared but unreferenced in `src/`: `date-fns`, `jspdf`, `recharts`. Lock file: 398 npm packages.
* Introduced / removed: n/a (baseline).

## Bug fixes
* Per commit message: TypeScript "unused import" errors fixed so `tsc` passes (the project's `build` script is
  `tsc && vite build`); the following commit `8a861a1` replaces `{}` with `Record<string, never>` in the database
  types to satisfy the ESLint `ban-types` rule. Neither was verified by running the toolchain.

## Architectural changes
* None (baseline). Notable shape: **client-heavy** - business rules live in React components and Supabase RLS
  policies; there is no API layer.
* CI (`.github/workflows/ci.yml`: lint + `tsc --noEmit`) and a deploy workflow (build then deploy to **Vercel**,
  using `VITE_SUPABASE_*` and `VITE_PAYSTACK_PUBLIC_KEY` secrets) already exist. No test job.

## Quality indicators
* Automated tests: **none** (no test files, no test runner dependency, no `test` script).
* Documentation: README, `docs/` (7 files, including two Supabase setup/checklist documents), `knowledge/` PRD files.
  The commit message says Supabase docs were "redacted"; content was not verified.

## Known limitations at this version
* No instructor workflow; no payments flow in code; no assignments; no server-side validation layer.
* Build/test status at this commit is **unavailable** (not executed).

## Evidence
`c0fe1e1` (this commit), `8a861a1` (+3/−3, types). Full list of V1→V2 commits: `evidence/GIT_HISTORY.md`.
