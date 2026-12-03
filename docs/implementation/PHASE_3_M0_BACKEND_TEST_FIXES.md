# Phase 3 M0: Backend Test Failure Fixes

**Date:** 2026-12-01
**Baseline:** `a8bd010`, the live head of `main` when checked
**State of the fix:** Committed locally as `f90a4a3` on `fix/m0-enrollment-pricing-tests` (two test files only). Not pushed

## Result

- The 8 failing tests now pass. All 481 backend tests passed, run in five batches.
- The cause was in the test expectations. Application code was not changed.
- **M0 is not complete.** The fix is not on `main`, and CI still does not start.

## 1. Baseline check

| Item | Finding |
|---|---|
| Checked-out branch | `feature/phase-2-security-and-stability`, not `main` |
| Commit | `a8bd010`, matching the approved baseline (reached by a fast-forward pull of `main`) |
| Local `main` branch | **Stale, at `d7ac41c`.** Branch from `origin/main`, or update local `main` first |
| Tracked changes before this work | None |

The code under test is the baseline commit, so the investigation switched no branch. The fix branch was created from `a8bd010` afterwards, to commit.

## 2. The eight failing tests

Each failed on its first whole-number amount. The message was `Failed asserting that 500 is identical to 500.0` (with the values below).

| # | Test file | Test | First failing value | Whole amounts affected |
|---|---|---|---|---|
| 1 | [EnrollmentQuoteTest](../../backend/tests/Feature/EnrollmentQuoteTest.php) | `test_the_quote_splits_the_price_into_the_fee_and_the_balance` | `500` | 500, 20, 480 |
| 2 | same | `test_the_fee_is_zero_when_none_is_configured` | `0` | 0, 300 |
| 3 | same | `test_the_fee_never_exceeds_the_course_price` | `150` | 150, 150, 0 |
| 4 | same | `test_a_negative_stored_fee_is_treated_as_zero` | `0` | 0, 200 |
| 5 | same | `test_a_changed_fee_applies_to_the_next_quote` | `20` | 20, 75, 325 |
| 6 | [EnrollmentFeeSettingTest](../../backend/tests/Feature/EnrollmentFeeSettingTest.php) | `test_the_fee_can_be_set_to_zero` | `0` | 0 |
| 7 | same | `test_the_public_settings_show_the_current_fee_without_sign_in` | `20` | 20, 35 |
| 8 | same | `test_the_new_fee_is_used_by_the_enrollment_quote` | `60` | 60, 240 |

## 3. Root cause

All eight share one cause.

1. [EnrollmentPricingController](../../backend/app/Http/Controllers/Api/EnrollmentPricingController.php) and [PlatformSettingsController](../../backend/app/Http/Controllers/Api/PlatformSettingsController.php) return amounts as PHP floats.
2. PHP's JSON encoder writes a float with no fraction without `.0`: `500.0` is sent as `500`. The project does not set `JSON_PRESERVE_ZERO_FRACTION`.
3. The test client decodes `500` as an integer.
4. `assertJsonPath` compares with `assertSame`, which is strict about type. Integer `500` is not identical to float `500.0`.

| Possible layer | Verdict |
|---|---|
| Application logic | Not the cause. The amounts returned are the expected values |
| Database values | Not the cause. Course prices are two-decimal columns and the fee is a stored string; both read correctly |
| Serialization | Normal JSON behaviour. JSON has one number type |
| Test expectations | **The cause.** They expected a PHP float type to survive a JSON round trip |

The tests arrived in commit `a15db35` (merged by #133), after the last change to either controller, so they did not match the code when added.

## 4. Fix

18 assertion lines in two test files now expect integers for whole amounts. A three-line note was added to each class comment so the mistake is not repeated.

| File | Change |
|---|---|
| `backend/tests/Feature/EnrollmentQuoteTest.php` | 13 assertion lines, class comment |
| `backend/tests/Feature/EnrollmentFeeSettingTest.php` | 5 assertion lines, class comment |

Example:

```php
// Before
->assertJsonPath('balance_due', 480.0);
// After
->assertJsonPath('balance_due', 480);
```

**The tests are not weaker.** Each still requires the exact value and an exact type. No test or assertion was removed. The fractional assertion (`45.5`) is unchanged. [RoleAccessTest](../../backend/tests/Feature/RoleAccessTest.php) already expected a whole amount as an integer.

**Rejected alternative:** adding `JSON_PRESERVE_ZERO_FRACTION` to the controllers. It would change API responses only to satisfy the tests, and the browser reads `500` and `500.0` as the same number.

No calculation, rounding, payment logic, locking, schema or configuration was changed.

## 5. Tests executed

PHP 8.4.11, PHPUnit 11.5.44, in-memory SQLite, memory limit 128 MB. A local development server was running during the runs and was left alone.

### 5.1 Affected files, run separately

| Run | File | Tests | Result | Time |
|---|---|---|---|---|
| Before fix | EnrollmentQuoteTest | 11 | 5 failed | 16 s (first run) |
| Before fix | EnrollmentFeeSettingTest | 11 | 3 failed | 3 s |
| After fix | EnrollmentQuoteTest | 11 | Passed, 42 assertions | 2 s |
| After fix | EnrollmentFeeSettingTest | 11 | Passed, 40 assertions, 1 deprecation | 2 s |

**Time limit:** the first attempt ran both "before" files in one command, which passed 30 seconds and was stopped. The quote file had finished; the fee file was then run on its own.

### 5.2 Strictness check

Run on a scratch copy of the baseline with the updated tests. The project's code was not altered.

| Deliberate defect | Quote file | Fee file |
|---|---|---|
| Quoted balance off by 0.01 | 5 failed | 1 failed |
| Fee sent as text instead of a number | 5 failed | 4 failed |
| Code restored | Passed | Passed |

### 5.3 Regression: every default-suite test, once

| Batch | Area | Test classes | Tests | Result | Time |
|---|---|---|---|---|---|
| 1 | Pricing, payments, settings | Configuration, CachedConfiguration, PaymentBalance, BalancePaymentInitiation, PaymentGatewaySettings, PaymentInitiationAuth, PaymentInitiationIdempotency, PaymentVerification, PaystackWebhook, EnrollmentQuote, EnrollmentFeeSetting | 115 | Passed | 15 s |
| 2 | Roles, access, restrictions | RbacMatrix, RoleAccess, RoleRefusal, ManualRestriction, EnrollmentAccessService, EnrollmentContentAccess, SecurityControls, RateLimiter, AccountStatus | 54 | Passed | 4 s |
| 3 | Administrators, sign-in, proxies | AdminActivation, AdminAuditLog, AdminPrivilege, AdminProtection, AuthRoleMismatch, Auth, LoginThrottle, PasswordReset, SessionSecurity, ProductionSeeding, TrustedProxyConfig, TrustedProxy | 155 | Passed | 29 s |
| 4 | Uploads and files | UploadHardening, UploadValidation, ResourceFileAccess, ProtectedMaterial, LessonContentAccess, LessonFileAccess, DownloadLimitAndLink, SubmissionFile | 89 | Passed | 9 s |
| 5 | Remainder and unit | ApplicationBoot, AssignmentDeletion, CourseDeletion, CourseSlugRedirect, Example (feature and unit), GradedSubmission, InstructorOwnership, ProposedRetentionMigration, SessionsApi, UserDeletion | 68 | Passed | 5 s |
| **Total** | | | **481** | **Passed**, 3,596 assertions | |

Each batch was run from `backend/` as:

```
php vendor/bin/phpunit --do-not-cache-result --filter '(?<![A-Za-z])(<Name>Test|<Name>Test)::'
```

Code style (Pint) passed on both changed files.

**Recheck at commit time: did not finish.** The two files, unchanged since the passing runs, were run again before the commit and exceeded the time limit (12 s, then 28 s for the quote file). A unit test that does not load the framework took 1.4 s, and the machine had 0.3 of 7.7 GB of memory free. The likely cause is memory pressure; this was not proven.

### 5.4 Not run

| Check | Reason |
|---|---|
| MySQL concurrency suites | Not part of the default run; no MySQL test environment was used |
| Whole suite in one process (`composer test`) | Likely to exceed the time limit; see risk 3 |
| Frontend tests, type check, lint, build | No frontend file changed |
| GitHub Actions | The fix is not pushed |

## 6. Remaining failures and risks

**Failures:** none in the tests run.

| # | Risk | Evidence | Suggested follow-up |
|---|---|---|---|
| 1 | `main` still has the 8 failures | Fix is committed locally only | Push the branch, review, merge |
| 2 | CI does not start | Latest `main` runs, including `a8bd010`, end in `startup_failure` | Member 2: find the cause |
| 3 | A single-process full run may run out of memory | An earlier run on a copy of this commit stopped at 128 MB in `UploadHardeningTest`; batches stayed at or below 80 MB. Not rechecked here | Set the test memory limit |
| 4 | Batch 3 is close to the time limit | 29 s of 30 s | Split it |
| 5 | The quote can return amounts with floating-point residue | The controller subtracts floats. The same PHP expression gives `199.99 - 20.10 = 179.89000000000001` and `0.30 - 0.10 = 0.19999999999999998`. Not exercised through the endpoint; no test covers it | Separate change: compute in minor units, with tests |
| 6 | The enrolment fee has no decimal-place or upper limit | Validation is `required`, `numeric`, `min:0` (code reading, not tested) | Decide the rule with risk 5 |
| 7 | PHPUnit 12 will not read the invalid-fee data provider | Deprecation notice: it is declared in a doc comment. Present before this fix | Use an attribute |

Risk 5 does not change what a student is charged: payment start calculates its own amount from the course price, fee and stored balance. The enrolment screen displays at most two decimals.

## 7. Is M0 ready for M1a?

**Not yet.** The test blocker is fixed on a local branch, but M0 has other acceptance criteria in the [Phase 3 plan](PHASE_3_ADMIN_PORTAL_IMPLEMENTATION_PLAN.md).

| M0 criterion | State |
|---|---|
| Backend tests pass | Met on the local fix branch; **not on `main`** |
| Frontend tests pass | Passed (95) in the preparation run earlier on 2026-12-01; not rerun |
| CI starts, runs both suites and reports | **Not met** |
| Admin frontend owner (PD-13) and test-fix owner (O-6) confirmed | Not recorded |
| Any Phase 2 work held elsewhere declared | Not recorded |
| Branches start from `main` | Local `main` is stale |
| Lint dependency installed; MySQL baseline recorded | Not done |

M1a **development** can begin from a branch that contains this fix. M1a should **not be merged** until the fix is on `main` and a baseline is recorded there, by CI or by agreed local evidence (PD-16).

The plan was not edited. Its sections 3.1 and 3.12 describe the state before this work.
