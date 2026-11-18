# Methodology

## 1. Scope and constraints followed

| Constraint | How it was met |
|---|---|
| Use the existing clone, do not clone again | All commands ran with the existing repository as `--repo`. |
| Do not modify application source or the working tree | Only read-only Git plumbing was used (`rev-list`, `ls-tree`, `cat-file`, `show`, `log`, `diff`, `diff-tree`, `grep`, `ls-remote`). **No checkout, worktree, fetch, tag, stash or branch was created.** Objects are read directly from the object database. All output is under `software-evolution-research/`. |
| Do not invent releases or create tags | No tag existed when the investigation was run (`git tag -l` was empty) and Git holds no GitHub-release data. The six "versions" are analyst-selected snapshots of existing commits, labelled V1-V6 only inside this research folder; **no tag was created by the investigation**. A single annotated tag `v1.0.0` (on `19bd7d3` = V6) was created afterwards at the owner's request; it is an official marker of that one commit, not of the reconstructed versions. |
| Real hashes and dates | Every date is the commit's *author date* (ISO 8601, UTC; author and committer dates are identical for all mainline commits except `80e3129`, committed 18 min after authoring). |
| Do not assume the README is right | The README was treated as a claim to be checked, never as evidence. Example: the V1 README lists Recharts and jsPDF in its tech stack, but no file in `src/` references either package at V1, V2 or V6. |
| Unknown stays unknown | Anything that Git cannot show is marked **unavailable** in the documents (test results, deployed behaviour, user counts, issue/PR history, who the contributors are, work done before 2025-11-15). |

## 2. Repository identity

* Remote `origin` today: `https://github.com/lankyghana/SkillTech-Learning-Management-System.git`. The analysed clone previously pointed at `https://github.com/lankyghana/Cohort-Enrollment-System-CES-.git` (the repository was moved/renamed; history unchanged, `main` = `19bd7d3` on `ls-remote`).
* Branches: local `main`, `origin/copilot/update-github-actions-workflow`. During the analysis local `main` = `origin/main` = `19bd7d3`; `main` has since gained commits that only add this research folder.
  `git ls-remote origin` (run 2026-11-18T12:19Z) shows `refs/heads/main` still at `19bd7d3`, plus `refs/pull/1/head`
  (= the Copilot branch tip `d9ec09b`). The Copilot branch was never merged into `main`.
* Tags: none during the analysis; a single annotated `v1.0.0` on `19bd7d3` was created later (2026-11-18) at the owner's request and is not used here. Studied history (up to `19bd7d3`): 140 commits reachable from all refs; 138 on `main`; 137 on the first-parent mainline. Commits after `19bd7d3` only add `software-evolution-research/` and are excluded from every series and count.
* Authors (as recorded): `lankyghana` 137, `copilot-swe-agent[bot]` 2, `Daniel Kwadwo Takyi` 1.
  Whether these identities are the same person is **unavailable** from Git.
* The root commit (`c0fe1e1`, 2025-11-15) already contains 55 source files and 11,662 inserted lines;
  anything developed before it is not in this repository's history.

## 3. How the six versions were chosen

1. Enumerate all commits, per-commit diff statistics and structural changes (`git log --all`, `--shortstat`,
   `ls-tree` counts per top-level directory).
2. Identify *structural* change points rather than calendar points: change of architecture, first appearance of
   a role/feature family, first tests, big migration batches, deployment-model changes, dormancy gaps.
3. Reject commits that only look big: the 89 commits of 2025-11-20 are tiny per-file commits; `a7cd864` is mostly
   committed build output; the final four commits of 2026-07-20 are build/deploy housekeeping.
4. Select six, covering the whole 247-day (calendar-date difference) history. The candidate table and reasons are in
   [`SELECTED_COMMITS.md`](SELECTED_COMMITS.md).

Selection is a judgement; other defensible sets exist (alternatives are listed in `SELECTED_COMMITS.md`).
Because every mainline commit was also measured, any other commit can be substituted by editing
`metrics/versions.tsv` and re-running the scripts.

## 4. Measurement definitions (identical for every commit)

Implemented in `metrics/measure_versions.py` (stdlib-only Python 3) and `metrics/complexity_proxies.py`.

| Metric | Definition |
|---|---|
| **Source file** | Tracked file with extension `.ts .tsx .js .jsx .mjs .cjs .php .sql .css .sh`, not excluded below. |
| **LOC** | Non-blank physical lines of source files. Comments are *included* (comment stripping is language-specific; not attempted). Physical lines including blanks are also stored (`raw_*`). |
| **Frontend LOC** | Source files under `src/` (includes tests under `src/`). |
| **Backend LOC** | Source files under `backend/` (Laravel) **plus** `supabase/` (SQL + edge functions, the Supabase-era backend). Reported separately as `loc_backend_laravel` and `loc_backend_supabase`. |
| **Other LOC** | Remaining source files (root configs such as `vite.config.ts`, `scripts/`, `tools/`, `commit_each.sh`, and a stray root `CourseController.php`). |
| **Total source LOC** | Frontend + Backend + Other. |
| **Source files** | Count of the files above. |
| **Modules** | Distinct directories that directly contain at least one source file. A purely structural count (not a functional-module count). Frontend/backend splits are also stored. |
| **Dependencies** | Direct declarations only: root `package.json` (`dependencies` + `devDependencies`), `backend/package.json`, and `backend/composer.json` (`require` + `require-dev`, excluding `php` and `ext-*`). Transitive counts from `package-lock.json` / `composer.lock` are stored separately. |
| **DB migrations** | `backend/database/migrations/*.php` + `supabase/migrations/*.sql`. `supabase/schema.sql` is a snapshot (counted in `schema_snapshot_files`), and `docs/laravel-migrations/*` are documentation templates - neither is a migration. |
| **Automated tests** | *Defined* test cases found statically: JS/TS lines starting `it(` / `test(` (incl. `.skip`/`.only`); PHP methods named `test*` or annotated `#[Test]`/`@test`. Test files = files under `__tests__/`, `*.test.*`, `*.spec.*`, `backend/tests/`. **No test was run; pass/fail is unavailable.** |

### Exclusions (dependencies, generated files, build outputs, compiled assets)

`node_modules/`, `vendor/`, `dist/`, `build/`, `coverage/`, `storage/` (any depth); `backend/public/app/`
(the committed Vite production build - 77 files at V6); `backend/bootstrap/cache/` (generated);
`*.min.js`, `*.map`; `package-lock.json`, `composer.lock`; `docs/` and `knowledge/` (documentation, including the
PHP template copies in `docs/laravel-migrations/`); every non-source extension (`.md .json .yml .html .txt`,
images, fonts, `.htaccess`, etc.).

### Known measurement limitations

* **Framework scaffold is counted.** From V3 the backend LOC includes Laravel scaffold files that appear to be
  largely framework defaults (at V6: `backend/config/*.php` = 1,179 non-blank lines; `welcome.blade.php` = 270).
  They were not removed because they cannot be proven unmodified without line-by-line review.
* **Hand-maintained but machine-like files are counted.** `src/types/database.ts` (1,252 lines at V2) mirrors the
  Supabase schema; the file header says it is "kept in sync with supabase/schema.sql", so it is treated as source.
* **Supabase-era "backend LOC" is not comparable with Laravel-era backend LOC.**
* **V5 anomaly.** `src/App.tsx` is a 0-byte file at V5 (see `release-notes/RELEASE_NOTES_V5.md`); frontend routes at V5 are
  therefore reported as **N/A (unavailable), not zero**: routes cannot be enumerated from an empty file, and zero measurable routes is not evidence of zero functionality.
  The V5 source would not compile as committed (inferred, nothing was built); the committed bundle contains route strings, but what was deployed or served cannot be established from Git alone.
* **LOC ≠ effort or value**, and commit counts are distorted by the 89 same-day per-file commits on 2025-11-20.
* **Complexity proxies** (`complexity_proxies.py`) are crude regex counts, not validated complexity metrics.
* Lines/commits attributed to a "fix" are taken from commit messages and diffs; commit messages are
  frequently generic and sometimes do not describe the content (e.g. `1674d35`).

## 5. Reproducing the numbers

```bash
cd software-evolution-research/metrics
python measure_versions.py   --repo ../.. --versions versions.tsv --out VERSION_METRICS.csv --details raw/version_details.json
python measure_versions.py   --repo ../.. --series 19bd7d3 --first-parent --out raw/COMMIT_SERIES.csv
python complexity_proxies.py --repo ../.. --versions versions.tsv --out COMPLEXITY_PROXIES.csv
python complexity_proxies.py --repo ../.. --series 19bd7d3 --first-parent --out raw/COMPLEXITY_SERIES.csv
python generate_reports.py   --repo ../..          # rewrites VERSION_COMPARISON.md, GROWTH_ANALYSIS.md, evidence/GIT_HISTORY.md
```

Python 3.8+ and `git` on `PATH` are the only requirements; nothing is installed or executed from the repository.

### Validation performed

* Frontend LOC at V1 (2,219) and V6 (11,550), Laravel backend LOC at V6 (7,352), Supabase LOC at V1 (455) and the
  test-case counts at V6 (3 JS + 14 PHP) were recomputed independently with `git archive` + `grep -c` and matched
  the script exactly.
* **Day counts** are differences of UTC calendar dates (`date(later) - date(earlier)`), not floors of elapsed time. Spans V1→V6: 5, 5, 43, 153, 41 days (total 247; V4→V6 194). Elapsed-time floors would give 5, 4, 43, 152, 40. Per-day rates divide by these calendar-date days. "17 active days" are 17 of 248 dates when both end dates are counted.
* The first-parent mainline (137 commits) is used for time series because the topological order interleaves a
  side-line commit (`bac56fc`, a licence-text change dated 2025-11-16 on the pre-merge lineage), which would create
  an artificial LOC dip-and-recovery at the merge `c5e210c`.

## 6. Sources of qualitative evidence

Release-note statements come from (a) file lists and diffs between the six commits, (b) the route lists in
`src/App.tsx` and `backend/routes/api.php`, (c) migration and schema content, (d) `package.json` /
`composer.json` differences, (e) commit messages (explicitly labelled "per commit message" where the diff was not
verified). Statements that the diff contradicts or cannot confirm are flagged.
