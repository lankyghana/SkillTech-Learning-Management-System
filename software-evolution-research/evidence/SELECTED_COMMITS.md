# Selected commits

Repository: `https://github.com/lankyghana/SkillTech-Learning-Management-System.git` (remote `origin` now; analysed when it pointed at `.../Cohort-Enrollment-System-CES-.git`).
No tag existed when the versions were selected. The six versions below are **analyst-selected snapshots of real commits, not published
releases.** (An annotated tag `v1.0.0` was created later, on 2026-11-18, on `19bd7d3` = V6; it marks that one commit only.) "V1"-"V6" are labels used only in this research folder.

## 1. The six selected versions

| Label | Commit (full SHA) | Author date (UTC) | Subject (verbatim) |
|---|---|---|---|
| **V1** | `c0fe1e10f543058f056a44e7e9c2845c3ef430f0` | 2025-11-15 02:33 | chore(docs+comments+ts): redact supabase docs, add comments to CourseDetails, fix tsc unused imports |
| **V2** | `0810cd19f1a2e553c8a30803cf3e0278089b8d4c` | 2025-11-20 18:40 | docs: remove duplicate content from README |
| **V3** | `ecff53f820e6fc93b27b40f9e08790acfa0908d8` | 2025-11-25 04:53 | feat: complete Laravel backend implementation with CSRF protection, file uploads, and user management |
| **V4** | `e81f273423027d06fa7c1c98f6d7838a6d315ac2` | 2026-01-07 16:05 | Fix admin metrics query for MySQL |
| **V5** | `5822bb08b0eb18711417d30f1fe727df7eb20d57` | 2026-06-09 01:12 | add payment webhook handling |
| **V6** | `19bd7d3eb373a0a791e48799bd7b59b313699c4b` | 2026-07-20 00:37 | chore: update deployment configuration (latest application-source commit; later commits only add this research folder; tagged `v1.0.0` afterwards) |

### Why each was selected

**V1 - `c0fe1e1` - baseline (root commit).**
It is the oldest state that exists in the repository, so it is the only possible baseline. Its tree is a
React + Vite + TypeScript single-page app with a Supabase back-end (50 files in `src/`, one `supabase/schema.sql`
with 10 tables and 31 RLS policies), no tests, no `backend/` directory. The commit message describes a
clean-up, not a feature - the content (75 files, +11,662 lines) shows it is really an initial import of earlier
work whose history is not available.

**V2 - `0810cd1` - end of the Supabase era (last commit before the Laravel rewrite).**
A "docs" commit by message, chosen because it is the final state of 2025-11-15..20 work and therefore the exact
"before" for the architecture change. Between V1 and V2 the app gained an *instructor* role with course/curriculum
authoring (`7f9a7b0`), student/instructor assignments (`cf2768e`), three Supabase SQL migrations, Supabase edge
functions (Paystack verification), Paystack inline checkout in `CourseDetails.tsx`, the first automated test and
Vitest, and a UI restyle. Alternative states inside this era: `7f9a7b0` (instructor/curriculum) and `cf2768e`
(assignments MVP) are intra-V2 milestones and are described in the V2 release notes.

**V3 - `ecff53f` - architectural break: Laravel back-end replaces Supabase.**
94 tracked files added under `backend/` (69 of them counted source files: 7 controllers, 9 models, 21 migrations, Sanctum
auth, CORS and CSRF middleware); 11 source files deleted (`src/services/supabase.ts`, `src/types/database.ts`, 7 files
under `supabase/`, `scripts/typecheck.ts`, `tools/test-verify-paystack.js`); `@supabase/supabase-js` removed and `axios` added. The count of frontend files referencing Supabase goes from 28 (V2) to 0 (V3). The
largest architectural change in the whole history.

**V4 - `e81f273` - first production-grade feature set (payments, balances, MySQL).**
Chosen as the end-of-day state of 2026-01-07, i.e. *after* the same-day fixes `286da79` (shared-host MySQL migrations
and admin bootstrap) and `e81f273` (MySQL-compatible admin metrics query) that follow the large feature commit
`3e8cb40` (+7,072 net source LOC, 134 source files). Adds the payment-gateway layer (Paystack/Bulkclix),
enrollment-balance flow, certificates, sessions, curriculum, settings, 13 migrations, 6 new PHP test files and 1 new frontend test file.
Skipped on purpose: `bf04492` (2026-01-02, admin tools; +1,301 LOC) - it is part of the V3→V4 span.

**V5 - `5822bb0` - post-dormancy deployment hardening (and a defect window).**
Falls after a 141-day gap in commits (`5cb9cf3` 2026-01-15 → `a7cd864` 2026-06-05). Contains cPanel deployment
(`.cpanel.yml`), a code-split production build (`manualChunks` in `vite.config.ts`; per-page chunks committed in
`backend/public/app/assets/`), image optimization script, a Paystack webhook handler and payment-verification changes. The slug-based course URLs of 2026-01-14/15 (`ded2205`...`5cb9cf3`) fall in the V4→V5 span.
**Defect note:** `src/App.tsx` is an empty file in this commit (emptied by `a7cd864`, restored by `1674d35`), so V5's
*source* would not compile as it stands (`main.tsx` imports a default export from a 0-byte module; the V5 `tsconfig` has `isolatedModules` and `noEmit`, and the build script is `tsc && vite build`; **no build was run**). The committed build in `backend/public/app/` of the same commit nevertheless contains the route strings (`/select-course`, `/pay-balance`, `/admin/payment-gateway`, `/courses/:slug`, ...) in 67 JS chunks, so it was evidently built from a non-empty `App.tsx` that never reached Git.
This is kept as a selection (rather than swapped for `5cb9cf3`) because it is genuine evidence about the project's
quality control; the supplementary row for `5cb9cf3` is given in `metrics/VERSION_COMPARISON.md`.

**V6 - `19bd7d3` - latest application-source commit (end of the studied history).**
Includes the `App.tsx` restoration, enrollment-fee platform setting with settings cache, a composite index
migration on `payments`, `.cpanel.yml`/asset-routing configuration and refreshed committed build assets. The last
three commits (`ceea53e`, `44b6d4a`, `19bd7d3`) touch no counted source lines (`508a943` changes 7 lines of
`backend/resources/views/app.blade.php`).

## 2. Candidate commits that were considered

| Candidate | Date | Why it was *not* chosen as a version (or how it is covered) |
|---|---|---|
| `80e3129` | 2025-11-15 | Same-day fix of TS/ESLint errors and admin update flows (+1,500 LOC, 18 files). A strong alternative baseline, but V1 should be the earliest recoverable state. Covered in V2 notes. |
| `7f9a7b0` | 2025-11-17 | Instructor/curriculum feature, +1,916 LOC, 50 source files, first tests and Vitest. Intra-V2 milestone. |
| `bfd004d` | 2025-11-17 | "SaaS redesign" restyle, 18 files. UI-only; intra-V2. |
| `cf2768e` | 2025-11-18 | Assignments MVP. Intra-V2. |
| 89 commits | 2025-11-20 | Per-file commits ("Updated X.tsx: ...") that match the behaviour of `commit_each.sh` (added in `e105b30`). None is a coherent release. |
| `b73e14b` | 2025-11-27 | "commit all current changes"; first PHP test (`AuthTest.php`). Stabilises V3; folded into V3→V4. |
| `bf04492` | 2026-01-02 | Admin metrics, payment-gateway settings, dashboard (+1,301 LOC, 56 files). Folded into V3→V4. |
| `3e8cb40` | 2026-01-07 | The main V4 feature commit, but followed within hours by two fixes; V4 uses the end-of-day state `e81f273`. |
| `5cb9cf3` | 2026-01-15 | End of slug-URL work, last commit before the 141-day gap and the last state with a non-empty `App.tsx` before V6. Reported as a supplementary reference row. |
| `a7cd864` | 2026-06-05 | 91 files but ~77 are regenerated build chunks; source change is 10 files (+124/−205 lines) and it **empties `src/App.tsx`**. Covered in V5 notes. |
| `1674d35` | 2026-07-20 | Message says "improve payment gateway settings"; content also **restores `src/App.tsx`** (+194 lines). Covered in V6 notes. |
| `735c936`, `d9ec09b` | 2025-11-17 | `copilot/update-github-actions-workflow` branch (bot-authored). Never merged into `main`; not part of any version. |

## 3. What each version measures (summary - full tables in `metrics/VERSION_COMPARISON.md`)

| Version | Total LOC | Files | Modules | Direct deps | Migrations | Test cases |
|---|---|---|---|---|---|---|
| V1 | 2,750 | 55 | 16 | 25 | 0 | 0 |
| V2 | 9,440 | 114 | 30 | 31 | 3 | 1 |
| V3 | 10,428 | 184 | 46 | 49 | 21 | 4 |
| V4 | 18,879 | 245 | 51 | 50 | 34 | 17 |
| V5 | 19,004 | 249 | 53 | 51 | 35 | 17 |
| V6 | 19,299 | 250 | 53 | 52 | 36 | 17 |

## 4. Honest limits of the selection

* A different analyst could reasonably pick `80e3129` or `cf2768e` instead of `0810cd1`, or `5cb9cf3` instead
  of `5822bb0`. The scripts are parameterised for that (`metrics/versions.tsv`).
* About 76% of all mainline commits (104 of 137 = 75.9%) fall in November 2025, 89 of them on a single day, so
  *commit-based* spacing of milestones is meaningless; selection was by structural change.
