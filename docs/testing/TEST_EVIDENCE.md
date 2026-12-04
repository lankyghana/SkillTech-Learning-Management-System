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

## Frontend Suite

Initial run:

```text
Test Files 32 failed
Tests no tests
Error: Failed to load url .../SkillTech-Learning-Management-System/src/setupTests.ts
```

Root-cause fix:

- `setupFiles` in `vitest.config.ts` now uses an absolute path resolved from the repository root.

Retest and final result must be recorded after rerunning the suite.
