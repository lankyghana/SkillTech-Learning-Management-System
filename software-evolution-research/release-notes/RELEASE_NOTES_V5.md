# Release Notes - V5 (historical reconstruction)

> **Reconstructed historical snapshot - not an official release.** "V5" is an analyst label for the commit below. The only Git tag in the repository is the annotated `v1.0.0`, which points to `19bd7d3` (= V6); it was created on 2026-11-18, **after** this investigation, at the repository owner's request. None of V1-V5 carries a tag or a recorded release.
> Written retrospectively from Git objects only; nothing was built or executed.

| | |
|---|---|
| **Commit** | `5822bb08b0eb18711417d30f1fe727df7eb20d57` (`5822bb0`) |
| **Author date** | 2026-06-09 01:12:28 UTC, author `lankyghana` |
| **Subject** | add payment webhook handling |
| **Previous version** | V4 `e81f273` (153 calendar days; 20 mainline commits on only 5 active days, with **no commits at all between 2026-01-15 and 2026-06-05** - 141 days) |
| **Next version** | V6 `19bd7d3` (41 days later) |
| **Architecture** | unchanged from V4 (React SPA ↔ Laravel API ↔ MySQL-compatible DB), plus webhook endpoint, API rate limiting and cPanel-based deployment |

> ### ⚠ Defect window - read before using V5's source numbers
> `src/App.tsx` (the router/root component) is a **0-byte file** in this commit. It was emptied by `a7cd864` (2026-06-05, −187 lines, hidden
> inside a commit titled "Update cohort website assets, refactor pages, and optimize images") and restored only by `1674d35` (2026-07-20, +194 lines,
> titled "feat: improve payment gateway settings"). `src/main.tsx` still does `import App from './App.tsx'`, so the **source at V5 would not compile
> as committed** (an empty module has no default export; V5's `tsconfig` has `isolatedModules` and `noEmit`; the build script is `tsc && vite build`; this was inferred from the files, **nothing was built or run**). The compiled bundle committed in `backend/public/app/` in the same commit has 67 JS chunks and contains the route strings `/select-course`, `/pay-balance`, `/admin/payment-gateway`, `/course-starts-soon`, `/courses/:slug` and `/courses/:id`, so it was evidently produced from a non-empty `App.tsx` that was never committed. What users actually saw at V5 is **unavailable** from Git. All V5 frontend metrics reflect the empty file (frontend routes are reported as **N/A / unavailable**, not zero: routes cannot be enumerated from an empty `App.tsx`, and zero measurable routes is **not** evidence of zero application functionality; the −132 frontend LOC vs V4 includes the −187 lines of `App.tsx`). The committed bundle contains route strings, but what was actually deployed or served at V5 cannot be established from Git alone.

## Snapshot metrics (see `metrics/VERSION_METRICS.csv`)

| Total LOC | Frontend | Backend (Laravel) | Other | Source files | Modules | Direct deps | Migrations | Test cases |
|---|---|---|---|---|---|---|---|---|
| 19,004 (+125 vs V4, +0.7%) | 11,315 (−132) | 7,292 (+190) | 397 (+67) | 249 (+4) | 53 (+2) | 51 (+1) | 35 (+1) | 17 (unchanged) |

For reference (not a selected version): `5cb9cf3` (2026-01-15, the last commit before the gap) has 18,964 LOC and a working 187-line `App.tsx` with 51 routes.

## Features available / newly introduced since V4

Slug-based course URLs (2026-01-14 / 15, 15 commits `944c155` … `5cb9cf3`)
* `courses.slug` column (nullable, unique) via migration `2026_01_14_000001_add_slug_to_courses_table`; `Course` model route binding by slug **or** UUID.
* API `/api/courses/{slugOrId}` accepts either; a UUID request for a course that has a slug returns **301** to the slug URL (`CourseController`).
* Frontend: `/courses/:slug` is canonical, legacy UUID route kept; catalog links use slugs; `CatalogCourse` type gained `slug`.
* Artisan command `BackfillCourseSlugs` for legacy rows.
* Privacy tweak: public "students enrolled" count removed from course details (`944c155`).
* Header/layout fixes: fixed `PublicHeader` with a spacer in `PublicLayout`, stacking-context CSS guard, viewport meta confirmed (4 small commits).

Payments
* **Paystack webhook** `POST /api/webhooks/paystack` (`WebhookController`, `5822bb0`): HMAC-SHA512 signature check (`x-paystack-signature`), payment lookup by
  reference, server-side verification via the gateway, logging of invalid signatures/unknown references. Refactor of `PaymentController` into a shared
  `fulfillPayment(...)`; an auth token is minted only for *unauthenticated* verification flows and the one-time `verify_token_used_at` is stamped.

Performance / deployment (`a7cd864`, `3cfc2ba`, `5822bb0`)
* **API rate limiting** (`throttle:api`, 60 requests/minute keyed by user id or IP).
* Image pipeline: `scripts/compress-images.mjs` (uses `sharp`) and `.webp` hero/avatar images; LCP-oriented `<link rel="preload">` for the hero image, Google Fonts trimmed
  (Poppins removed, Inter reduced to 4 weights), page title/description updated for "SkillTech Cohort 2026".
* Code-split production build: `manualChunks` added to `vite.config.ts` by `a7cd864` (absent at V4) and a per-page chunk set committed in `backend/public/app/assets/` (build output; excluded from metrics).
* **cPanel deployment file** (`.cpanel.yml`, `3cfc2ba`): at V5 it is still the stock template - it only exports `DEPLOYPATH`; the copy/build options are all
  commented out, so the file performs **no copy step yet** (the real "copy the prebuilt `backend/public/app`" task arrives in V6, `19bd7d3`).
  The GitHub Actions `deploy.yml` still targets Vercel - which path was used in production is **unavailable** from Git.

Misc. fixes: thumbnail URL now uses the model accessor in course creation (`11ba28d`, 1 line removed), curriculum controller / `Course` model adjustments (`ce3296d`).

## Backend
* +190 LOC: `WebhookController` (115), `PaymentController` refactor (42 lines), `AppServiceProvider` rate limiter (7), `Course` model slug binding + accessor (23),
  `CourseController` slug-or-id lookup (12), `BackfillCourseSlugs` (34), slug migration (26). 23 controllers (+1); 60 API route declarations (+1).

## Frontend
* Source changes are small and overshadowed by the `App.tsx` defect: `CourseCatalog`, `CourseDetails`, `LandingPage` (+43/−), `CourseDashboard`, `LiveSession`
  edited; `PublicHeader`/`PublicLayout`/`index.css` header fixes. `App.tsx` itself goes 184 → 0 lines (V4→V5 diff).
* Evidence of the intended routing at this time exists only indirectly (the chunk names in the committed build, e.g. `About-*.js`, `PayBalance-*.js`, `UserManagement-*.js`).

## Database changes
* +1 migration (slug). Schema otherwise unchanged. **No migration for rate limiting or webhooks was needed.** Total migrations: 35.

## Dependencies
* Added: `sharp ^0.34.5` (dev). Removed: none. Lock file: npm 597 (+29), composer 119.
* Still undeclared: `dompurify` (imported); still unreferenced: `date-fns`, `jspdf`, `recharts` - yet the new `manualChunks` in `vite.config.ts` names `recharts`, `jspdf` and `date-fns`,
  so the build configuration refers to packages that no source file imports.

## Bug fixes (evidence level)
* Fixed header disappearing on scroll / content overlap / stacking context - `df7dc94`, `5a47e3c`, `d5bb060` [diff verified, CSS/layout].
* Fixed build: `CatalogCourse` missing `slug` type - `ba15932` [message + 1-line diff].
* Fixed thumbnail URL generation - `11ba28d` [diff: 1 line removed].
* "No-op: touch LandingPage.tsx" `ae85527` and "Confirm mobile viewport" `c53d848` (0 net source change) - housekeeping, not fixes.

## Architectural changes
* Webhook-driven payment confirmation (asynchronous path alongside user-initiated verification) - first non-request/response integration point.
* Throttling middleware added to the `api` group.
* **Delivery model:** build locally → commit the compiled bundle into `backend/public/app` (already so since V4) → deploy via cPanel (`.cpanel.yml` becomes functional only in V6).
  Committing build artefacts couples repository history to compiled output and made the source/bundle divergence of the `App.tsx` defect possible.
* Commit-message practice: several commits in this span do not describe their content (`a7cd864` hides the router deletion; `5822bb0` also edits `PaymentController`).

## Quality indicators
* Tests unchanged: 17 defined cases; none cover the webhook, slug redirect or rate limiter. Results **unavailable**.
* Complexity proxies: mean file LOC 77.4; files > 300 LOC: 7; largest file `LandingPage.tsx` 834 LOC.

## Known limitations at this version
* Router/root component empty in source (above). Duplicated/stale files from V3 remain. Webhook secret handling reuses `GatewaySettings::paystackSecretKey()`;
  replay protection / idempotency of the webhook was not examined.

## Evidence
`944c155`…`5cb9cf3` (slug work), `a7cd864`, `3cfc2ba`, `ce3296d`, `11ba28d`, `5822bb0`; `git show a7cd864 -- src/App.tsx` (187 deletions, new blob `e69de29` = empty blob).
