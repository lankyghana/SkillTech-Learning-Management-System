# Repository root cleanup

Issue: [#97](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/97)

## Baseline check

The issue names a stale root `CourseController.php`, two lint dumps, `tsc-exitcode.txt`, and `commit_each.sh`. I checked the current PR base (`origin/main`, commit `122a9bb`) with `git ls-tree -r --name-only origin/main`. None of those five paths is tracked on that base. The root duplicate and scratch files have already been removed from the current mainline; this change does not copy or restore files from older local branches. `scripts/` remains the home for maintained project scripts.

The remaining gap was prevention: the root `.gitignore` did not cover the specifically named lint and type-check scratch outputs. It now ignores those exact legacy filenames and common ESLint/TypeScript output variants. No application source or runtime behavior changes.

## Verification

- `git ls-tree -r --name-only origin/main` confirmed the five named tracked paths are absent at the PR base.
- The root production build and TypeScript check completed successfully on this base during the #105 performance measurement. Vite generated deployment assets; those generated changes were restored before committing.
- CI already runs frontend lint, type-check, build, backend Pint and the backend test suite (`.github/workflows/ci.yml`).

The full backend/frontend test suites were not rerun for this ignore-only change. Since the stale files were already absent from the base, there were no application files to delete and no test behavior changed.

## Follow-up under #21

A later check of `main` (commit `1e77d26`) found that `CourseController.php`, `commit_each.sh` and `tsc-exitcode.txt` were in fact still tracked at the repository root; the baseline above was taken against a different base. They were removed under [#21](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/21) after confirming nothing in the repository references them. The root `.gitignore` now also ignores any `*.php` file at the root and common `tmp-*`/lint/type-check output names, so they cannot be re-added by accident.
