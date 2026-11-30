# Phase 2.0–2.9: push and team handoff

Date: 2026-11-29

**Push status: pushed on 2026-11-29** to `feature/phase-2-security-and-stability`: the commits up to `bdeef3f`, followed by the commit that updates this report. Comments were added to 12 issues (section 2). None was closed.

**This work is not production-ready.** Independent reviews, migration approval, a frontend rebuild and the release blockers below are all open.

## 0. Combined with `feature/sys-02-rbac`

`feature/sys-02-rbac` (commit `90d0877`, "Implement role-based access control", by Asiedu-Messiah) was pushed on 2026-11-29. It conflicted with this branch in 17 files. It is merged into this branch (merge commit `b049a38`). That merge changed neither that branch nor `main`.

### Team decisions applied

| Topic | Result |
|---|---|
| Instructor requests another instructor's record | **403**. A student requesting another student's record gets 404 |
| Who may edit or delete an assignment | **An admin, or the instructor of its course.** An assignment without a course belongs to its creator |
| Route protection | **Named permissions with a route matrix** (`config/rbac.php`, from `feature/sys-02-rbac`), with ownership policies behind it |

### Other choices made while merging

**Asiedu-Messiah and Member 3: please confirm these.** The three decisions above did not cover them.

| Topic | Result | Source |
|---|---|---|
| Deleting a course | Admins only (the other branch also allowed its instructor). The route moved to `admin.manage` | This branch |
| Listing course resources | Enrolled students, the course instructor and admins, under a new `course.resources.read` permission (the other branch: students only) | This branch |
| Refused user-management requests | Still written to the audit log, now by the permission middleware | This branch |
| Reading a submission | A student can read only their own. **This branch had no ownership check here; the merge closes that gap** | Other branch |
| Payment link for a non-student account | Refused with 403. The payment is still recorded | Other branch |
| Private file downloads | New `signed_routes` list in the matrix; each controller checks access itself | New |
| Refusal format | 403 returns `{"code":"FORBIDDEN","message":"Forbidden."}` | Other branch |

Tests changed to match: in the other branch's `RoleAccessTest`, three instructor cases now expect 403 instead of 404, and its `RbacMatrixTest` now checks `signed_routes`. Here, `PaymentVerificationTest` expects 403 for the non-student link, and `InstructorOwnershipTest` follows the new assignment rule.

### Changes on GitHub just before the push

- Pull request #116 merged `feature/sys-02-rbac` into `main` (merge commit `e45ac7b`, 09:06 UTC, by the lankyghana account). `main` then had the same files as `90d0877`, which this branch already contains. A trial merge of the new `main` into this branch changed no file.
- Until this branch is merged, `main` does not have the three team decisions as combined here: it returns 404 to another instructor, and lets a course's instructor delete the course. It also lacks the Phase 2 fixes.

### Open pull request #117 conflicts

`chore/qd-01-coding-standards` (pull request #117, Asiedu-Messiah) was open at the time of the push. A trial merge with this branch reports conflicts in 16 files: in `backend/app/Http/Controllers/Api/`, `AssignmentController`, `AuthController`, `CertificateController`, `CourseController`, `CourseResourcesController`, `PaymentController`, `StudentAssignmentController`, `SubmissionController`, `UploadController`, `UserController` and `WebhookController`; also `HandleCors.php`, `EnvEditor.php` (deleted on this branch), `routes/api.php`, `routes/console.php` and `SessionsApiTest.php`. **Agree the merge order before merging either.**

### Deploy workflow

The workflow on `main` still deploys the frontend to Vercel with `--prod` on every push to `main`. The push created by #116 produced a failed run entry with no jobs, so it did not run then. Commit `8224b53` makes it manual once this branch is merged. **Merging this branch before other work would close that path first.**

## 0A. Combined with `main` (2026-11-30)

`main` (`310d296`) is merged into this branch. It had gained pull requests #122 (one enrollment access service), #124 (security controls), #117 (coding standards) and #125 (Vercel workflow removed). Git reported conflicts in 26 files. Most came from the new code style, which was applied to the older versions before merging again.

### Please confirm

**Asiedu-Messiah and Member 3:** these choices change behaviour that one of the two sides had.

| Topic | Result | Before |
|---|---|---|
| Manual course lock | `ACCESS_RESTRICTED`, so a student who owes nothing yet is not sent to pay. Once the balance is also overdue: `OUTSTANDING_BALANCE` with `manually_restricted` | `main` answered `OUTSTANDING_BALANCE` for every lock. Two tests from #122 were changed |
| Where restrictions are decided | `EnrollmentAccessService`, now also for lesson material. Installment rules therefore apply to it too | This branch used `CourseAccess` and two balance middleware, which are removed |
| Course dashboard | Refused to a blocked student, as on `main` | This branch showed it without the course material. One test was changed |
| Sign-in limit | `LoginThrottle` only | `main` also applied `throttle:auth` (5 a minute, successful sign-ins included). One test from #124 was changed |
| Password reset requests | `reset-requests` limiter | `main` used `throttle:auth`. The same test was changed |
| Payment limit | Counted per signed-in user | `main` counted every caller of these public routes by address. Found by a concurrency test; one line fixed and a test added |
| Deploy workflow | Deleted, as on `main`. Its test was removed | This branch had made it manual. The statements about it in section 0 and in the Phase 2.4 to 2.9 reports are out of date |

Also fixed: Git merged both copies of `Setting::setValues()` without reporting a conflict, which stopped PHP with a fatal error.

### Needs fixing

- **Frontend, restricted students (Member 6):** `CourseDashboard.tsx` shows "Course not found or you are not enrolled" for any refusal. `Resources.tsx` and `LiveSession.tsx` show the request error instead of the server's message.
- **Frontend bundle (Member 6):** `backend/public/app` has not been rebuilt.
- **Payment limits:** visitors who are not signed in still share 10 requests a minute per address, which a whole campus network can share. Paystack webhooks are limited to 30 a minute per sending address. Decide whether both suit real traffic.
- **CI:** GitHub Actions runs end in `startup_failure`, so no check has run on GitHub.

### Checks on the merged code

Run locally on PHP 8.4 (the CI job specifies 8.2): the backend suite, the MySQL concurrency tests on MySQL 8.4, the code style check, and the frontend lint, type check, tests and a build into a separate folder. Results are in pull request #118.

## 1. Branch

`feature/phase-2-security-and-stability`, created from `main` at `d7ac41c`. It did not exist locally or remotely before. At `bdeef3f` it held 23 commits beyond `d7ac41c`: 22 by lankyghana (including the first version of this report) and 1 by Asiedu-Messiah. `main` has since moved to `e45ac7b` (section 0).

## 2. GitHub issues inspected and matched

Inspected: 38 open issues assigned to lankyghana (#2, #3, #4, #6, #7, #8, #9, #11, #13, #28–#50, #61, #62, #63, #78, #98, #99) and 10 related issues not assigned to that account (#5, #12, #16, #20, #24, #25, #57, #66, #70, #71).

Every match is **partial**. None should be closed.

| Issue | Done | Still open |
|---|---|---|
| #3 | Logout revocation, no self-registered admins, session expiry, sign-in limits, password reset, account-status restriction blocks sign-in | Email verification neither built nor formally deferred; overdue or manual course restriction does not block sign-in; frontend not rebuilt |
| #4 | Permission matrix, permission middleware and ownership policies (combined work). Co-assigned: Asiedu-Messiah | Review of the combined matrix; frontend rebuild |
| #8 | Private storage, entitlement checks, upload validation | Frontend work (F1, F5, F6); old public files stay public until `resources:secure-files` is run with approval; uploads are not scanned. Co-assigned: abigailnanama |
| #9 | Audit records for administrator events | No viewer; restriction, notice and payment-configuration changes not recorded; the database does not enforce append-only |
| #11 | No double counting; deletion guards | Database cascades remain until the proposed migration is approved; quizzes not built. Co-assigned: Dadzie15 |
| #30 | Deactivate and reactivate API, deletion guard | No UI controls (F7); only administrator events audited |
| #31 | Invitation-based administrator grant | Only administrator-related role changes audited; permissions are fixed in configuration |
| #33 | Manual lock preserved and enforced | No API to apply, override or remove a lock; no reason or audit; old automatic `access_locked` flags stay set after payment |
| #41 | Every API route is listed in the matrix and checked by a test (combined work). Co-assigned: Asiedu-Messiah | Refusals recorded only for `/api/users`; review pending |
| #44 | Lost-payment fix; totals recomputed | No installments; earlier damaged data not repaired; no refund handling. Co-assigned: Dadzie15 |
| #45 | Server-side verification, constant-time webhook signature check, amount and currency mismatch rejected | Mismatches are not logged; canonical verify path not settled; no Paystack test-mode run |
| #78 | Instructor ownership with tests; the instructor screens' services call no admin-only routes. Co-assigned: Asiedu-Messiah | Quality lead sign-off pending; not checked in a browser |

Comments posted: [#3](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/3#issuecomment-7253635248), [#4](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/4#issuecomment-7253636894), [#8](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/8#issuecomment-7253638508), [#9](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/9#issuecomment-7253640220), [#11](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/11#issuecomment-7253641075), [#30](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/30#issuecomment-7253642229), [#31](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/31#issuecomment-7253642953), [#33](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/33#issuecomment-7253643903), [#41](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/41#issuecomment-7253644698), [#44](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/44#issuecomment-7253645442), [#45](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/45#issuecomment-7253646347), [#78](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/78#issuecomment-7253647811).

Not matched: #98 (CORS not consolidated), #99 (behaviour changed, so not a refactor), #47 and #48 (only related: overdue status is derived per request, without audit), #63 (no UI).

## 3. Commits

| # | Hash | Message |
|---|---|---|
| 1 | `8224b53` | ci: require a manual, guarded run for production deployment |
| 2 | `d44e88a` | test: add shared platform fixtures and block unfaked outbound requests |
| 3 | `8286142` | feat(admin): require emailed activation for admins and protect accounts (#31, #30, #9) |
| 4 | `71c626a` | feat(auth): expire sessions and limit sign-in attempts (#3) |
| 5 | `8dca726` | feat(auth): reset passwords with a single-use emailed link (#3) |
| 6 | `8b8238a` | fix(payments): verify payments server-side and prevent lost balances (#45, #44, #11) |
| 7 | `0c99469` | fix(payments): validate gateway settings and stop rewriting .env |
| 8 | `0e048b6` | fix(access): derive overdue blocking per request and keep manual locks (#33) |
| 9 | `265d894` | fix(files): serve course material privately and validate uploads (#8) |
| 10 | `e95e597` | fix(assignments): enforce course ownership and protect submissions (#78, #4, #8, #11) |
| 11 | `7fa3bf7` | fix(courses): refuse to delete courses that hold records (#11) |
| 12 | `b3113fc` | fix(security): trust only explicitly configured proxy addresses |
| 13 | `05d14d6` | chore(config): document the new environment settings |
| 14 | `ffeecd5` | fix(config): keep test accounts out of production seeding |
| 15 | `3e2cbbf` | chore(database): propose restrict-on-delete rules for review (#11) |
| 16 | `ef066ae` | test(concurrency): check payments and sign-in limits against MySQL (#44, #3) |
| 17 | `5b2d29c` | feat(frontend): add password reset and administrator activation screens (#3, #31) |
| 18 | `765d86f` | fix(frontend): end a leftover session before guest checkout (#3) |
| 19 | `8930a9b` | docs: add the Phase 2 implementation and review reports |
| 20 | `2017acd` | fix(assignments): let the course instructor edit and delete assignments (#78) |
| – | `90d0877` | Implement role-based access control (Asiedu-Messiah) |
| 21 | `b049a38` | chore(rbac): merge feature/sys-02-rbac and reconcile access rules (#4, #41, #78) |

Commit 3 also relates to #3. The numbered commits have lankyghana as both author and committer.

## 4. Changes

Pushed. Each item passes its targeted tests and is **awaiting independent review**:

- Payments: server-side verification, concurrency-safe settlement, validated gateway settings.
- Sign-in and accounts: session expiry, sign-in limits including accented email addresses, password reset, invitation-based administrator activation, account protection, audit records.
- Access and data: role permission matrix, ownership policies, private course files, upload validation, submission protection, course deletion guards, overdue and manual restrictions.
- Platform: trusted proxy configuration, manual deployment workflow, production-safe seeding.
- Frontend source: password reset and activation screens, leftover-token fix, instructor portal changes. **The served bundle (`backend/public/app`) is the build from `feature/sys-02-rbac`. It does not include the screens or fix added on this branch, and it was not checked here.**
- A proposed retention migration in `backend/database/migrations-proposed/`. `migrate` does not run it, and it is **not approved**.

## 5. Tests

### On the combined code (`b049a38`; the backend suite was rerun on `bdeef3f` with the same result)

| Check | Result |
|---|---|
| Full backend suite (unit and feature, in-memory SQLite) | 418 tests, 3214 assertions, passed |
| `PaymentConcurrencyTest` (local MySQL 8.4.8, REPEATABLE-READ) | 19 tests, 224 assertions, passed (77 s) |
| `LoginThrottleConcurrencyTest` (same server) | 14 tests, 72 assertions, passed (54 s) |
| `tsc --noEmit` | Passed |
| Full frontend suite | 14 passed, **2 failed** |

The two frontend failures:

- `LoginForm.test.tsx`: `/password/i` matches both the field and the "Show password" button.
- `LandingPage.test.tsx`: `window.matchMedia is not a function` in the test environment. It fails the same way on this branch before the merge.

### Before the merge

- Each of the first 19 commits was checked in a separate directory: PHP syntax and application start-up passed, and the tests each commit adds or changes passed. At commit 1 alone, `SessionsApiTest` has one error that also exists on `main`; commit 2 fixes it.
- At commit 20: 406 backend tests passed.
- `feature/sys-02-rbac` on its own: 26 backend tests, 481 assertions, passed.
- ESLint on the 11 frontend files changed here: 0 errors, 1 warning (`EnrollmentSuccess.tsx:90`, hook dependencies). Not rerun after the merge.

Not run: a build, browser tests, security scans, dependency audit, Paystack in test or live mode, real email, staging or production, MariaDB or PostgreSQL.

## 6. Files changed

227 files differ from `d7ac41c`, including the rebuilt frontend assets. See the appendix, grouped by commit.

## 7. Database migrations

Required **before** the new code serves requests, after Member 7 approval:

- `2026_11_28_000001_create_admin_invitations_table.php`
- `2026_11_28_000002_create_security_audit_logs_table.php`

Apply only these two, each with `--path`. The repository cannot build a fresh MySQL database because of a known migration-order problem. No migration was applied to any shared or production database.

Before deployment, with approval for any correction:

- Run the administrator audit (R-00, `PHASE_2_5_ADMIN_AUDIT_PROCEDURE.md`).
- Run query P (Phase 2.8, section 6) to find enrollments whose paid amount differs from confirmed payments. It is read-only.
- Review old `access_locked` flags and email addresses with non-ASCII characters.
- Take a backup and test a restore.

## 8. Configuration

- `APP_ENV=production` and an `https` `FRONTEND_URL`.
- Real mail settings and sender.
- `ADMIN_EMAILS` (protects accounts only; it never grants the administrator role).
- `TRUSTED_PROXIES`, listing only confirmed proxies.
- A persistent, shared `CACHE_STORE`. The database store needs the `cache` and `cache_locks` tables.
- A running queue worker.
- Payment keys and `PLATFORM_CURRENCY`.
- Optional session and invitation settings (see `backend/.env.example`).
- Refresh the configuration and route caches after deployment.
- GitHub `production` environment settings (Phase 2.7, section 13) before the Deploy workflow is used.

## 9. Member 3: security review (pending)

- Independent review of trusted proxy handling (R-02). Not yet done.
- Review of payment authorization and concurrency (R-01), sign-in limits (R-04) and gateway settings (R-03).
- Review of the combined permission matrix and the choices in section 0.
- Decisions: whether to trust fewer forwarded headers; whether to revoke the old server token when a new student starts in the same browser (with Member 6); whether to encrypt gateway secrets, record changes and ask for the password again.
- R-00, a possible administrator escalation on the live system, still needs verification.

## 10. Member 6: frontend integration and rebuild (pending)

- Review the frontend changes, including `PHASE_2_4_MEMBER_6_FRONTEND_CONTRACTS.md` and items F1–F9.
- Many refusals now use the 403 body in section 0. Check any screen that reads the old message.
- Only admins can delete courses. `instructorService.deleteCourse` still exists; remove or hide any instructor control that uses it.
- Handle the second-tab case of the leftover-token fix.
- Fix the two failing frontend tests.
- Rebuild `backend/public/app` from the combined source and release it **together with** the backend.

## 11. Member 7: database review (pending)

- Approve the two migrations in section 7.
- Review the proposed restrict-on-delete migration.
- Review the locking strategy (Phase 2.9, section 3.3).
- Confirm the production engine, version, isolation level and cache tables.

## 12. Member 9: independent retesting (pending)

- Rerun both concurrency tests on another machine and on the production database engine.
- Rerun the backend and frontend suites on the combined branch.

Also pending: Member 4 (payment test review, staging checkout and webhook, including `BALANCE_CHANGED`), Member 5 (release ownership, query P) and Member 8 (documentation updates). Release blockers B1–B11 are tracked in Phase 2.8 and Phase 2.9, section 17.2.

## 13. Excluded and incomplete work

Not committed:

- `git-history.txt` (unrelated).
- `docs/implementation/PHASE_1_BACKEND_ASSESSMENT.md` (Phase 1, outside this scope). Some Phase 2 reports link to it, so that link is broken on this branch.
- A new frontend build from the combined source.
- Resolving the conflicts with pull request #117.

Not built or not settled:

- The open items in section 2.
- Frontend items F1–F9, apart from what commits 17 and 18 cover.
- Repair of data already affected by R-01, and a process for refunds or overpayments.
- Known risks: locking is verified only on MySQL 8.4.8; long lock waits are untested; rate limits other than sign-in are not exact under simultaneous requests; repeated wrong passwords can lock an account for 15 minutes for everyone.

The Phase 2 reports describe the branch before the merge. Where they differ from section 0, section 0 and `docs/RBAC.md` apply.

## 14. Deployment confirmation

**This work ran no deployment**, applied no migration to a shared or production database, changed no production data, opened no pull request and did not change `main`. The only merge it made was the one in section 0, into this branch.

The push created a failed workflow run entry with no jobs. The newest deployment recorded on GitHub when checked was dated 2026-01-02. Hosting services configured outside GitHub were not checked.

## Appendix: files changed by commit

Paths are relative to the repository root. `A` added, `M` modified, `D` deleted. The merge commit is listed against commit 20, so it includes the files brought in from `feature/sys-02-rbac`, with renamed build assets shown as added and deleted.

### 1. `8224b53`

- M `.github/workflows/deploy.yml`
- A `backend/tests/Unit/DeploymentWorkflowTest.php`

### 2. `d44e88a`

- A `backend/tests/Concerns/CapturesMail.php`
- A `backend/tests/Concerns/CreatesPlatformData.php`
- M `backend/tests/Feature/SessionsApiTest.php`
- M `backend/tests/TestCase.php`

### 3. `8286142`

- A `backend/app/Http/Controllers/Api/AdminActivationController.php`
- M `backend/app/Http/Controllers/Api/AuthController.php`
- M `backend/app/Http/Controllers/Api/UserController.php`
- M `backend/app/Http/Middleware/EnsureActiveEnrollment.php`
- M `backend/app/Http/Middleware/RoleMiddleware.php`
- A `backend/app/Mail/AdminActivation.php`
- A `backend/app/Models/AdminInvitation.php`
- A `backend/app/Models/SecurityAuditLog.php`
- M `backend/app/Models/User.php`
- M `backend/app/Providers/AppServiceProvider.php`
- A `backend/app/Support/AccountChangeRefused.php`
- A `backend/app/Support/AccountLinks.php`
- A `backend/app/Support/AccountProtection.php`
- A `backend/app/Support/AdminInvitations.php`
- A `backend/app/Support/AdminPassword.php`
- A `backend/app/Support/AuditTrail.php`
- A `backend/config/admin.php`
- M `backend/config/app.php`
- A `backend/config/security.php`
- A `backend/database/migrations/2026_11_28_000001_create_admin_invitations_table.php`
- A `backend/database/migrations/2026_11_28_000002_create_security_audit_logs_table.php`
- M `backend/database/seeders/AdminUserSeeder.php`
- A `backend/resources/views/emails/admin-activation.blade.php`
- M `backend/routes/api.php`
- M `backend/routes/console.php`
- A `backend/tests/Feature/AdminActivationTest.php`
- A `backend/tests/Feature/AdminPrivilegeTest.php`
- A `backend/tests/Feature/AdminProtectionTest.php`
- A `backend/tests/Feature/UserDeletionTest.php`

### 4. `71c626a`

- M `backend/app/Http/Controllers/Api/AuthController.php`
- M `backend/app/Providers/AppServiceProvider.php`
- A `backend/app/Support/EmailKey.php`
- A `backend/app/Support/LoginThrottle.php`
- A `backend/app/Support/SessionPolicy.php`
- M `backend/routes/api.php`
- A `backend/tests/Feature/LoginThrottleTest.php`
- A `backend/tests/Feature/SessionSecurityTest.php`

### 5. `8dca726`

- M `backend/app/Http/Controllers/Api/AuthController.php`
- A `backend/app/Http/Controllers/Api/PasswordResetController.php`
- M `backend/app/Providers/AppServiceProvider.php`
- M `backend/routes/api.php`
- A `backend/tests/Feature/AdminAuditLogTest.php`
- A `backend/tests/Feature/PasswordResetTest.php`

### 6. `8b8238a`

- M `backend/app/Http/Controllers/Api/PaymentController.php`
- M `backend/app/Http/Controllers/Api/WebhookController.php`
- A `backend/app/Support/Payments/GatewayUnavailableException.php`
- A `backend/app/Support/Payments/PaymentSettlement.php`
- M `backend/app/Support/Payments/PaystackGateway.php`
- A `backend/app/Support/Payments/StudentPaymentLock.php`
- A `backend/tests/Feature/PaymentInitiationAuthTest.php`
- A `backend/tests/Feature/PaymentVerificationTest.php`
- A `backend/tests/Feature/PaystackWebhookTest.php`

### 7. `0c99469`

- M `backend/app/Http/Controllers/Api/PaymentGatewayController.php`
- M `backend/app/Models/Setting.php`
- D `backend/app/Support/EnvEditor.php`
- M `backend/app/Support/Payments/GatewaySettings.php`
- A `backend/config/payments.php`
- A `backend/tests/Feature/PaymentGatewaySettingsTest.php`

### 8. `0e048b6`

- M `backend/app/Http/Controllers/Api/BalanceController.php`
- M `backend/app/Http/Middleware/EnsureEnrollmentBalanceCleared.php`
- M `backend/app/Http/Middleware/EnsureSessionEnrollmentBalanceCleared.php`
- A `backend/app/Policies/CoursePolicy.php`
- A `backend/app/Support/CourseAccess.php`
- A `backend/tests/Feature/AccountStatusTest.php`
- A `backend/tests/Feature/ManualRestrictionTest.php`

### 9. `265d894`

- M `backend/app/Http/Controllers/Api/CourseController.php`
- A `backend/app/Http/Controllers/Api/CourseFileController.php`
- M `backend/app/Http/Controllers/Api/CourseResourcesController.php`
- M `backend/app/Http/Controllers/Api/CourseSessionsController.php`
- M `backend/app/Http/Controllers/Api/CurriculumController.php`
- M `backend/app/Http/Controllers/Api/SessionsController.php`
- M `backend/app/Http/Controllers/Api/StudentCoursesController.php`
- M `backend/app/Http/Controllers/Api/UploadController.php`
- M `backend/app/Http/Controllers/Api/UserProfileController.php`
- M `backend/app/Http/Middleware/HandleCors.php`
- M `backend/app/Providers/AppServiceProvider.php`
- A `backend/app/Rules/FileContent.php`
- A `backend/app/Support/DownloadLinks.php`
- A `backend/app/Support/LessonFiles.php`
- A `backend/app/Support/ResourceFiles.php`
- A `backend/app/Support/UploadRules.php`
- A `backend/config/downloads.php`
- M `backend/routes/api.php`
- M `backend/routes/console.php`
- A `backend/tests/Feature/DownloadLimitAndLinkTest.php`
- A `backend/tests/Feature/LessonContentAccessTest.php`
- A `backend/tests/Feature/LessonFileAccessTest.php`
- A `backend/tests/Feature/ResourceFileAccessTest.php`
- A `backend/tests/Feature/UploadHardeningTest.php`
- A `backend/tests/Feature/UploadValidationTest.php`

### 10. `e95e597`

- M `backend/app/Http/Controllers/Api/AssignmentController.php`
- M `backend/app/Http/Controllers/Api/StudentAssignmentController.php`
- M `backend/app/Http/Controllers/Api/SubmissionController.php`
- M `backend/app/Models/Assignment.php`
- M `backend/app/Models/Submission.php`
- A `backend/app/Models/SubmissionFile.php`
- A `backend/app/Policies/AssignmentPolicy.php`
- A `backend/app/Support/AssignmentFiles.php`
- A `backend/app/Support/Submissions.php`
- M `backend/routes/api.php`
- A `backend/tests/Feature/AssignmentDeletionTest.php`
- A `backend/tests/Feature/GradedSubmissionTest.php`
- A `backend/tests/Feature/InstructorOwnershipTest.php`
- A `backend/tests/Feature/ProtectedMaterialTest.php`
- A `backend/tests/Feature/SubmissionFileTest.php`

### 11. `7fa3bf7`

- M `backend/app/Http/Controllers/Api/CourseController.php`
- A `backend/tests/Feature/CourseDeletionTest.php`

### 12. `b3113fc`

- A `backend/config/trustedproxy.php`
- A `backend/tests/Feature/TrustedProxyTest.php`

### 13. `05d14d6`

- M `backend/.env.example`

### 14. `ffeecd5`

- A `backend/config/seeding.php`
- M `backend/database/seeders/DatabaseSeeder.php`
- A `backend/database/seeders/DevelopmentSeeder.php`
- A `backend/tests/Feature/CachedConfigurationTest.php`
- A `backend/tests/Feature/ConfigurationTest.php`
- A `backend/tests/Feature/ProductionSeedingTest.php`
- A `backend/tests/fixtures/cached_config_probe.php`

### 15. `3e2cbbf`

- A `backend/database/migrations-proposed/2026_11_28_000001_restrict_historical_record_deletes.php`
- A `backend/tests/Feature/ProposedRetentionMigrationTest.php`

### 16. `ef066ae`

- A `backend/tests/Concurrency/ConcurrencyTestCase.php`
- A `backend/tests/Concurrency/LoginThrottleConcurrencyTest.php`
- A `backend/tests/Concurrency/PaymentConcurrencyTest.php`
- A `backend/tests/Concurrency/worker.php`

### 17. `5b2d29c`

- M `src/App.tsx`
- A `src/__tests__/AccountLinks.test.tsx`
- A `src/components/auth/NewPasswordForm.tsx`
- A `src/lib/apiError.ts`
- M `src/pages/admin/StudentManagement.tsx`
- M `src/pages/admin/UserManagement.tsx`
- A `src/pages/auth/ActivateAdmin.tsx`
- M `src/pages/auth/ResetPassword.tsx`

### 18. `765d86f`

- A `src/__tests__/LeftoverSession.test.tsx`
- M `src/pages/onboarding/EnrollmentSuccess.tsx`
- M `src/store/authStore.ts`

### 19. `8930a9b`

- A `docs/implementation/PHASE_2_1_DATA_INTEGRITY_AND_ACCESS_CONTROL.md`
- A `docs/implementation/PHASE_2_2_REMAINING_BACKEND_RISKS.md`
- A `docs/implementation/PHASE_2_3_FINAL_BACKEND_HARDENING.md`
- A `docs/implementation/PHASE_2_4_DEPLOYMENT_READINESS.md`
- A `docs/implementation/PHASE_2_4_MEMBER_6_FRONTEND_CONTRACTS.md`
- A `docs/implementation/PHASE_2_5_ADMIN_AUDIT_PROCEDURE.md`
- A `docs/implementation/PHASE_2_5_CRITICAL_RELEASE_FIXES.md`
- A `docs/implementation/PHASE_2_6_FINAL_SECURITY_REMEDIATION.md`
- A `docs/implementation/PHASE_2_7_AUTHENTICATION_AND_ADMIN_SECURITY.md`
- A `docs/implementation/PHASE_2_8_FINAL_RELEASE_READINESS.md`
- A `docs/implementation/PHASE_2_9_PAYMENT_CONCURRENCY_AND_REMAINING_FIXES.md`
- A `docs/implementation/PHASE_2_CRITICAL_FIXES.md`

### 20. `2017acd`

- M `backend/app/Http/Controllers/Api/AssignmentController.php`
- M `backend/app/Policies/AssignmentPolicy.php`
- M `backend/tests/Feature/AssignmentDeletionTest.php`
- M `backend/tests/Feature/InstructorOwnershipTest.php`
- M `docs/implementation/PHASE_2_CRITICAL_FIXES.md`

### 21. `b049a38`

- M `backend/app/Http/Controllers/Api/AdminMetricsController.php`
- M `backend/app/Http/Controllers/Api/AssignmentController.php`
- M `backend/app/Http/Controllers/Api/BalanceController.php`
- M `backend/app/Http/Controllers/Api/CertificateController.php`
- M `backend/app/Http/Controllers/Api/CourseController.php`
- M `backend/app/Http/Controllers/Api/CourseResourcesController.php`
- M `backend/app/Http/Controllers/Api/CourseSessionsController.php`
- M `backend/app/Http/Controllers/Api/CurriculumController.php`
- M `backend/app/Http/Controllers/Api/EnrollmentController.php`
- M `backend/app/Http/Controllers/Api/PaymentController.php`
- M `backend/app/Http/Controllers/Api/PaymentGatewayController.php`
- M `backend/app/Http/Controllers/Api/PlatformSettingsController.php`
- M `backend/app/Http/Controllers/Api/SessionsController.php`
- M `backend/app/Http/Controllers/Api/StudentAssignmentController.php`
- M `backend/app/Http/Controllers/Api/SubmissionController.php`
- M `backend/app/Http/Controllers/Api/UserController.php`
- A `backend/app/Http/Middleware/PermissionMiddleware.php`
- M `backend/app/Http/Middleware/RoleMiddleware.php`
- M `backend/app/Policies/AssignmentPolicy.php`
- M `backend/app/Policies/CoursePolicy.php`
- A `backend/app/Policies/SubmissionPolicy.php`
- M `backend/app/Providers/AppServiceProvider.php`
- M `backend/bootstrap/app.php`
- A `backend/config/rbac.php`
- D `backend/public/app/assets/About-BZ8H_JAM.js`
- A `backend/public/app/assets/About-hNLdmew2.js`
- D `backend/public/app/assets/AdminLogin-BgoTVkiy.js`
- A `backend/public/app/assets/AdminLogin-C0mXHlbH.js`
- D `backend/public/app/assets/AdminPageHeader-BvmEyV6W.js`
- A `backend/public/app/assets/AdminPageHeader-C2N-wFW5.js`
- A `backend/public/app/assets/AssignmentSubmissions-CD7LyPd2.js`
- D `backend/public/app/assets/AssignmentSubmissions-DXgmBwHO.js`
- A `backend/public/app/assets/AssignmentView-C6791wKm.js`
- D `backend/public/app/assets/AssignmentView-DNTh3GAX.js`
- D `backend/public/app/assets/Assignments-9ogf1H8d.js`
- A `backend/public/app/assets/Assignments-B4l_QuCO.js`
- D `backend/public/app/assets/Assignments-DYOvDEJc.js`
- A `backend/public/app/assets/Assignments-DgukOeL4.js`
- A `backend/public/app/assets/Card-BYgFs6NY.js`
- D `backend/public/app/assets/Card-yarrJKEa.js`
- A `backend/public/app/assets/CertificateManagement-CB0Y9JCU.js`
- D `backend/public/app/assets/CertificateManagement-pa-Gf8FW.js`
- A `backend/public/app/assets/Certificates-CZtpMoLr.js`
- D `backend/public/app/assets/Certificates-MWoMvHYd.js`
- A `backend/public/app/assets/CourseCatalog-CxoAs09C.js`
- D `backend/public/app/assets/CourseCatalog-s0YOZXmX.js`
- D `backend/public/app/assets/CourseCreate-CCHZaEx6.js`
- A `backend/public/app/assets/CourseCreate-DVGVHNtR.js`
- D `backend/public/app/assets/CourseCurriculum-COqV5Gbx.js`
- A `backend/public/app/assets/CourseCurriculum-DmniAk8K.js`
- A `backend/public/app/assets/CourseDashboard-CZbpj2X6.js`
- D `backend/public/app/assets/CourseDashboard-UaevFMNT.js`
- A `backend/public/app/assets/CourseDetails-BLjZP0Ke.js`
- D `backend/public/app/assets/CourseDetails-Bvw_odJT.js`
- D `backend/public/app/assets/CourseEdit-RSA_5z6N.js`
- A `backend/public/app/assets/CourseEdit-igR1CwCR.js`
- A `backend/public/app/assets/CourseForm-CJ25qXL8.js`
- D `backend/public/app/assets/CourseForm-Dt7T52Dm.js`
- D `backend/public/app/assets/CourseManagement-BFFxEoXt.js`
- A `backend/public/app/assets/CourseManagement-BxMPTKQr.js`
- D `backend/public/app/assets/CourseStartsSoon-BTkxrLTt.js`
- A `backend/public/app/assets/CourseStartsSoon-Br_lJo5g.js`
- A `backend/public/app/assets/CourseThumbnail-C8zfTSm1.js`
- D `backend/public/app/assets/CourseThumbnail-DMR2kUtx.js`
- D `backend/public/app/assets/CoursesList-BCjOqxLq.js`
- A `backend/public/app/assets/CoursesList-BUzr03Rz.js`
- A `backend/public/app/assets/CreateEditCourse-C-Vpjs9T.js`
- D `backend/public/app/assets/CreateEditCourse-vIHwhLr1.js`
- D `backend/public/app/assets/Creator-BSZewJmk.js`
- D `backend/public/app/assets/CurriculumEditor-CyYDqByF.js`
- A `backend/public/app/assets/CurriculumEditor-DE9OsBLV.js`
- A `backend/public/app/assets/Dashboard-C-5_a4wZ.js`
- A `backend/public/app/assets/Dashboard-CotKFZHw.js`
- D `backend/public/app/assets/Dashboard-DpDkQyid.js`
- D `backend/public/app/assets/Dashboard-Du01Zpaw.js`
- A `backend/public/app/assets/Dashboard-R-YYJpiM.js`
- D `backend/public/app/assets/Dashboard-ve4u0azu.js`
- A `backend/public/app/assets/EnrollmentSuccess-C03U2-5q.js`
- D `backend/public/app/assets/EnrollmentSuccess-CmT33I5k.js`
- A `backend/public/app/assets/HelpCenter-CtsFmQVM.js`
- D `backend/public/app/assets/HelpCenter-DtZZosZZ.js`
- A `backend/public/app/assets/Input-BtBMzRdd.js`
- D `backend/public/app/assets/Input-ktB1pU97.js`
- D `backend/public/app/assets/InstructorLogin-B4FRA75w.js`
- A `backend/public/app/assets/InstructorLogin-DggEKkFb.js`
- D `backend/public/app/assets/LandingPage-CVRf-Kmt.js`
- A `backend/public/app/assets/LandingPage-Dub0myfc.js`
- D `backend/public/app/assets/LiveSession-Cg6VkfAF.js`
- A `backend/public/app/assets/LiveSession-DeqLwmm7.js`
- A `backend/public/app/assets/Login-AtOIc5qq.js`
- D `backend/public/app/assets/Login-BDSdmfWK.js`
- A `backend/public/app/assets/Modal-BfXuv6oY.js`
- D `backend/public/app/assets/Modal-PNgNtjeq.js`
- D `backend/public/app/assets/MyCourses-BQ-qUBoW.js`
- A `backend/public/app/assets/MyCourses-ISINu5uB.js`
- A `backend/public/app/assets/NewAssignment-C6am8EuA.js`
- D `backend/public/app/assets/NewAssignment-D0Ttst1e.js`
- A `backend/public/app/assets/NotFound-CVk_Wy69.js`
- D `backend/public/app/assets/NotFound-DA2oiA6K.js`
- A `backend/public/app/assets/PayBalance-Bkn58DYT.js`
- D `backend/public/app/assets/PayBalance-_HU_yPvh.js`
- D `backend/public/app/assets/PaymentGatewaySettings-D-vaUioo.js`
- A `backend/public/app/assets/PaymentGatewaySettings-D1eoUgyg.js`
- D `backend/public/app/assets/PaymentManagement-Ck24zDCs.js`
- A `backend/public/app/assets/PaymentManagement-LteyCGjA.js`
- D `backend/public/app/assets/PrivacyPolicy-BVUxsXJl.js`
- A `backend/public/app/assets/PrivacyPolicy-dNsgrB0w.js`
- D `backend/public/app/assets/ProfileSettings-BheZGWzw.js`
- A `backend/public/app/assets/ProfileSettings-CkCUSB2j.js`
- D `backend/public/app/assets/Register-DXDQpZqr.js`
- A `backend/public/app/assets/Register-XP7BdD0c.js`
- D `backend/public/app/assets/ResetPassword-DBJ2c7Qq.js`
- A `backend/public/app/assets/ResetPassword-KASqD4zr.js`
- A `backend/public/app/assets/Resources-BxrgWoKS.js`
- D `backend/public/app/assets/Resources-eTaY3_9D.js`
- A `backend/public/app/assets/ScheduleManagement-CmjhAbhA.js`
- D `backend/public/app/assets/ScheduleManagement-jLVSHTJm.js`
- D `backend/public/app/assets/SelectCourse-CWq60gwo.js`
- A `backend/public/app/assets/SelectCourse-uy6RcbjI.js`
- A `backend/public/app/assets/StudentManagement-C0VSDb2v.js`
- D `backend/public/app/assets/StudentManagement-CDd-FlMc.js`
- A `backend/public/app/assets/UserManagement-CQOUDCUx.js`
- D `backend/public/app/assets/UserManagement-CuVH3p7q.js`
- A `backend/public/app/assets/VerifyEmail-C7uxbq2z.js`
- D `backend/public/app/assets/VerifyEmail-DWZKlFuU.js`
- A `backend/public/app/assets/assignments-B6wsqDp8.js`
- D `backend/public/app/assets/assignments-Cacxx-G0.js`
- A `backend/public/app/assets/download-Drt40kGD.js`
- D `backend/public/app/assets/download-FiDICR-z.js`
- D `backend/public/app/assets/eye-HxMeTR-9.js`
- A `backend/public/app/assets/eye-W8nM6Bj0.js`
- A `backend/public/app/assets/format-BwYMBbK6.js`
- D `backend/public/app/assets/format-CQJnE83M.js`
- A `backend/public/app/assets/index-B3vMgh1d.js`
- D `backend/public/app/assets/index-CK0segHQ.js`
- D `backend/public/app/assets/index-DXrxrEhP.css`
- A `backend/public/app/assets/index-DzOTAYdF.css`
- D `backend/public/app/assets/instructor-DXxaBOSI.js`
- A `backend/public/app/assets/instructor-dC7MEXl_.js`
- A `backend/public/app/assets/trending-up-KKic-lYn.js`
- D `backend/public/app/assets/trending-up-TOBuxNar.js`
- D `backend/public/app/assets/useAdminMetrics-C2_EAYA9.js`
- A `backend/public/app/assets/useCourses-BLxqGdRK.js`
- D `backend/public/app/assets/useCourses-TdhCNBFr.js`
- M `backend/public/app/index.html`
- M `backend/public/app/manifest.json`
- M `backend/routes/api.php`
- M `backend/tests/Feature/PaymentVerificationTest.php`
- A `backend/tests/Feature/RbacMatrixTest.php`
- A `backend/tests/Feature/RoleAccessTest.php`
- M `backend/tests/Feature/SessionsApiTest.php`
- M `docs/API.md`
- M `docs/ARCHITECTURE.md`
- A `docs/RBAC.md`
- M `src/App.tsx`
- M `src/components/auth/AdminRoute.tsx`
- M `src/components/auth/InstructorRoute.tsx`
- M `src/components/auth/ProtectedInstructorRoute.tsx`
- M `src/components/layouts/InstructorSidebar.tsx`
- M `src/hooks/useAuth.ts`
- D `src/pages/creator/Creator.tsx`
- M `src/pages/instructor/Dashboard.tsx`
