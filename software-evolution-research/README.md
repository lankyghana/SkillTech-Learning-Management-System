# Software-evolution research pack - Cohort Enrollment Platform

Prepared for the DCIT 321 *Software Evolution* assignment. This folder contains **findings, measurements and evidence only**; it is not the written assignment.

* Repository studied: existing local clone, not re-cloned. `origin` is now `https://github.com/lankyghana/SkillTech-Learning-Management-System.git`; the analysis was run against the previous location `.../Cohort-Enrollment-System-CES-.git` (same history; `ls-remote` on 2026-11-18 showed `main` = `19bd7d3`).
* History covered: 2025-11-15 → 2026-07-20 (247 calendar-date days, 140 commits across all refs up to `19bd7d3`, 137 on the first-parent mainline up to `19bd7d3`). The six "versions" are analyst-selected snapshots, **reconstructed from history and not official releases**. No tag existed during the analysis; the repository now contains one annotated tag, `v1.0.0` on `19bd7d3` (= V6), created on 2026-11-18 at the owner's request **after** the investigation. It marks that single commit only; V1-V5 are untagged and no measurement depends on the tag.
* **Latest application-source commit: `19bd7d3` (2026-07-20)** - the end of the studied history. Commits made later (the `4ae4e75` … series of script, metric, evidence and documentation commits) change only `software-evolution-research/`; where this pack says "inactive" or "no commits" it means **application-source development**, not all repository commits.
* Nothing in the application was modified. No checkout, worktree, fetch, tag or branch was created; all analysis reads Git objects directly (`ls-tree`, `cat-file`, `show`, `log`, `diff`, `diff-tree`, `grep`, plus one read-only `ls-remote`).
  Everything under `software-evolution-research/` was added in separate documentation/script commits after the analysis (no application file changed; verified with `git diff --name-only 19bd7d3..main`).

## The six versions

| | Commit | Date (UTC) | One-line characterisation |
|---|---|---|---|
| V1 | `c0fe1e1` | 2025-11-15 | Root commit: React SPA + Supabase, no tests, 2,750 LOC |
| V2 | `0810cd1` | 2025-11-20 | End of Supabase era: instructor role, curriculum, assignments, Paystack inline checkout, 9,440 LOC |
| V3 | `ecff53f` | 2025-11-25 | Laravel API replaces Supabase (largest architectural change); partially migrated, 10,428 LOC |
| V4 | `e81f273` | 2026-01-07 | Payments/balances/certificates/sessions, MySQL fixes, 17 tests, 18,879 LOC |
| V5 | `5822bb0` | 2026-06-09 | After 141-day gap: slug URLs, cPanel file, rate limiting, payment webhook - **but `src/App.tsx` is an empty file in the source tree** (frontend routes N/A, not zero), 19,004 LOC |
| V6 | `19bd7d3` | 2026-07-20 | Latest application-source commit (later tagged `v1.0.0`): router restored, enrollment-fee setting, payments index, cPanel copy step, 19,299 LOC |

Selection rationale and rejected candidates: [`evidence/SELECTED_COMMITS.md`](evidence/SELECTED_COMMITS.md).

## Folder guide

| Path | Content |
|---|---|
| `release-notes/RELEASE_NOTES_V1.md … V6.md` | One retrospective release note per version: features, new functionality, backend, frontend, database, dependencies, bug fixes, architecture, quality, limitations, evidence commits |
| `metrics/VERSION_METRICS.csv` | The eight requested metrics (+ sub-splits) for V1-V6 |
| `metrics/VERSION_COMPARISON.md` | Side-by-side table, deltas, per-span churn, complexity proxies, caveats (generated) |
| `metrics/GROWTH_ANALYSIS.md` | Growth by version, month and commit; concentration of growth (generated) |
| `metrics/measure_versions.py` | **Reproducible measurement script** (stdlib Python; read-only Git) |
| `metrics/complexity_proxies.py`, `metrics/generate_reports.py`, `metrics/versions.tsv` | Complexity proxies, report generator, version list |
| `metrics/COMPLEXITY_PROXIES.csv`, `metrics/raw/` | Proxy values; per-commit series (`COMMIT_SERIES.csv`, `COMPLEXITY_SERIES.csv`), per-version directory detail |
| `lehman-laws/CONTINUING_CHANGE.md`, `INCREASING_COMPLEXITY.md`, `CONTINUING_GROWTH.md` | Supporting and contradicting evidence for each law, with commit references |
| `evolutionary-stage/STAGE_ANALYSIS.md` | Stage classification (staged model) from recent activity and history patterns |
| `evidence/SELECTED_COMMITS.md`, `GIT_HISTORY.md`, `FEATURE_TIMELINE.md`, `METHODOLOGY.md` | Candidates and selection, full commit table, dated feature events, definitions/limitations |

## Headline findings (details and caveats are in the files)

* Size grew **7.0×** (2,750 → 19,299 non-blank source LOC), but ~97% of the net growth had happened by 2026-01-07; after V4 growth was +2.2% (+420 LOC) in 194 days.
* One architectural break: **Supabase → Laravel** at V3 (Supabase references 28 → 0 files). V3 was a partial migration (10 frontend endpoint families without backend routes; stubbed services).
* Activity is bursty: 104 of 137 mainline commits are in Nov 2025 (89 on a single day, generated per-file commits); no commits Dec 2025 or Feb-May 2026; **no application-source commit since 2026-07-20** (121 days at 2026-11-18; `main` was unchanged on `ls-remote` before the research commits were added).
* Notable defects found in history: public registration accepted `role=admin` at V3 (fixed `3e8cb40`); `src/App.tsx` empty in the source tree for 45 days (`a7cd864` → `1674d35`; the committed V5 build nevertheless contains the routes, so the build came from a non-empty copy that was never committed); several commit messages do not describe their content.
* Lehman: **Continuing Change** - partially supported (strong until Jan 2026, weak afterwards); **Increasing Complexity** - supported V1→V4, flat after (proxies are crude); **Continuing Growth** - supported V1→V4, not after.
* Stage: **late evolution → early, low-activity servicing, with prolonged application-source inactivity** - an evidence-based interpretation of change patterns, **not** a confirmed statement of the owner's intentions (moderate-low confidence; single author, short history, no usage/issue data).

## Reproduce

```bash
cd software-evolution-research/metrics
python measure_versions.py   --repo ../.. --versions versions.tsv --out VERSION_METRICS.csv --details raw/version_details.json
python measure_versions.py   --repo ../.. --series 19bd7d3 --first-parent --out raw/COMMIT_SERIES.csv
python complexity_proxies.py --repo ../.. --versions versions.tsv --out COMPLEXITY_PROXIES.csv
python complexity_proxies.py --repo ../.. --series 19bd7d3 --first-parent --out raw/COMPLEXITY_SERIES.csv
python generate_reports.py   --repo ../..
```
Requires Python ≥ 3.8 and `git`. To study a different commit, edit `metrics/versions.tsv` (labels are free text).
The scripts were validated by recomputing frontend LOC (V1, V6), backend LOC (V6), Supabase LOC (V1) and test-case counts (V6) independently with `git archive` + `grep`; results matched exactly.

## Methodology in brief (full version: `evidence/METHODOLOGY.md`)

1. Enumerate branches, tags, commits, diff statistics and structural changes; choose versions by structural change, not by calendar or commit count.
2. Apply one fixed definition of *source file / LOC / modules / dependencies / migrations / tests* to every commit; exclude dependencies, build output, lock files, docs and media.
3. Read file lists, routes, migrations and diffs between versions to write release notes; label every claim by evidence level (diff / message / inferred).
4. Evaluate the three laws with the measured series plus commit-level evidence, listing supporting and contradicting items separately.
5. Treat the README and commit messages as claims to check, never as proof.

## Honest limits

* LOC is a size proxy; complexity figures are regex-based proxies; modules are directories.
* **Nothing was built, installed or run.** Whether any version worked, and test pass/fail status, are **unavailable**.
* No issue tracker, release notes, user or deployment data are in Git; user satisfaction (central to Lehman's laws) is **unavailable**.
* History starts from an imported 55-file baseline; earlier work is unavailable. One dominant author identity.
* The six-version selection is a judgement; alternatives are discussed in `evidence/SELECTED_COMMITS.md`.
* Machine date used for "days since the last application-source commit": 2026-11-18.
* Day counts are **differences of UTC calendar dates** (V1→V6 = 247 days; 248 if both end dates are counted). Elapsed-time floors differ by one day for some spans (see `evidence/METHODOLOGY.md`).
