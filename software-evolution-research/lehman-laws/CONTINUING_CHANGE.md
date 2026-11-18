# Lehman's Law of Continuing Change - evidence from Git history

**Law (paraphrased):** an E-type system (one embedded in a real-world environment) must be continually adapted, otherwise it
becomes progressively less satisfactory.

**How the law is operationalised here.** Git can show *whether and how the system was changed over time and why changes seem to have been made*.
It cannot show user satisfaction, requirements, incident reports or the state of the environment (browsers, hosts, payment APIs). So
the law is assessed through (a) continuity of change over time, (b) whether the changes are adaptive to external pressure, and (c) whether change
slowed. Data: `metrics/raw/COMMIT_SERIES.csv` (137 mainline commits), `metrics/GROWTH_ANALYSIS.md`, `evidence/GIT_HISTORY.md`.
Observation window: **2025-11-15 → 2026-07-20 (247 calendar-date days)**, a single repository, one dominant committer account.

## Verdict
**Partially supported - strongly during the first 7 weeks, weakly afterwards.** Adaptation was intense and externally driven until V4 (Jan 2026), then became sporadic and small
and application-source change has been absent for 121 days (2026-07-20 → 2026-11-18; later repository commits only add this research folder). The history is too short, and satisfaction data too absent, to say that the system "became less satisfactory".

## Evidence that supports the law

| # | Evidence | Commits | Numbers |
|---|---|---|---|
| 1 | Change is nearly universal in the commit stream | all | 126 of 137 mainline commits modify counted source files; **271 distinct source files** were touched at least once (250 exist at V6, `19bd7d3`). |
| 2 | Platform/environment change forced re-engineering | `ecff53f` (V3) | Supabase BaaS replaced by a Laravel API: 11 source files deleted, 69 Laravel source files added; Supabase references 28 → 0 files; +5,671/−4,152 source lines in one commit. |
| 3 | Adaptation to hosting constraints | `286da79`, `e81f273` | `Schema::defaultStringLength(191)` and 191-char email key for shared-host MySQL/MariaDB; admin metrics query changed from SQLite-only `strftime` to driver-specific SQL. |
| 4 | Adaptation to external payment ecosystem | `bf04492`, `3e8cb40`, `5822bb0` | Paystack/Bulkclix gateway abstraction (V4), balance/part-payment model, Paystack **webhook** with HMAC verification (V5). |
| 5 | Security/policy corrections after initial design | `3e8cb40` | Public registration stops accepting a client-chosen `admin` role (V3 → V4). |
| 6 | Web-environment adaptation | `7a4b69e`…`5cb9cf3`; `a7cd864` | Slug-based URLs with 301 from UUID URLs, privacy change (hide enrollment count, `944c155`), header/stacking fixes, image compression, font trimming, hero-image preload, API rate limiting (60/min). |
| 7 | Deployment-environment adaptation | `3cfc2ba`, `3c49b6e`, `19bd7d3` | cPanel deployment file, asset routing and SPA fallback exclusions, copy of prebuilt bundle. |
| 8 | Sustained edits to the same hot files | - | `src/App.tsx` touched in 9 commits, `LandingPage.tsx` 9, `CourseCatalog.tsx`/`CourseDetails.tsx` 9 each (8 / 7 / 7 outside the 2025-11-20 batch), `backend/routes/api.php` 6, `CourseController.php` 6 - the feature surface keeps being reshaped. |
| 9 | Every span between versions contains source churn | V1→V6 | Gross churn (added+deleted source lines): 11,106 / 9,823 / 13,216 / 627 / 354 for V1→V2 … V5→V6. |

## Evidence that contradicts (or weakens) the law

| # | Evidence | Commits / data | Why it matters |
|---|---|---|---|
| 1 | **Long dormancy** | gap `5cb9cf3` (2026-01-15) → `a7cd864` (2026-06-05) = **141 days**; also 36 days (`b73e14b` → `bf04492`) and 27 days (`7fe4b79` → `10ccfc6`) | Months Dec 2025 and Feb-May 2026 have **zero** commits; commits fall on only **17 of 248 calendar dates (6.9%; both end dates counted)**. |
| 2 | **Change intensity collapses** after V4 | span churn per calendar day: V1→V2 ≈ 2,221; V2→V3 ≈ 1,965; V3→V4 ≈ 307; V4→V5 ≈ 4.1; V5→V6 ≈ 8.6 (gross churn ÷ calendar-date days of 5, 5, 43, 153, 41) | Since V4 only 981 source lines were added/deleted in 194 days. |
| 3 | **No ongoing application change now** | latest application-source commit `19bd7d3` (2026-07-20); `origin/main` was at `19bd7d3` on `git ls-remote`, 2026-11-18T12:19Z, before any research commit | 121 days without an application-source commit (documentation commits for this research folder came later and are not application development); the last three commits (`ceea53e`, `44b6d4a`, `19bd7d3`) change no counted source. |
| 4 | Dependency base is not adapted | package ranges across V1…V6 | Between the six versions no existing dependency's version range was changed (only additions: 27 net). React 18.2 / Vite 5 / Tailwind 3 ranges, `date-fns`/`jspdf`/`recharts` unreferenced since V1. (Checked on the six versions, not on every commit.) |
| 5 | Defects were not corrected promptly | `a7cd864` empties `src/App.tsx`; restored in `1674d35` after **45 days** | A "less satisfactory" state persisted in the source for six weeks with no visible reaction (user impact unavailable). |
| 6 | Much early "change" is not adaptation | 89 same-day commits on 2025-11-20 (5,364 gross lines, 1,576 of them in just two commits: `f301e31` `database.ts` and `007957d` `scripts/typecheck.ts`); 7 "refactor"-labelled commits are 1-3-line edits | Commit counts overstate the amount of responsive change. |
| 7 | Incomplete adaptation left behind | stubs "needs to be rewritten for Laravel API" in 3 files at V3, 2 files still at V6 | The environment changed (backend swap) but adaptation of some modules is not evidenced as finished. |

## Confounders and unavailable evidence
* **Unavailable:** requirements/user feedback/issue tracker, release schedule, usage/traffic, incident history, deployment logs. Whether the system "became less satisfactory" cannot be assessed.
* The project may be a cohort-specific product for a 2026 intake ("SkillTech Cohort 2026" in `index.html`); a calendar-bound product could rationally stop changing after its intake date - **not verifiable**.
* Work may exist outside this repository (other clones, hosting panel edits, a private fork); only pushed history is visible. `origin` shows no later commits.
* One dominant author identity; change pace may reflect personal availability.
* Dates are author dates and trust the committer's clock.

## Assessment
During 2025-11-15 → 2026-01-15 the system was changed continuously and for adaptive reasons (platform, hosting, payments, SEO/privacy), consistent with the law.
From mid-January 2026 change becomes episodic and small, and since 2026-07-20 there is none. This is **consistent with the law only if** the system
still satisfies its (unknown) users; if its environment keeps moving (payment API versions, browsers, PHP/Laravel security releases - note PHP/Laravel/React ranges have not been
touched since being introduced), the observed cessation would predict growing dissatisfaction. The repository neither confirms nor refutes this.
