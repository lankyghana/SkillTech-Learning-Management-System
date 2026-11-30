# Phase 2.5: Critical Release Fixes

**Project:** SkillTech Cohort Enrollment & Learning Management Platform
**Prepared for:** release review (Member 5 and the development team)
**Date:** 2026-11-28
**Base:** branch `main`, commit `d7ac41c`, with the uncommitted changes of Phases 2 to 2.3. Nothing was committed, pushed or deployed. No production system, data or configuration was accessed or changed.
**Builds on:** [Phase 2.4](PHASE_2_4_DEPLOYMENT_READINESS.md). **Operator document:** [Administrator audit procedure](PHASE_2_5_ADMIN_AUDIT_PROCEDURE.md).

## 1. Summary

| Task | Code status | Still needs an authorized person |
|---|---|---|
| Administrator escalation | Fixed in Phase 2; verified here, two related gaps closed, tests added | Production audit |
| Direct `env()` use | Fixed | Check production values before release |
| Configuration cache | Verified locally | Deploy, then optionally cache |
| Deployment automation | Workflow made manual-only in the working tree | Merge; check three dashboards |
| Research archive | Investigated; not recreated | Decide whether to rebuild it |

**The project is still not ready for production** (section 12). Production keeps its current behaviour until this work is reviewed and deployed.

## 2. Initial checks

- `main` equals `origin/main` (`d7ac41c`). No stash. One unrelated bot branch.
- All earlier uncommitted work was preserved.
- No work by another team member on these issues was found in branches or the working tree.
- Phase 2.4 and the Member 6 handoff were the starting point. Phases 2 to 2.3 were searched for passages on these issues rather than reread in full. The handoff needs no change.

## 3. Administrator privilege escalation

### 3.1 Root cause (committed code)

| Location | Behaviour |
|---|---|
| `AuthController::syncEnvAdmin` | On registration and login, set `role = admin` and `status = active` for listed addresses |
| `User::isAdmin` | Returned true for a listed address whatever the stored role |
| `UserController::updateRole`, `bulkRole` | Forced `admin` on any listed account |

Registration does not prove ownership of an address, so whoever registered a listed address first became an administrator.

### 3.2 Position now

Phase 2 had already removed all three behaviours in the uncommitted work. That was verified here and not redone: only the stored role grants rights; the list only stops an **existing** administrator being demoted or deactivated through user management; registration always creates a pending student.

### 3.3 Role assignment paths reviewed

| Path | Result |
|---|---|
| Registration, login | Cannot grant roles. Extra fields such as `role` and `status` are ignored |
| Profile update | Ignores `role` and `status` |
| User management endpoints | Administrators only |
| `app:bootstrap-admin` | Preserved. Server command line only; promotion needs a new password and ends sessions |
| `AdminUserSeeder` | **Gap closed.** It promoted an existing account with the configured address, without ending its sessions, and reset an existing administrator's password on every run. It now only creates a missing account |
| Promotion by an administrator | **Gap closed.** Earlier sessions survived and became administrator sessions. All three endpoints now end them, as the command does |

**Behaviour changes:** a promoted user must sign in again; the seeder no longer updates existing accounts.

No stored role is changed by any code change, so existing `admin` accounts keep access. **However**, a listed account whose stored role is not `admin` has access through the committed code and loses it on deployment (noted in Phase 2 section 2.3). The audit identifies these so that legitimate ones can be granted the role first.

## 4. Direct environment access

When configuration is cached, Laravel does not load `.env`, so `env()` outside `config/` returns nothing.

| Committed location | Values | Now read from |
|---|---|---|
| `PaymentController` | `FRONTEND_URL`, `APP_URL` | `app.frontend_url` |
| `GatewaySettings` | `PAYMENT_GATEWAY`, `PAYSTACK_*`, `BULKCLIX_*` | `config/payments.php` |
| `User` | `ADMIN_EMAILS`, `ADMIN_EMAIL` | `admin.protected_emails` |
| `routes/console.php` | `DEFAULT_ADMIN_*` | `admin.bootstrap` |
| `AdminUserSeeder` | `DEFAULT_ADMIN_*` | `admin.bootstrap` |

The new test's call-detection rule finds 15 such calls in these five committed files and none now in `app/`, `bootstrap/`, `database/` or `routes/`. The test fails if one is added. This resolves SEC-22.

Variable names are unchanged. Values saved on the admin gateway screen still take precedence. No secret was changed.

### 4.1 Missing or invalid configuration

| Case | Response | Records |
|---|---|---|
| No Paystack secret key, at payment start | 502 "Paystack is not configured." | Unchanged |
| Missing return address, or not a full `http(s)` address | 500 "FRONTEND_URL is not configured." | Unchanged |
| Unknown gateway | 502 | Unchanged |
| Bulkclix selected | 501 | Unchanged |
| No secret key, at verification | 501 | Payment stays pending |
| No secret key, webhook | 400 | Unchanged |
| Bootstrap command without email or password | Exit 1 with an explanation | Unchanged |
| No protected list | Nobody is protected; administrators keep access | |

Previously, payment start could mark earlier pending payments failed **before** reporting a configuration error. It now checks first, and logs the reason without any key. An empty `PAYMENT_GATEWAY` now means Paystack.

**Check before release:** `FRONTEND_URL` (or `APP_URL`) on the server must start with `http://` or `https://`. A value without it was accepted before and is now refused, unless the request's origin is in `CORS_ALLOWED_ORIGINS`.

## 5. Configuration cache compatibility

All local, with dummy payment and administrator values.

| Verification | Result |
|---|---|
| `CachedConfigurationTest`: build a real cache in a temporary file, read it from a process without those variables | `env()` returned nothing; gateway, keys, return address, protected administrator and bootstrap values were correct |
| Five test files run **against** a cached configuration with an in-memory database | 72 tests passed |
| `route:cache` into a temporary file | Succeeded |
| `bootstrap/cache` | Not written |
| `php artisan optimize` as one command | Not run |

### 5.1 Safe procedure (only after this code is deployed)

**Do not cache configuration while the server runs the old code.** This replaces the Phase 2.4 prohibition only for servers running these fixes.

1. Confirm `config/payments.php` and `config/admin.php` are on the server. Without them payments report "not configured".
2. Remove `DEFAULT_ADMIN_PASSWORD` from `.env` if the first administrator exists.
3. As the web user: `php artisan config:clear`, then this check, which prints no values:

```
php artisan tinker --execute="foreach (['frontend address' => config('app.frontend_url'), 'Paystack secret key' => App\Support\Payments\GatewaySettings::paystackSecretKey(), 'Paystack public key' => App\Support\Payments\GatewaySettings::paystackPublicKey(), 'protected admins' => config('admin.protected_emails'), 'bootstrap password' => config('admin.bootstrap.password')] as \$name => \$value) echo \$name, ': ', \$value ? 'set' : 'empty', PHP_EOL;"
```

4. `php artisan config:cache`, repeat the check, and compare.
5. Smoke test sign-in and a test-mode payment in staging first.
6. If anything fails: `php artisan config:clear`. Do the same **before** rolling back to old code.

Afterwards:

- Run `config:cache` again after any `.env` change.
- Saving the admin gateway screen clears the cache when it can write `.env`. The application keeps working; cache again.
- `bootstrap/cache/config.php` holds secrets: restrict its permissions and keep it out of backups shared with others.
- Never run `config:show` into a ticket: it prints secrets.
- Never run tests where configuration is cached: they would use, and wipe, the cached database.

## 6. Deployment automation

### 6.1 Triggers

| File or service | Trigger | Deploys | Status |
|---|---|---|---|
| `deploy.yml` (committed on `main`) | Every push to `main` | Frontend, Vercel `--prod` | **Still in force until this change is merged** |
| `deploy.yml` (working tree) | Manual run, `main` only | Same | Changed here |
| `ci.yml` | Push to `main` or `develop`; pull requests into them | Nothing (lint, type check, build) | Unchanged |
| `.cpanel.yml` | cPanel's Git deployment; settings not visible from the repository | Frontend bundle only | Unchanged |
| Vercel Git integration | Would act on pushes if connected | Unknown | No `vercel.json` or link folder; not confirmed |
| Railway | Would act on pushes if connected | Unknown | No configuration file; not confirmed |
| `composer setup` script | Run by hand | Runs `migrate --force` and a frontend build | Never run it on a server |

**Backend and frontend are independent in configuration:** no workflow or deployment file ships backend code, and how it reaches production is still unrecorded.

### 6.2 Change made

`deploy.yml`: the `push` trigger was replaced by `workflow_dispatch`, and the job runs only on `main`. **Reason:** the file deployed to production on every push with no approval step. Build and deploy steps are unchanged. The file parses; the workflow was not run. Merging the change does not itself start this workflow.

This does not control Vercel, Railway or cPanel integrations.

### 6.3 Uncertainty (from Phase 2.4, not rechecked)

The live domain was served by LiteSpeed with the committed bundle; Actions jobs were failing on a billing lock; no Actions secrets existed; branch protection was unavailable on the plan. No provider is confirmed to be deploying.

### 6.4 To confirm before pushing

| Dashboard | Confirm |
|---|---|
| GitHub | Billing lock; Actions secrets; who can run workflows; close or redo bot pull request 1, which edits `deploy.yml` |
| Vercel | Whether a project exists and is linked to the repository; its production branch and domains; disable automatic deployments |
| Railway | Whether any service is still linked or auto-deploying |
| cPanel | Whether the repository is cPanel-managed or pulled by hand or cron; whether push deploys; where the backend lives; PHP version |

### 6.5 Recommended manual process

1. Review on a branch such as `release/phase-2-hardening`; open a pull request. Do not push to `main`.
2. Complete 6.4.
3. Merge after approval.
4. Deploy backend and frontend as separate approved actions, following Phase 2.4 section 9.5, adding the two new configuration files.

## 7. Research archive: `software-evolution-research.zip`

| Question | Finding |
|---|---|
| Elsewhere in the project? | No. The only archives found (dependencies excluded) are the unrelated `backend/vendor.zip` and `backend/public/app.zip`. Folders outside the project were not searched |
| Tracked by Git? | Never committed on any branch; it was untracked |
| Intentionally removed? | **Cannot be determined.** It was present at 21:34 on 2026-11-28 (108,031 bytes, dated 11-18 13:24) and the project's top folder changed at 21:40. No command run for the review removed it |
| Is the folder complete? | The 27 files on disk match commit `d7ac41c`; no changes |
| Earlier copy? | **Yes, but older.** Git holds an unreachable object, `0bef5f187e7e3d65d29aa317feed74a1b42c25c2` (104,363 bytes, written 11-18 13:16), whose 27 files match commit `2aeee94`. 22 of them changed afterwards |
| Same as the missing file? | **No.** Different size |
| Can it be recreated? | A new archive of the current files can. It will not be byte-identical |

**Inference:** the missing file probably held the `d7ac41c` contents. It was dated two minutes after that commit, and the older object's size plus the content growth between the commits comes within 16 bytes of 108,031. This cannot be proven without the file.

Nothing was created, restored or overwritten. Check the Recycle Bin and any place the archive was sent first. If needed:

```
git archive --format=zip -o software-evolution-research.zip HEAD software-evolution-research
```

To keep the older version (Git may delete unreachable objects during cleanup):

```
git cat-file blob 0bef5f187e7e3d65d29aa317feed74a1b42c25c2 > software-evolution-research-earlier.zip
```

Run the second command in Git Bash; Windows PowerShell redirection corrupts binary files.

## 8. Files changed in this phase

| File | Change |
|---|---|
| `backend/config/admin.php`, `backend/config/payments.php` | New |
| `backend/config/app.php` | `frontend_url` |
| `backend/app/Models/User.php` | Protected list from configuration |
| `backend/app/Support/Payments/GatewaySettings.php` | Reads configuration |
| `backend/app/Http/Controllers/Api/PaymentController.php` | Return address validation; configuration checked first |
| `backend/app/Http/Controllers/Api/UserController.php` | Sessions end on promotion |
| `backend/routes/console.php` | Reads configuration |
| `backend/database/seeders/AdminUserSeeder.php` | Never changes an existing account |
| `backend/.env.example` | Removed the outdated auto-promotion comment; payment variables listed |
| `.github/workflows/deploy.yml` | Manual only |
| `backend/tests/Feature/AdminPrivilegeTest.php` | Extended |
| `backend/tests/Feature/UserDeletionTest.php` | Uses configuration |
| `backend/tests/Feature/ConfigurationTest.php`, `CachedConfigurationTest.php`, `backend/tests/fixtures/cached_config_probe.php` | New |
| `docs/implementation/PHASE_2_5_*.md` | This report and the audit procedure |

## 9. Tests executed

In-memory SQLite, one file at a time, faked payment gateway. Every file finished in a few seconds.

| Test file | Tests | Assertions |
|---|---|---|
| `AdminPrivilegeTest` | 17 | 89 |
| `ConfigurationTest` | 16 | 59 |
| `CachedConfigurationTest` | 1 | 5 |
| `UserDeletionTest` | 15 | 92 |
| `AccountStatusTest` | 4 | 26 |
| `PaymentVerificationTest` | 14 | 67 |
| `PaymentInitiationAuthTest` | 10 | 30 |
| `PaymentInitiationIdempotencyTest` | 1 | 11 |
| `BalancePaymentInitiationTest` | 1 | 7 |
| `PaymentBalanceTest` | 1 | 9 |
| `ManualRestrictionTest` | 5 | 24 |
| `AuthTest` | 1 | 5 |
| `AuthRoleMismatchTest` | 3 | 10 |
| **Total (13 files)** | **89** | **434** |

All passed.

Requested regression cases, in `AdminPrivilegeTest`: listed address at registration; at login (as administrator and as student); manipulated role fields; ordinary users changing their role; creation by command, by configured defaults and by an administrator.

Other checks: the cache verifications in section 5; PHP syntax check of changed files; a temporary test (1 test, 9 assertions, not in the repository) of the audit queries and containment steps; the presence check on the development copy.

## 10. Tests skipped

- The other 16 of 29 test files and the full suite.
- Frontend, browser, Playwright and Cypress tests; builds; static analysis; security scans; dependency audit; benchmarks.
- MySQL, MariaDB and PostgreSQL.
- Real or test-mode Paystack.
- The new tests against the committed code (only the `env()` rule was applied to it).
- Running any GitHub workflow; anything on production; any hosting dashboard.

## 11. Remaining risks

| Risk | Priority | Suggested action |
|---|---|---|
| Production may still run the escalating code | Critical | Audit now |
| Administrator rights already granted remain after deployment | Critical | Audit |
| Push to `main` still deploys until the workflow change is merged | High | Review on a branch |
| A protected administrator can still be deleted (if no records are linked), or have the address changed and then be demoted, by another administrator | Medium | Decide whether to block both |
| `db:seed` creates `test@example.com` with the password `password` | Medium | Limit to local environments; check production |
| Webhook signature is compared with `!==` in `WebhookController` (SEC-23) | Medium | Use `hash_equals` |
| Password changes do not end an administrator's sessions | Medium | Decide |
| If Paystack rejects a payment start, earlier pending payments are still marked failed | Medium | Separate change |
| Gateway keys saved in the database are not encrypted | Medium | Later phase |
| An administrator can demote their own account, possibly leaving none | Low | Decide |
| `docs/DEPLOYMENT.md` and `docs/LARAVEL_SETUP.md` do not mention the conditions in 5.1 | Low | Member 8 |

Other risks in Phase 2.4 section 13 are unchanged.

## 12. Production actions and release blockers

### Completed in code (not deployed)

Escalation fix and gap closures; configuration refactor; configuration checks; manual-only deploy workflow; tests.

### Requires an authorized operator

1. **Now:** the [administrator audit](PHASE_2_5_ADMIN_AUDIT_PROCEDURE.md), including granting the stored role to legitimate list-only administrators before deployment.
2. Confirm the dashboards (6.4) before any push to `main`.
3. Check the return address and payment settings on the server.
4. Deploy, verify, then optionally cache configuration (5.1).
5. Decide about the research archive.

### Release blockers

| ID (Phase 2.4) | Blocker | Status |
|---|---|---|
| B1 | Work uncommitted and unreviewed; no security review | Open |
| B2 | Backend deployment and rollback method unknown | Open |
| B3 | Production environment unrecorded | Open |
| B4 | Account, lock and upload audits not run | Open |
| B5 | No staging payment, browser or production-database test | Open |
| B6 | Deployment triggers unconfirmed; `main` uncontrolled | Partly addressed; needs merge and dashboards |
| B7 | No verified backup and restore | Open |

Phase 2.4 decisions D15 and D16 are implemented here and await review. Frontend work (Member 6), the retention migration and the fresh-install fix (Member 7), image and signed-link policies and malware scanning are unchanged.

Phase 3 has not been started.
