# Release Notes - V6 (historical reconstruction)

> **Reconstructed historical snapshot.** "V6" is an analyst label for the commit below, the **latest application-source commit** (end of the studied history).
> This commit is also the target of the annotated tag `v1.0.0` ("Initial stable release of the Cohort Enrollment Management System"), created on 2026-11-18 -
> **after** this investigation - at the repository owner's request. The tag is the owner's later designation of this commit; it is not evidence about how or when
> the code was originally released, and no GitHub-release data is available from Git. V1-V5 are untagged. `git ls-remote origin` on 2026-11-18T12:19Z showed `main` at this commit; commits added later contain only this research folder.
> Written retrospectively from Git objects only; nothing was built or executed.

| | |
|---|---|
| **Commit** | `19bd7d3eb373a0a791e48799bd7b59b313699c4b` (`19bd7d3`) |
| **Author date** | 2026-07-20 00:37:08 UTC, author `lankyghana` |
| **Subject** | chore: update deployment configuration |
| **Previous version** | V5 `5822bb0` (41 calendar days; 9 mainline commits on 4 active days) |
| **Next version** | none - no **application-source** commit follows this one (121 days as of 2026-11-18). Later repository commits only add the `software-evolution-research/` folder |
| **Architecture** | React SPA ↔ Laravel 12 API ↔ MySQL-compatible DB; compiled SPA committed under `backend/public/app`; cPanel copy step now defined |

## Snapshot metrics (see `metrics/VERSION_METRICS.csv`)

| Total LOC | Frontend | Backend (Laravel) | Other | Source files | Modules | Direct deps | Migrations | Test cases |
|---|---|---|---|---|---|---|---|---|
| 19,299 (+295 vs V5, +1.6%) | 11,550 (+235) | 7,352 (+60) | 397 | 250 (+1) | 53 | 52 (+1) | 36 (+1) | 17 (unchanged) |

Since V4 (2026-01-07) total source LOC has grown by only 420 lines (+2.2%) in 194 days. Of the 9 commits of this span, **three commits (`ceea53e`, `44b6d4a`, `19bd7d3`) touch no
counted source lines at all**, and `10ccfc6` touches only dependency/config files.

## Features available (verified from `src/App.tsx`, `backend/routes/api.php`)

Everything in V4/V5, and the root router is back:

* **`src/App.tsx` restored** (`1674d35`, 0 → 194 lines): all pages are now **lazy-loaded** (`React.lazy` ×45 with `Suspense`), an `ErrorBoundary` wraps the app, and routes are
  guarded by `ProtectedRoute`/`AdminRoute`/`ProtectedInstructorRoute`. 51 route paths: `/courses/:slug` (canonical) plus a UUID-constrained legacy route
  `/courses/:id([0-9a-fA-F\-]{36})`. This commit's message ("feat: improve payment gateway settings") does not mention the restoration.
* **Platform enrollment-fee setting** (`1674d35`): `PUT /api/platform-settings/enrollment-fee` (admin only; `numeric|min:0`), exposed with the public platform settings;
  the `Setting` model now **caches** all settings (`Cache`, key `settings.all`) instead of querying per key; the gateway-settings admin page grew by 63 lines.
* Course start-date rule relaxed for admins (`7fe4b79`): admins may set a past start date and edit it after the course has started; other roles keep the original restrictions.
* Frontend assets are served at `/app/…` without a cache-busting `?v=time()` query and the SPA catch-all now excludes `api|storage|app|favicon.ico|manifest.json` (`3c49b6e`).

## New functionality since V5
| Commit | Date | Change (diff-verified) |
|---|---|---|
| `7fe4b79` | 2026-06-12 | admin override of course start-date validation (`CourseController`, 3+/3−) |
| `10ccfc6` | 2026-07-09 | `@types/node` dev dependency; `tsconfig.node.json` `"types": ["node"]` |
| `3c49b6e` | 2026-07-19 | asset routing: `backend/public/app/assets/.htaccess`, `app.blade.php` (no cache-bust), `web.php` fallback exclusions |
| `1674d35` | 2026-07-20 | `App.tsx` restored; enrollment-fee endpoint; settings cache; gateway-settings page +63 |
| `5da3aeb` | 2026-07-20 | migration `2026_07_19_235650_add_composite_index_to_payments_table` - composite index on `(student_id, course_id, status)` |
| `508a943` | 2026-07-20 | deployment config: `.htaccess`, `index.html`, `manifest.json`, `app.blade.php` (+6/−1 source lines) |
| `ceea53e` | 2026-07-20 | refreshed committed build assets (67 files, build output only) |
| `44b6d4a` | 2026-07-20 | adds `public/assets/.htaccess` (14 lines) |
| `19bd7d3` | 2026-07-20 | `.cpanel.yml` now **copies `backend/public/app/*` to `$DEPLOYPATH/app/`** and states that the frontend is not built on the server |

Commits `1674d35`, `5da3aeb`, `508a943`, `ceea53e`, `44b6d4a` and `19bd7d3` are timestamped within 29 minutes (00:08:44 → 00:37:08 UTC) and the first
five within 96 seconds of each other (00:08:44 → 00:10:20) - consistent with a working tree being committed in slices (inference); the labels describe the slices poorly.

## Backend
* +60 LOC: `Setting` model cache (+25), `PlatformSettingsController` +20, `CourseController` admin override, one migration (+28). 23 controllers; 61 route declarations (+1).
* The payment webhook, rate limiter and slug features from V5 are unchanged.

## Frontend
* Net +235 LOC. The restored `App.tsx` (+194) and the gateway-settings page (+63) account for +257 gross; the difference is deletions/edits elsewhere in `src/`.
* The three source files with "needs to be rewritten for Laravel API / stubbed" header comments (V3) are down to two (`useAdminMetrics.ts`, `services/assignments.ts`); both are
  non-empty (70 and 72 lines), so the comments may be stale (not verified).

## Database changes
* +1 migration (composite index on payments; total 36). No schema removal. Two migrations at V3/V4 had been edited in place earlier; no further in-place edits here.

## Dependencies
* Added: `@types/node ^20.19.43` (dev). Removed: none. Direct total 52 (13 runtime / 22 dev root + 6 backend npm + 4 / 7 composer). Lock files: npm 599, composer 119.
* Undeclared `dompurify` import persists (`src/pages/instructor/Assignments.tsx`); `date-fns`, `jspdf`, `recharts` remain unreferenced in `src/` (3 of 13 runtime npm dependencies).

## Bug fixes (evidence level)
* **Router file restored** (`1674d35`) - repairs the regression introduced by `a7cd864` [diff verified; neither commit message says so].
* Static asset requests no longer fall through to the SPA catch-all (`3c49b6e`) [diff verified].
* TypeScript config: `types: ["node"]` + `@types/node` so config files type-check (`10ccfc6`) [diff verified].
* Admin start-date edit restriction (`7fe4b79`) is a behavioural change/fix per message "improve course date controller functionality" [diff verified, intent inferred].

## Architectural changes
* None structural. The span consolidates the deployment model: compiled SPA committed to Git and copied by cPanel, API under Laravel, cache layer for settings, index on a hot payments query.
* Code-splitting is now visible in *source* (lazy routes), whereas V5 only had it in compiled output.

## Quality indicators
* Tests: 17 defined cases / 12 files, unchanged since V4; no test touches the payment webhook, slug redirect, rate limiter or enrollment-fee endpoint. Test LOC 729 = 3.8% of source LOC.
  Test results **unavailable** (nothing was executed).
* Complexity proxies (crude): mean file LOC 78.3, files > 300 LOC: 8, largest file `LandingPage.tsx` 834 LOC; backend branch tokens 143.3/KLOC, frontend 120.5/KLOC (V4: 138.8 / 119.8).
* Repository hygiene: tracked lint output dumps (`tmp-eslint-output.json`, `tmp-sm-eslint.json`), root `CourseController.php`, `commit_each.sh`, committed build output (77 files).

## Known limitations at this version
* CI/CD file (`deploy.yml`) still builds and deploys to Vercel while `.cpanel.yml` deploys the committed bundle - both live; which is authoritative is **unavailable**.
* Documentation drift: the README at this commit lists Laravel and Paystack but not the webhook, slug URLs or platform fee.
* The 2025-11-17 Copilot branch/PR (#1, `d9ec09b`) was never merged.
* Whether the application ran correctly at any version is **unavailable** (no execution, no deployment logs, no issue tracker in the repository).

## Evidence
`7fe4b79`, `10ccfc6`, `3c49b6e`, `1674d35`, `5da3aeb`, `508a943`, `ceea53e`, `44b6d4a`, `19bd7d3`; `git ls-remote origin` (2026-11-18T12:19Z).
