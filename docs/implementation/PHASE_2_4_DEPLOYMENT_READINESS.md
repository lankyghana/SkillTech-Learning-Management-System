# Phase 2.4: Deployment Readiness

**Project:** SkillTech Cohort Enrollment & Learning Management Platform
**Prepared for:** Member 5 (Modernization Lead 1) and the development team
**Date:** 2026-11-28
**Base:** branch `main`, commit `d7ac41c`, with the uncommitted changes of Phases 2 to 2.3. Nothing was committed, pushed or deployed. No application code, configuration or migration was changed in this phase.
**Builds on:** [Phase 2](PHASE_2_CRITICAL_FIXES.md), [2.1](PHASE_2_1_DATA_INTEGRITY_AND_ACCESS_CONTROL.md), [2.2](PHASE_2_2_REMAINING_BACKEND_RISKS.md), [2.3](PHASE_2_3_FINAL_BACKEND_HARDENING.md). Frontend contracts: [Member 6 handoff](PHASE_2_4_MEMBER_6_FRONTEND_CONTRACTS.md).

## 1. Recommendation

**The project is not ready for production deployment.**

The focused backend tests rerun today pass, but the changes are unreviewed and uncommitted, the way the backend reaches production is not recorded, the production server has not been inspected, and the required data audits have not been run (section 14).

**Safe next step, once approved:** put the work on a non-`main` branch for review (section 10).

### Correction to earlier deployment instructions

**Do not run `php artisan config:cache` or `php artisan optimize` on production.** Phases 2.1 to 2.3 and `docs/LARAVEL_SETUP.md` say to cache configuration. The application reads several settings with `env()` outside the configuration files, and those return nothing once configuration is cached. Use `php artisan config:clear` (section 9.4).

### Completion criteria

| # | Criterion | Met? |
|---|---|---|
| 1 | Frontend requirements completed or formally assigned | **Assigned in writing only.** Not completed, sent or acknowledged |
| 2 | Migration reviewed and status documented | **No.** Status documented; Member 7 has not reviewed it |
| 3 | Public image and signed link policies decided | **No.** Not yet agreed by Members 3 and 6 |
| 4 | Restricted submission behaviour confirmed | **Yes** (section 7.1) |
| 5 | Malware scanning feasibility assessed | **Yes**, with host support unconfirmed |
| 6 | Deployment steps documented | **Yes**, with unknown server details marked |
| 7 | Git and Vercel risks addressed | **Documented.** Dashboards not inspected; nothing changed |
| 8 | Risks and blockers identified | **Yes** |

Phase 2.4 is therefore **not complete**. Phase 3 has not been started.

## 2. New findings in this review

| # | Finding | Evidence | Section |
|---|---|---|---|
| N1 | Cached configuration disables `env()` reads used by payments, redirects and administrator protection | Reproduced locally with temporary cache files | 9.4 |
| N2 | `.cpanel.yml` copies only the frontend bundle. No file describes how backend code reaches production | Repository | 14 |
| N3 | The live domain is served by LiteSpeed with the committed bundle. No evidence that Vercel serves it | Response headers and asset names | 10.1 |
| N4 | GitHub Actions jobs are not starting: "account is locked due to a billing issue". No successful run was listed, and the repository has no Actions secrets | GitHub, read only | 10.1 |
| N5 | A thumbnail chosen when an instructor creates a course is discarded; GIF is refused by the instructor form's upload route | Temporary test | Handoff F6 |
| N6 | Assignment creation and grading screens treat refused requests as successful | Source | Handoff F2, F4 |
| N7 | No screen or API assigns an instructor to an existing course. Instructors own only courses they create | `CourseController` | D14 |
| N8 | Earlier lock-flag query (`access_locked = 1`) would fail on PostgreSQL | Replaced in 9.2 | 9.2 |

Correction: `AdminRegister.tsx`, mentioned in Phase 2, is not routed in the current source.

## 3. Repository review

| Check | Result |
|---|---|
| Branch | `main`, equal to `origin/main` (`d7ac41c`). No stash, one worktree |
| Uncommitted work | 29 modified files and new files under `backend/` and `docs/`. No change under `src/` or `backend/public/app/` |
| Unrelated untracked files | `git-history.txt`, not touched. `software-evolution-research.zip` was also present at the start of this review and is no longer in the project folder; no command run for this review removed it. The `software-evolution-research/` folder is tracked |
| Changes since Phase 2.3 | None found in source, backend, docs or workflow folders before this report |
| Member 6 or Member 7 work | None in any branch or file. The requester knows of none elsewhere |
| Other branches | `copilot/update-github-actions-workflow` (bot, pull request 1, open since 2025-11-17) |
| Deployment configuration | `.github/workflows/deploy.yml`, `ci.yml`, `.cpanel.yml`. No `vercel.json` |

## 4. Outstanding tasks reviewed

| Task | Status | Owner | Waiting on |
|---|---|---|---|
| Student file submission screen | Not started (backend ready) | 6 | Member 6 |
| Instructor assignment course selector | Not started | 6 | Member 6 |
| Other frontend integration | Not started | 6 | Member 6 |
| Retention migration (D2) | Not approved, not applied | 7 | Member 7 |
| Fresh-database migration failures | Open | 7 | Member 7 |
| Public images (D5), signed links (D7) | Not agreed | 3, 6 | Members 3 and 6 |
| Restricted submissions (D8) | **Approved** | 5 | Done |
| Malware scanning (D10) | Assessed, not implemented | 3, 5 | Hosting answers, decision |
| Account, lock flag and upload folder audits | Not run | 5, 3 | Production access |
| `resources:secure-files` on production | Not run | 5 | Deployment and approval |
| Final security review | Not done | 3 | Member 3 |
| Regression and independent testing | Not done | 4, 9 | Members 4 and 9 |
| API and deployment documentation | Not updated | 8 | Member 8 |

## 5. Frontend integration status (Member 6)

Checked against the source. Nothing was run in a browser. Details and API contracts are in the [handoff](PHASE_2_4_MEMBER_6_FRONTEND_CONTRACTS.md).

| Requirement | Status |
|---|---|
| Student file upload, validation, progress, errors, limits | **Missing.** The screen uses a refused route and field |
| Text-only submissions | Work (backend test) |
| Blocking graded, overdue and restricted submissions | Enforced by the backend; screen shows only "Failed to submit" |
| Assignment creation with a course | **Missing.** New assignments are invisible to students |
| Ownership enforcement | Enforced by the backend (403) |
| Expired download links | **Missing** |
| Thumbnail type limits | **Missing** |
| Deactivate and reactivate controls | **Missing** |
| Access-restricted messages | Partial: login shows the server message |
| Course deletion controls | No instructor page calls it. Admin page does not show the 409 message |
| Protected resource links | The Resources page uses the signed link (untested in a browser) |

File submission and course-less assignments are existing defects, present in the committed code too: releasing the backend neither creates nor fixes them. The release does change what the current screens receive (section 10.3). The most serious change for new students is that a leftover token from another account blocks guest checkout (handoff F3).

## 6. Database migration status (owner: Member 7)

**Not reviewed, not approved, not applied.**

File: `backend/database/migrations-proposed/2026_11_28_000001_restrict_historical_record_deletes.php`. `php artisan migrate` does not read this folder. **This release needs no migration.**

| Topic | Position |
|---|---|
| Content | 18 foreign key delete rules; no rows changed (list: Phase 2.2 section 3.1 and Phase 2.3 section 6.1) |
| Announcements and messages | Member 5 approved blocking course deletion (D3). The API refuses it today. The database rules (announcements restrict, messages keep the row and lose the course link) are only in this migration and need Member 7's agreement |
| Ordering | Sorts after the latest committed migration (`2026_07_19_235650`). Recheck if Member 7 adds migrations |
| Preflight | Stops before any change on a missing key, unexpected rule or orphaned row |
| Applying | In its own batch: `php artisan migrate --path=database/migrations/<file> --force`, after `migrate:status` |
| Rollback | `php artisan migrate:rollback --step=1 --force`, only while it is the latest migration run. Restores cascade rules and their risk. Message course links cleared while it was in place do not return |
| MySQL | Schema changes are not transactional. A failure between drop and re-add leaves a key missing; the next run stops and it must be added by hand |
| Test dependency | Moving the file requires updating `ProposedRetentionMigrationTest` |

### Compatibility

| Engine | Result | Note |
|---|---|---|
| SQLite in memory | Passed today (9 tests) | |
| MySQL 8.4.8 | Passed in Phase 2.3, **not rerun** | Only after reordering existing migrations in a scratch copy |
| PostgreSQL 15.16 | Passed in Phase 2.3, **not rerun** | Reordered and two statements corrected in a scratch copy |
| MariaDB | Not tested | Repository history suggests shared-host MySQL or MariaDB |

**The repository still cannot build a new MySQL or PostgreSQL database.** `course_modules` is created before `courses` (both engines), and two migrations write `1`/`0` into boolean columns (PostgreSQL). The scratch workaround proves nothing about the committed history. A staging database must therefore come from a copy of production, or wait for Member 7's fix.

**Member 7 to deliver:** review and decision on D2; confirmation of the announcement and message policy; production engine and version; a run on a copy of production data (orphans, duration, locking); the fresh-install fix; D4.

## 7. Security policy decisions (Task 3)

### 7.1 Approved: restricted students cannot submit (D8)

**Official business rule**, approved on 2026-11-28 by the requester of this phase, recorded as Member 5, the decision owner.

A student may submit assignment work only while they have current access to the assignment's course. Submission is refused when any of these applies:

| Condition | Response |
|---|---|
| Deactivated (tokens revoked) | 401; sign-in is refused with 403 `ACCOUNT_RESTRICTED` |
| Restricted account with a remaining token | 403 `ACCOUNT_RESTRICTED` |
| Enrollment not complete | 403 (`next_step` or `ENROLLMENT_INCOMPLETE`) |
| Not enrolled, or the assignment has no course | 403 `NOT_ENROLLED` |
| Course not started | 403 `COURSE_NOT_STARTED` |
| Balance overdue | 403 `OUTSTANDING_BALANCE` |
| Course access manually restricted | 403 `ACCESS_RESTRICTED` |

Graded work is also final (D1, Phase 2.3). "Overdue" means an overdue **balance**: work submitted after the assignment's due date is not refused. Behaviour is unchanged.

### 7.2 Pending: public and private images (D5, Members 3 and 6)

No storage behaviour was changed. Current behaviour, proposed for agreement:

| Category | Today | Proposal |
|---|---|---|
| Course thumbnails and banners | Public | Keep public |
| Instructor and student profile images | Public | Members 3 to confirm that student photos may be public |
| General platform images | Public | Keep public |
| Images uploaded without a course, including any used in lessons | Public | Require a course for lesson images once the frontend sends it |
| Lesson images uploaded for a course | Private | Keep |
| Older lesson images | Public until the move command runs | Move |
| Assignment attachments | Private for course uploads | Keep |
| Student submissions | Private | Keep |
| Files linked only in descriptions (older uploads) | Public | Decide |

### 7.3 Pending: signed download links (D7, Members 3 and 6)

| Question | Current behaviour | Recommendation |
|---|---|---|
| Is 10 minutes acceptable? | All files | Keep; test long videos |
| Shareable while valid? | Yes, by anyone holding the link, also after sign-out | Accept for now |
| User-bound? | Names a user inside the signature; not tied to session, device or address | Accept for now. Binding needs a frontend download method |
| Revoked access? | Rechecked on every request, so it stops immediately | Keep |
| Regenerate expired links? | The server issues new ones on reload; the frontend does not reload automatically | Member 6 adds it (handoff F5) |

Links appear in browser history and server logs.

## 8. Malware scanning assessment (Task 4, D10)

**Uploads are not scanned. No file on this platform should be described as malware-free.** Extension, type and structure checks stop renamed files; they do not detect malicious documents, macros or archive contents. Accepted types include legacy Office files and zip archives.

### What is known about hosting

LiteSpeed web server; the repository points to cPanel under `/home/skilltec/`. **Unknown:** plan type, shell access, memory, installed scanners, ability to run a service. No scanner is installed on the development machine.

| Option | Fit | Cost and performance |
|---|---|---|
| ClamAV daemon, scan during upload | Needs a server you administer | Free software. [ClamAV](https://docs.clamav.net/) recommends 3 GiB or more of RAM. Adds time to each upload |
| Host scanner on a schedule (ClamAV plugin or ImunifyAV) | Depends on the host | [cPanel](https://docs.cpanel.net/whm/plugins/configure-clamav-scanner/) describes scheduled scans, strongly recommends 3 GB of RAM and recommends ImunifyAV instead. The page does not say uploads are scanned as they arrive |
| Host real-time scanning (for example Imunify360) | Ask the host whether it covers PHP uploads | Licence cost set by host or vendor; not established |
| External scanning API | Works on any host | Sends student files to a third party: needs privacy approval. VirusTotal's [public API](https://docs.virustotal.com/reference/public-vs-premium-api) may not be used in commercial products and is limited to 4 requests a minute and 500 a day (from search results; the page could not be fetched) |

**Recommendation:** add no dependency and deploy no scanner yet. Ask the host:

1. Is any scanner active on the account, and does it check files at upload time or on a schedule?
2. Does it cover `storage/app/public` and `storage/app/private`?
3. What happens to a detected file, and who is told?
4. Is `clamdscan` or `clamscan` available to the account, and within what memory limit?
5. What does real-time scanning cost?

### Handling rules for whichever option is chosen

| Case | Action |
|---|---|
| Infected at upload | Reject with 422, store nothing, log user, time and signature, notify an administrator |
| Scanner enabled but unavailable | Refuse the upload (503) rather than accept unscanned |
| Found by a scheduled scan | Move to `storage/app/quarantine` (never web-served), keep the database row and original path, notify an administrator and the instructor if it is student work |
| False positive | Administrator restores to the original path and records why |
| Retention | Delete quarantined files after an agreed period |
| Verification | Test with the EICAR test file |

Content validation stays in place in every case.

## 9. Production deployment checklist (Task 5)

Commands run from the backend folder on the server, as the web application's system user. Nothing here has been run against production. Never paste `.env` contents or keys into tickets or reports.

### 9.1 Record the environment (read only)

- [ ] PHP 8.2 or newer, with `fileinfo`, `zip`, `mbstring` and the database driver
- [ ] `php artisan about`: environment is production, debug is off, note which caches exist
- [ ] Database engine and version (`php artisan db:show`)
- [ ] `php artisan migrate:status`: record applied and pending migrations. Do not migrate
- [ ] Where the backend lives, the document root, and how code is transferred
- [ ] Shell access, cron, and whether a proxy or CDN is in front
- [ ] Whether `bootstrap/cache/config.php` exists
- [ ] Which gateway settings are stored in the database (names only, never values):
  `SELECT "key", updated_at FROM settings WHERE "key" IN ('payment_active_gateway','paystack_public_key','paystack_secret_key');`
  (MySQL and MariaDB: write `` `key` `` in place of `"key"`)

### 9.2 Account and administrator audit

The queries ran against the current schema on SQLite today, not on production data.

```sql
-- Overview
SELECT role, status, COUNT(*) AS accounts FROM users GROUP BY role, status ORDER BY role, status;

-- Unusual statuses: these accounts cannot sign in after the release
SELECT id, role, status FROM users WHERE status NOT IN ('', 'pending', 'active');

-- Administrators
SELECT u.id, u.email, u.status, u.created_at, u.updated_at,
       COUNT(t.id) AS tokens, MAX(t.last_used_at) AS last_token_use
FROM users u LEFT JOIN personal_access_tokens t ON t.tokenable_id = u.id
WHERE u.role = 'admin'
GROUP BY u.id, u.email, u.status, u.created_at, u.updated_at ORDER BY u.created_at;

-- Course locks (keep this result as the "before" snapshot)
SELECT id, student_id, course_id, balance_due, payment_deadline, updated_at
FROM enrollments WHERE access_locked ORDER BY updated_at;
```

- [ ] Run the further consistency queries in Phase 2.2 section 8
- [ ] Confirm each administrator belongs to the right person. For any that does not: remove the address from `ADMIN_EMAILS`, change the role, delete its tokens
- [ ] **Now, before any release:** check that every address in `ADMIN_EMAILS` already has an account held by the right person. The committed code makes an allowlisted address an administrator on registration or login
- [ ] **Preserve manual restrictions.** Make no bulk change to `access_locked` or `status` without written approval and a backup. Old automatic locks and manual locks cannot be told apart in the data (Phase 2 section 2.1)
- [ ] After release, compare the lock and status queries with the snapshot

**First administrator** (only if none is valid):

```
php artisan app:bootstrap-admin --email=<address> --name="<full name>" --password=<new password> --force
```

- Pass `--name`: without it an existing account is renamed to "Admin" (or to `DEFAULT_ADMIN_NAME`).
- The command sets the account to `active`, lifting any restriction. Check the status first.
- The password reaches shell history. Clear it, and change the password after first sign-in.
- Do not use `php artisan db:seed` for this.

### 9.3 Uploads and storage

Run in the backend folder. These commands only list files.

```bash
# Unexpected types in the public folder
find storage/app/public -type f ! -name .gitignore ! \( -iname '*.png' -o -iname '*.jpg' -o -iname '*.jpeg' -o -iname '*.webp' -o -iname '*.gif' -o -iname '*.pdf' -o -iname '*.doc' -o -iname '*.docx' -o -iname '*.ppt' -o -iname '*.pptx' -o -iname '*.xls' -o -iname '*.xlsx' -o -iname '*.zip' -o -iname '*.mp4' -o -iname '*.txt' \)
# Script or markup inside any upload, whatever its name
grep -rlaiE '<\?php|<script|<html|<svg' storage/app/public storage/app/private
# Symbolic links, executable files, world-writable paths
find storage/app -type l
find storage/app -type f -perm /111
find storage bootstrap/cache -perm -o+w
```

- [ ] Investigate every `.html`, `.htm`, `.svg`, `.xml`, `.js`, `.php`, `.phtml`, `.phar`, executable or extensionless file before removing it. Content matches inside zip or Office files may be false positives
- [ ] `storage/` and `bootstrap/cache/` writable by the web user, not by everyone
- [ ] `public/storage` link exists (`php artisan storage:link` if not)
- [ ] Ask the host to confirm that scripts cannot execute from the storage folders

| Limit | Application | Server must allow |
|---|---|---|
| Course material, submission file | 10 MB | PHP `upload_max_filesize` at least 10M; `post_max_size` above it, for example 12M |
| Thumbnail, avatar, public image | 5 MB | Covered by the above |
| Files per submission | 10, one per request | |
| Web server and proxy | | LiteSpeed maximum request body, ModSecurity and any proxy limit above 12 MB |

The development machine allows 80M and 88M. Production was not checked. There is no total storage quota: check free disk space.

### 9.4 Configuration

| Variable | Note |
|---|---|
| `APP_ENV`, `APP_DEBUG` | `production`, `false` |
| `APP_KEY`, `APP_URL` | Keep the existing key. URL is the public HTTPS address |
| `PLATFORM_CURRENCY` | Required unless set in platform settings |
| `DB_*` | Existing values |
| `CORS_ALLOWED_ORIGINS`, `FRONTEND_URL` | Include the site's own origin |
| `PAYMENT_GATEWAY`, `PAYSTACK_PUBLIC_KEY`, `PAYSTACK_SECRET_KEY` | Unless saved on the admin gateway screen |
| `ADMIN_EMAILS` | Optional protection for existing administrators |
| `MAIL_*`, `QUEUE_CONNECTION`, `CACHE_STORE` | `database` queue needs a worker; `database` cache needs its table |

**Why configuration must not be cached (N1).** With a configuration cache, `env()` returned nothing for `FRONTEND_URL`, `APP_URL`, `PAYMENT_GATEWAY` and both Paystack keys in a local test.

| Affected | Effect when cached, unless the server sets real environment variables |
|---|---|
| Paystack keys | Payments and webhooks fail, unless the keys are stored in the database |
| `FRONTEND_URL` | Payment start returns 500 when the request's origin is not in `CORS_ALLOWED_ORIGINS` |
| `ADMIN_EMAILS` | Protected administrators lose protection |
| `DEFAULT_ADMIN_*` | Pass command options instead |

The committed code reads these the same way, so check the current server (9.1). Permanent fix, not made (D16): move these reads into configuration files.

Other notes: route caching succeeded locally. Saving the admin gateway screen writes `.env` and clears the configuration and application caches. Gateway secrets saved there are stored as entered, so protect database backups accordingly.

**Queue:** the enrollment confirmation email is queued. Confirm a worker or a cron entry such as `php artisan queue:work --stop-when-empty` every minute, and restart workers after a release (`php artisan queue:restart`). No scheduled tasks are defined.

### 9.5 Release sequence (only after section 14 is cleared)

1. Agree a window and a person who can roll back.
2. Back up the database, `storage/app`, `.env` and the current code. Confirm the backups can be read.
3. Record the code version now on the server.
4. `php artisan down`. Webhooks arriving now are refused: keep the window short.
5. Transfer the reviewed backend code, including the new `app/Policies`, `app/Rules`, `app/Support` files and `config/downloads.php`. Do not overwrite `.env` or `storage/`.
6. `composer install --no-dev --optimize-autoloader`. If Composer is unavailable, define how the autoloader is updated. No dependency changed.
7. `php artisan config:clear`, `php artisan route:clear`, `php artisan view:clear`.
8. Optionally `php artisan route:cache`. **No `config:cache`, no `optimize`.**
9. **No `php artisan migrate`, no seeding.**
10. Check storage permissions; restart queue workers.
11. `php artisan up`.
12. Smoke test (9.7). Check `storage/logs/laravel.log`.
13. Compare Paystack's dashboard with the platform's payments for the window.

The frontend is a separate release: build elsewhere, review, replace `backend/public/app/`, then deploy with cPanel. Keep the previous `manifest.json` and assets for rollback.

### 9.6 Existing resource files

```
php artisan resources:secure-files           # dry run
php artisan resources:secure-files --apply   # only after approval
```

1. Back up `storage/app` and the database.
2. Dry run and save the output. It exits successfully even when it reports problems.
3. Review every "Would move", "Skipped", "Conflict" and "Missing" line. Resolve conflicts by hand.
4. Get written approval, then run with `--apply` once, as the web user. Save the output. Exit code 1 means files remain public.
5. As an entitled student, instructor and administrator, open moved resources, lesson images, attachments and recordings. As an unentitled student, confirm refusal.
6. Request several old `/storage/<path>` addresses: expect 403 or 404, never the file. Purge any LiteSpeed or CDN cache first.
7. Run again after resources are added by any route that stores them publicly.

To undo one file, move it from `storage/app/private` back to the same path under `storage/app/public`.

### 9.7 Smoke tests

- [ ] Sign in as student, instructor and administrator
- [ ] Guest registration to Paystack checkout (test mode, in staging) and webhook
- [ ] Balance payment
- [ ] Course catalogue, a lesson, a resource download
- [ ] Text submission; resubmission of graded work is refused
- [ ] Instructor sees only their courses' assignments; grading works
- [ ] Admin curriculum editor load and save
- [ ] Restricted account is refused
- [ ] Confirmation email is delivered

### 9.8 Rollback

Restore the previous code, then clear configuration and route caches. No schema change needs reversing. Be aware:

- Move relocated files back first, or old direct links fail.
- Files uploaded to a course after release use references the old code cannot serve.
- Old code does not check account status at sign-in: deactivated staff regain access.
- Old code restores the Phase 2 security defects.
- Do not restore the database backup over newer payments without reconciling them.

## 10. Git and deployment safety (Task 6)

### 10.1 What a push would do today

| Target | Finding |
|---|---|
| `deploy.yml` | Runs on every push to `main`: builds and runs a Vercel `--prod` deployment |
| `ci.yml` | Runs on pushes to `main` and `develop`, and pull requests into them |
| Actions state | Jobs on `main` fail before starting (billing lock). No successful run listed |
| Actions secrets and variables | None, so the Vercel step could not authenticate even with billing restored |
| Branch protection and rulesets | Unavailable: GitHub reports this private repository needs Pro (or must be public) |
| Environments | Three exist, without protection rules |
| Vercel Git integration | No Vercel status, deployment or repository webhook seen. **Dashboard not inspected** |
| Railway | Deployment records from 2025-11 and 2026-01 only. **Confirm it is disconnected** |
| cPanel | `.cpanel.yml` copies `backend/public/app` to `/home/skilltec/public_html/app`. No GitHub trigger seen; server jobs unknown |
| Live site | `skilltechcohort.com`: LiteSpeed, serving the committed `index-CK0segHQ.js` bundle |

As committed, the Vercel path is also unlikely to produce a working site (inference, not tested): the build writes to `backend/public/app` with base path `/app/`, and no Vercel configuration maps that.

Until the owner checks the Vercel, Railway and cPanel settings, **treat `main` as able to deploy**. The billing lock is not a safeguard.

### 10.2 Recommended workflow

1. Owner checks the three dashboards and resolves the billing lock.
2. Create `release/phase-2-hardening` from the current `main` commit; the uncommitted work moves with it.
3. Commit in three parts: backend code with its tests; the proposed migration with its test; documentation. Leave out `git-history.txt` and any local archive.
4. Push only that branch. Neither workflow runs on such a push. A connected Vercel project would create a preview deployment.
5. Open a pull request into `main` (runs CI only). Require approval from Members 3 and 4, and Member 7 for database files.
6. **Before merging**, change `deploy.yml` to run only on `workflow_dispatch` (D15). Reason: merging must not equal deploying. Pull request 1 aims at this but is based on an old file; redo it instead of merging it. **Not changed in this phase.**
7. Merge only when section 14 is cleared. Deploy as a separate, approved action. Tag the released commit.

GitHub Pro would allow branch protection. Required reviewers on deployment environments are not available to private repositories on Free, Pro or Team ([GitHub](https://docs.github.com/en/actions/reference/workflows-and-actions/deployments-and-environments)).

### 10.3 What the changes affect

All changes are in `backend/` and `docs/`. These alter what the current frontend receives:

| Area | Visible effect |
|---|---|
| Payments | Leftover token blocks guest checkout; some verifications return no new token |
| Accounts | Restricted accounts cannot sign in; deletion may return 409 |
| Courses | Only administrators delete; deletion may return 409 |
| Assignments and submissions | Instructors see only their courses; blocked and graded submissions refused |
| Files | Expiring links; stricter types and sizes; documents need a course |
| Lessons | Content withheld from unentitled users |

## 11. Tests performed

In-memory SQLite, one file per command, fake storage and payment gateway.

| Existing test file (rerun today) | Tests | Assertions |
|---|---|---|
| `SubmissionFileTest` | 11 | 108 |
| `GradedSubmissionTest` | 7 | 55 |
| `InstructorOwnershipTest` | 9 | 39 |
| `AccountStatusTest` | 4 | 26 |
| `DownloadLimitAndLinkTest` | 9 | 193 |
| `ResourceFileAccessTest` | 23 | 96 |
| `UploadHardeningTest` | 7 | 64 |
| `ProposedRetentionMigrationTest` | 9 | 54 |
| `ProtectedMaterialTest` | 12 | 105 |
| **Total** | **91** | **740** |

All passed.

| Other check | Result |
|---|---|
| Temporary test of handoff contracts (not in repository) | 7 tests, 24 assertions, passed after adding a missing currency setting to the test |
| Temporary test of the 9.2 queries (not in repository) | 1 test, 4 assertions, passed |
| `AuthTest`, run for timing | Passed |
| Configuration and route cache, temporary paths | Both cached; `env()` finding reproduced; repository cache folder unchanged |
| Upload folder commands | Type, content and link checks ran on the development copy with no findings; permission checks not run |
| Public requests to the live site (headers, home page, `/up`) | Reported in 10.1 |
| GitHub (read only) | Reported in 10.1 |

The first runs of the query test and of `AuthTest` hit the 28-second limit without finishing; both passed on rerun in under 10 seconds. The cause was not established.

## 12. Tests not performed

- The other 18 backend test files and the full suite (last full file-by-file result: 193 tests, 1313 assertions, Phase 2.3).
- Frontend, browser, Playwright or Cypress tests; builds; type checking; lint; static analysis; security scans; dependency audit; benchmarks.
- MySQL, PostgreSQL or MariaDB today.
- Real or test-mode Paystack; concurrent requests and row locking.
- Anything inside production: server, database, files, configuration, limits, queue, mail.
- Vercel, Railway and cPanel dashboards.
- Large uploads, signed links and video in a browser; the move command on real files.

## 13. Remaining risks

| Risk | Priority |
|---|---|
| If production runs the committed code, the Phase 2 defects (including administrator escalation) remain live until release | Critical |
| Older course files stay public until the move command runs | High |
| Direct database deletes still cascade until D2 | High |
| Cached configuration breaks payments or protection (N1) | High |
| Students cannot submit files; instructor assignments reach no student | High |
| New MySQL or PostgreSQL databases cannot be built | High |
| No process or technical barrier stops a push to `main` | High |
| Uploads are not scanned | Medium |
| A resubmission during grading can attach a grade to newer work | Medium |
| Blocked students still see assignment text and module titles (SEC-12) | Medium |
| Images uploaded without a course are public; no storage quota | Medium |
| `suspended` means both deactivation and manual suspension | Medium |
| Signed links can be shared for 10 minutes | Low |

SEC-09, 14, 15, 16, 19, 23 and TD-02 from Phase 2 are unchanged.

## 14. Deployment blockers

| ID | Blocker | Owner | Cleared when |
|---|---|---|---|
| B1 | Work is uncommitted and unreviewed; no security review | 5, 3, 4 | Pull request approved |
| B2 | Backend deployment method and rollback unknown | 5 | Written and tried outside production |
| B3 | Production environment unrecorded, including cache state | 5 | 9.1 complete |
| B4 | Account, lock and upload audits not run | 5, 3 | 9.2 and 9.3 reviewed |
| B5 | No Paystack test-mode run, browser smoke test or production-engine test | 4, 9 | Results recorded from staging |
| B6 | Deployment triggers unconfirmed; push to `main` not controlled | 5 | 10.2 steps 1 and 6 done |
| B7 | No verified backup and restore | 5 | Restore tested |

**Not blockers for a backend release:** Member 6's work (needed for the affected features), D2 and the fresh-install fix (no migration in this release; the fix may be needed for staging), D5, D7 and D10. This assumes Member 3's review accepts current file behaviour.

## 15. Team responsibilities and decisions

No task below has been acknowledged by its owner.

| Member | Tasks | Blocked by |
|---|---|---|
| 3 (Security) | Final review; D5, D7, D10; upload folder check | Production access, hosting answers |
| 4 (Testing) | Review coverage; test-mode payments and browser smoke tests | Staging |
| 5 (Coordination) | Send handoff; branch and pull request; B2 to B4, B6, B7; D9, D11 to D16 | Owner dashboards, server access |
| 6 (Frontend) | Handoff F1 to F9; D5, D7, D9 | Branch with the backend changes |
| 7 (Database) | Section 6 | Production data copy |
| 8 (Documentation) | API and deployment documents; correct `config:cache` advice; update `.env.example` (missing variables, outdated `ADMIN_EMAILS` comment) | Review outcome |
| 9 (Testing) | Independent regression; large uploads; concurrency | Staging, Member 7 fix or data copy |

| ID | Open decision | Who | Recommendation |
|---|---|---|---|
| D2 | Apply the retention migration | 7 | After a run on a data copy |
| D4 | Archive instead of delete | 7 | Later phase |
| D5 | Public images | 3, 6 | Section 7.2 |
| D6 | Authors keep their own files after losing access | 3, 5 | Keep |
| D7 | Signed link policy | 3, 6 | Section 7.3 |
| D9 | Require a course for assignments | 5, 6 | After F2 ships |
| D10 | Malware scanning | 3, 5 | Ask the host first |
| D11 | Reopening graded work | Team | Later phase |
| D12 | Hide assignment text from blocked students | 5 | Decide with SEC-12 |
| D13 | Release the backend before the frontend | 5 | Yes, after section 14, with section 5's limits announced |
| D14 | How instructors are assigned to courses | 5, 6 | Define before relying on admin-created courses |
| D15 | Manual-only deployment workflow | 5 | Yes |
| D16 | Move `env()` reads into configuration | 5 | Yes, as a small tested change before release |

## 16. Final recommendation

**Do not deploy.** In order:

1. Check `ADMIN_EMAILS` and the administrator accounts on production now (9.2).
2. Confirm the deployment triggers, then branch and open a pull request.
3. Fix D16, if approved, in that branch.
4. Send the Member 6 handoff and ask Members 3 and 7 for their reviews.
5. Record the production environment and define backend deployment and rollback.
6. Test in staging, run the audits, then request deployment approval.
