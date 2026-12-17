# Test Evidence

## Evidence Record

| Date | Build/Branch | Test Area | Command/Procedure | Result | Evidence |
|---|---|---|---|---|---|
| 2026-12-04 | `test/document-testing-evidence` | Frontend suite configuration | `npm run test:run` | Failed before fix; Vitest could not resolve `src/setupTests.ts` | Terminal output recorded in this session |
| 2026-12-04 | `test/document-testing-evidence` | Frontend suite retest | `npm run test:run` | 320 passed; 1 payment-currency formatting defect found | Terminal output recorded in this session |
| 2026-12-04 | `test/document-testing-evidence` | Payment management tests | `npm run test:run -- src/__tests__/pages/admin/PaymentManagement.test.tsx` | Passed: 19/19 tests | Terminal output recorded in this session |
| 2026-12-04 | `test/document-testing-evidence` | Complete frontend suite | `npm run test:run` | Passed: 32 files, 321 tests | Terminal output recorded in this session |
| 2026-12-04 | `test/document-testing-evidence` | Frontend lint/typecheck/build | `npm run lint`; `npm run typecheck`; `npm run build` | Passed | Terminal output recorded in this session |
| 2026-12-04 | `test/document-testing-evidence` | Submission file backend tests | `php artisan test --filter=SubmissionFileTest` | Passed: 11 tests, 108 assertions | PHP memory limit 512 MB |
| 2026-12-04 | `test/document-testing-evidence` | Complete backend suite | `php artisan test` | Passed: 669 tests, 5528 assertions | PHP 8.2; SQLite |
| 2026-12-04 | `test/document-testing-evidence` | Backend style lint | `php vendor/bin/pint --test` | Passed after formatting `routes/api.php`; 295 files checked | Pint output recorded in this session |
| 2026-12-17 | `security/87-regression-testing` | QA-02 (#87) regression: type check | `npm run typecheck` | Passed | `screenshots/regression-typecheck.jpg` |
| 2026-12-17 | `security/87-regression-testing` | QA-02 (#87) regression: build | `npm run build` | Passed | `screenshots/regression-build.jpg` |
| 2026-12-17 | `security/87-regression-testing` | QA-02 (#87) regression: frontend suite | `npm run test:run` | 770 passed, 1 failed (admin dashboard money-shortening test) | `screenshots/regression-frontend-tests.jpg` |
| 2026-12-17 | `security/87-regression-testing` | QA-02 (#87) regression: lint | `npx eslint src` | Failed: 1 error (course details page function over 300 lines), 10 warnings. `npm run lint` does not run: its `--ext` option is rejected by the installed ESLint | Terminal output recorded in this session |
| 2026-12-17 | `security/87-regression-testing` | QA-02 (#87) regression: backend suite | `php artisan test` | 1461 passed, 1 failed: `InstructorProfileTest` photo test, because the PHP GD extension is not installed on this machine | Terminal output recorded in this session |
| 2026-12-17 | `security/87-regression-testing` | QA-02 (#87) regression set | Regression set document: critical paths, manual checks M1 to M6, fixed-defect cases | Automated checks rerun 2026-12-17; see document | `Regression_Testing_Results.docx` |

## Frontend Suite

### 2026-12-04: initial run

```text
Test Files 32 failed
Tests no tests
Error: Failed to load url .../SkillTech-Learning-Management-System/src/setupTests.ts
```

Root-cause fix:

- `setupFiles` in `vitest.config.ts` now uses an absolute path resolved from the repository root.

Retest result: 32 files and 321 tests passed (see the Evidence Record above).

### 2026-12-17: regression run (QA-02, #87)

Command: `npm run test:run` on branch `security/87-regression-testing`.

```text
Test Files 1 failed | 78 passed (79)
Tests      1 failed | 770 passed (771)
```

- The failing test is the admin dashboard money-shortening check (`dashboardFigures.test.ts`). It expects `GHS 1.5M` and does not get it.
- All other frontend tests pass, including the critical-path tests for authentication, enrolment, payment, content access, submission and grading.
- Evidence: `screenshots/regression-frontend-tests.jpg`.
- The failure is not fixed. It stays open until the money-shortening output or its test is corrected.
