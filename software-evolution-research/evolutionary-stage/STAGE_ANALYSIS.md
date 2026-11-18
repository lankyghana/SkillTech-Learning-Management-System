# Evolutionary stage analysis

**Model used:** the staged model of the software life cycle (Rajlich & Bennett, 2000): *initial development → evolution → servicing → phase-out → closedown*.
In this model **evolution** means substantial, requirement-driven change (new functionality, architectural change), **servicing** means only tactical change (bug fixes, small adaptations) because the
system's architecture/knowledge no longer supports cheap evolution or the business no longer wants it, **phase-out** means no servicing and the system runs as-is, **closedown** means withdrawal.
The model is a classification aid; the repository contains no statement of the owner's intent, so every label below is an *inference from change patterns*.

**Observation date:** 2026-11-18 (machine date of this analysis). Repository state: the latest **application-source** commit is `19bd7d3` (2026-07-20; `git ls-remote origin` run 2026-11-18T12:19Z showed `main` there; commits added afterwards only contain this research folder and are not counted as development; the Copilot PR ref `refs/pull/1/*` is the only other ref).

## Conclusion (summary)

> **The application left its *evolution* stage around V4 (2026-01-07 / 2026-01-15) and is best described as being in an early, low-activity ***servicing*** stage - and for the last 121 days effectively
> *inactive* in application-source development (no application commits since 2026-07-20).** This is an evidence-based interpretation of change patterns, not a confirmed statement of the owner's intentions. Confidence: **moderate-low** - the history is only 247 days long, has one dominant author identity, and has no release, issue or usage data. Phase-out and
> closedown are **not evidenced** (there is no announcement, deprecation or archival; the repository is not archived as far as Git can show).

An honest alternative reading, which the data cannot exclude: the project is **still in evolution but stalled** (paused by its sole developer) rather than deliberately serviced.

## Timeline of stages inferred from the history

| Period | Mainline commits | Gross source churn | Dominant change type | Stage inferred |
|---|---|---|---|---|
| 2025-11-15 → 2025-11-27 (V1 → V3, plus the 11-27 follow-ups) | 104 (incl. 89 per-file commits on 11-20) | 24,655 lines (+18,328 / −6,327) | new functional families, platform replacement | **Initial development** (an imported baseline, then fast build-out and a re-platforming) |
| 2026-01-02 → 2026-01-07 (V3 → V4) | 4 | 12,570 lines (+11,106 / −1,464) | payments, balances, certificates, sessions, admin tools, MySQL/hosting fixes | **Evolution** - the main functional expansion; end-of-day `e81f273` is the feature-complete shape |
| 2026-01-14 → 2026-01-15 | 15 | 122 lines (+108 / −14) | slug URLs, header fixes, small API change | Evolution tail / early servicing |
| 2026-01-15 → 2026-06-05 | **0 (141 days)** | 0 | - | dormancy |
| 2026-06-05 → 2026-07-20 (from `a7cd864`, which precedes V5, to V6) | 14 | 859 lines (+620 / −239) | deployment config, performance, webhook, enrollment-fee setting, regression repair | **Servicing-like** (small adaptive/corrective/perfective changes) |
| 2026-07-20 → 2026-11-18 | **0 application commits (121 days)** | 0 | - | inactive (application source) |

(Churn = added + deleted counted-source lines, summed over the mainline commits of each row from `metrics/raw/COMMIT_SERIES.csv`. The 2025-11-25 Laravel commit `ecff53f` falls inside the first row. Rows 3 and 5 together total 981 lines = the post-V4 churn quoted elsewhere.)

### What the 29 commits after V4 changed (analyst classification of each commit's diff - a judgement)

| Class | Commits | Count |
|---|---|---|
| Perfective (small feature/quality improvements) | `944c155 4b4e633 7a4b69e 521955c 550cd5d 77604d0 ded2205 5cb9cf3 a7cd864 ce3296d 7fe4b79 1674d35 5da3aeb` | 13 |
| Corrective (defect fixes) | `df7dc94 5a47e3c d5bb060 ba15932 11ba28d 3c49b6e` | 6 |
| Adaptive (environment/tooling/deployment, webhook integration) | `3cfc2ba 5822bb0 10ccfc6 508a943 44b6d4a 19bd7d3` | 6 |
| No functional source change (build output, no-ops) | `c53d848 ae85527 55bc837 ceea53e` | 4 |

Largest post-V4 commit: `1674d35`, +265 net LOC. Largest pre-V4 commit: `3e8cb40`, +7,072. No post-V4 commit changes architecture or introduces a new subsystem.
Two of the 13 "perfective" commits (`a7cd864`, `1674d35`) also carry a regression and its repair (the empty `App.tsx`, 45 days).

## Indicators

| Indicator | Evidence | Points toward |
|---|---|---|
| Recency of activity | last application-source commit 2026-07-20; 121 days with no application commit; 14 commits in the last ~180 days (Jun-Jul 2026 only) | servicing / inactivity |
| Rate of growth | +2.2% LOC (+420) in 194 days after V4 vs +601.8% in 247 days overall (`GROWTH_ANALYSIS.md`) | servicing |
| Size of changes | median post-V4 commit touches 1 source file; the largest post-V4 commit is +265 net LOC | servicing |
| Architectural change | none after V3 (`ecff53f`); only payment-gateway strategy and SPA-hosting arrangements at V4 | servicing |
| Commit mix | after V4: 13 perfective / 6 corrective / 6 adaptive / 4 non-functional (above) | servicing (mixed) |
| Feature additions still occurring | webhook (`5822bb0`), enrollment-fee setting (`1674d35`), admin date override (`7fe4b79`) | evolution (weak - small features) |
| Non-code artefacts last touched | README, `docs/`, CI workflows and **all** PHP tests last changed 2026-01-07 (`3e8cb40`); frontend tests 2025-11-27 (`b73e14b`); `CONTRIBUTING.md` 2025-11-20 | servicing / neglect (documentation and tests frozen at V4 while code kept changing) |
| Tests | 17 defined cases, unchanged since V4; CI (`ci.yml` at V6) runs lint, `tsc --noEmit` and build - **no test step**; no test touches the post-V4 features | low investment in change-safety → servicing-like |
| Release management | no tag or release during the studied history; no CHANGELOG; version `1.0.0` never bumped (root `package.json`). The annotated tag `v1.0.0` on `19bd7d3` was created on 2026-11-18, after the studied history, so it is not evidence of release practice during development | unavailable / informal process |
| Knowledge/ownership | one dominant author identity (137 of 140 commits), two bot commits on an unmerged branch | single-maintainer risk (servicing indicator in the staged model) |
| Technical debt visible | stale root `CourseController.php`, double CORS middleware, duplicate migrations, stub comments, tracked lint dumps, undeclared `dompurify`, committed build output, empty `App.tsx` for 45 days | servicing / decaying "evolvability" |
| Dependency currency | no existing dependency range changed in any selected version (V1 → V6) | servicing (no upgrade effort) |
| Phase-out / closedown signs | none (no deprecation notice, no archived repo, no final-release note) | **not evidenced** |

## Why not "evolution"?
* The functional expansion that characterises evolution is concentrated in the first 53 days; the later work is small and mostly environmental.
* Documentation, tests and CI - the assets that make *further* evolution safe - have not been updated since V4.

## Why not "phase-out" or "closedown"?
* Phase-out requires that no servicing is performed. Servicing was performed as recently as June-July 2026 (14 commits), and the remote is not archived in anything Git can show.
* There is no statement of decommissioning. A 121-day silence could be a quiet period in a seasonal product, a stalled project, or the end of a student project - **unavailable** from Git.

## Threats to validity and unavailable evidence
* **History length:** 247 days and 8 months of history is too short to observe a full life cycle; stage models are normally applied to multi-year histories.
* **Imported baseline:** the repository starts with a 55-file import, so "initial development" before 2025-11-15 is invisible; V1-V3 may not be the true beginning.
* **Single developer and possible academic/cohort context:** activity may follow personal or academic calendars; a cohort-specific product (the landing page says "SkillTech Cohort 2026") may be
  deliberately frozen after launch.
* **Not visible in Git:** production usage, user count, support requests, issue tracker, deployment logs, whether the Vercel or the cPanel path is live, work in other repositories or clones.
* **Remote may be ahead of what was inspected:** only `git ls-remote` was used (read-only, no fetch); it showed `main` at `19bd7d3` (before the research commits), but forks and unpushed work are invisible.
* **Classification is subjective:** the 29-commit classification above is the analyst's reading of diffs; commit messages are unreliable (e.g. `80e3129`, `a7cd864`, `1674d35` do not describe their content).

## What would change the conclusion
* New application-source commits adding features or refactoring after 2026-07-20 → back to **evolution**.
* A README/CHANGELOG/archival notice stating end of support → **phase-out/closedown**.
* Issue-tracker or deployment data showing active bug-fix demand → firm **servicing**.
