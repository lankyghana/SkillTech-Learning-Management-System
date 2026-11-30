# Phase 2.3: Final Backend Hardening

**Project:** SkillTech Cohort Enrollment & Learning Management Platform
**Prepared for:** Member 5 (Modernization Lead 1) and the development team
**Date:** 2026-11-28
**Base:** branch `main`, commit `d7ac41c`, on top of the uncommitted Phase 2, 2.1 and 2.2 changes. Nothing is committed or pushed.
**Builds on:** [Phase 2](PHASE_2_CRITICAL_FIXES.md), [Phase 2.1](PHASE_2_1_DATA_INTEGRITY_AND_ACCESS_CONTROL.md) and [Phase 2.2](PHASE_2_2_REMAINING_BACKEND_RISKS.md). IDs such as SEC-12 come from the Phase 1 assessment.

This report replaces these Phase 2.2 statements: resubmission after grading (the `submission-history/` copies and the 503 response are gone), which files are protected, the move command's coverage, upload limits, the download rate limit, the proposed migration's verification, and course deletion with announcements or messages.

## 1. Status

| # | Task | Status | Blocked by |
|---|---|---|---|
| 1 | Block resubmission after grading | **Done** | |
| 2 | Retention migration | **Reviewed, extended and tested. Not approved, not applied** | Member 7 |
| 3 | Assignment files, recordings, description links | **Done** (gaps in section 4) | |
| 4 | Upload and download hardening | **Done, except malware scanning** (not integrated) | Hosting information, team decision |
| 5 | Public image and signed link policy | **Documented. Pending agreement** | Members 3 and 6 |
| 6 | Restrictions and submissions | **Confirmed by tests** | Team confirmation of D8 |
| 7 | Frontend integration | **Checked against the source. Not coordinated, no frontend change** | Member 6 |

### Completion criteria

| Criterion | Met? |
|---|---|
| Approved graded-submission rule enforced | Yes |
| Remaining protected file types reviewed and secured | Yes, with the gaps in section 4 |
| Upload and download controls hardened | Yes, except malware scanning |
| Public image and signed link policies agreed or marked pending | Yes: pending |
| Retention migration reviewed by Member 7 | **No** |
| Frontend requirements coordinated with Member 6 | **No.** Written in sections 9 and 10; not sent or acknowledged |
| Targeted tests pass | Yes |
| Report complete | Yes |

Phase 3 has not been started. The open blockers and decisions are in sections 14 to 16.

## 2. Initial inspection

- No file had changed since the Phase 2.2 report when this phase began.
- No commit, branch or file showing work or sign-off from Member 6 or Member 7 was found. Their tasks are treated as not done. The only other branch is an unrelated bot branch from 2025-11-17.
- `git-history.txt` and `software-evolution-research.zip` were already untracked and were not touched.

| Issue investigated | Finding |
|---|---|
| Students could replace graded work | Confirmed. Fixed |
| Deleting a course removed announcements and messages | Confirmed. Now refused by the API |
| Assignment instructions, attachments and hosted recordings reachable without entitlement | Confirmed. Fixed |
| Download limit of 60 per minute shared with the API | Confirmed in the route setup. Replaced for download routes |
| Thumbnail and course uploads checked by type and name only | Content checks added |
| Existing migrations on a fresh MySQL or PostgreSQL database | **New finding: they fail** (section 6) |
| Assignments created on the instructor screen | **New finding: they have no course, so students never see them** (section 10) |
| Module descriptions on the student course dashboard did not sign private files | Found in this phase's review. Fixed |

## 3. Decisions approved

Recorded from Member 5's answers on 2026-11-28.

| Decision | Answer | Result |
|---|---|---|
| D1: resubmission after grading | Approved: block it | Implemented |
| D2: retention migration | **Not approved yet** | Left in `migrations-proposed` |
| D3: announcements and messages when a course is deleted | Block the deletion | API implemented. Database rule is part of the unapproved migration |

## 4. Fixes implemented

### 4.1 Graded work is final (Task 1)

- A submission with a grade cannot be changed. The API answers 422 with code `SUBMISSION_ALREADY_GRADED` and a message telling the student to contact the instructor.
- The check runs before any file is stored and again under the same row lock that grading takes.
- Nothing about the graded work changes: text, files, grade, feedback and timestamps.
- Ungraded work can still be resubmitted. Instructors can still grade and regrade. `grade_outdated` is kept.
- A submission holds at most 10 files.
- There is no way to reopen graded work (D11). No version history was added.

### 4.2 Protected files and links (Task 3)

| Material | How it is protected now |
|---|---|
| Assignment instructions | Entitled users get signed links. Others see `(file unavailable)` in place of platform files |
| Assignment attachment | New or changed values must be the reference of a private upload for the same course. Blocked users get `null` for a platform file |
| Linking another course's older file in instructions | Refused for instructors; administrators may share material |
| Session recording hosted by the platform | Signed link for entitled users |
| External recording or link | Returned unchanged. Its protection depends on the provider's own settings |
| Private course upload linked in a module or lesson description | Signed on the curriculum and student course dashboard for entitled users |
| Older public file linked only in a description | Stays public |

The move command now also moves older files used by assignments and recordings. It skips files of assignments that have no course.

**Gaps:**

- Blocked students still see assignment titles and instruction text (SEC-12). Only platform files are withheld.
- Private course uploads linked in a **course** or **session** description are not signed, so the link fails when clicked. They are not exposed.
- Meeting links are unchanged.
- A hosted recording uses a 10-minute link. Seeking in a long video may fail after it expires (not tested in a browser).

### 4.3 Uploads (Task 4)

| Kind | Types | Limit |
|---|---|---|
| Course material | pdf, doc, docx, ppt, pptx, xls, xlsx, zip, png, jpg, jpeg, webp, mp4 | 10 MB |
| Submission | The same without mp4, plus txt | 10 MB per file, 10 files |
| Public image (no course) | png, jpg, jpeg, webp | 5 MB |
| Course thumbnail | png, jpg, jpeg, webp, gif | 5 MB (was 10 MB) |
| Avatar | png, jpg, jpeg, webp | 5 MB |

- The content must match the type: file signature for pdf, legacy Office, zip and mp4; internal structure for docx, xlsx and pptx; image header for images; no null bytes for text.
- Error messages state the limit, the accepted types, or that the content does not match the name.
- Thumbnails and avatars are named from their content, so a mislabelled real image is accepted.
- No dependency was added.

### 4.4 Malware scanning: not available

- No scanner was found on the development machine. The production hosting could not be inspected and is not recorded in the repository.
- **Uploads are not scanned.** The content checks stop renamed files. They do not detect malicious documents, macros or archive contents.
- Proposed (D10): if the server can run ClamAV, call `clamdscan` through Symfony Process, switched on by configuration, and refuse the upload when scanning is on but unavailable. On shared hosting without it, either scan `storage/app` on a schedule and quarantine matches, or use an external scanning service after agreeing that student files may be sent to it. Test with the EICAR test file.

### 4.5 Download rate limit

Download routes no longer count against the general limit of 60 per minute, which is unchanged for the rest of the API.

| Counted by | Requests per minute |
|---|---|
| Identified user (valid signed link or bearer token) | 240 |
| Requests identifying nobody | 30 per address |
| Everything from one address | 1200 |

- A forged link cannot use up another user's allowance.
- The numbers are **estimates**. There is no traffic data. Change them in `config/downloads.php`.
- No trusted proxy is configured. If production sits behind a proxy or CDN, all users may share one address.
- Files are served through PHP. These limits reduce abuse but are not protection against a distributed attack.

### 4.6 Course deletion

Deleting a course is now also refused (409 `COURSE_HAS_RECORDS`) when it has announcements or messages.

## 5. Restrictions and submissions (Task 6)

| Check | Result |
|---|---|
| Overdue or restricted students cannot submit | Confirmed |
| Deactivated accounts cannot submit | Confirmed |
| Students cannot reach other students' submissions | Confirmed |
| Instructors reach only their own courses | Confirmed |
| Payment fulfilment keeps manual restrictions | Confirmed |
| Reactivation keeps manual restrictions | Confirmed |

No behaviour was changed for this task.

## 6. Database migration status (Task 2, owner: Member 7)

**Status: not approved, not applied.** File: `backend/database/migrations-proposed/2026_11_28_000001_restrict_historical_record_deletes.php`. `php artisan migrate` does not read that folder.

### 6.1 Change since Phase 2.2

It now covers 18 relationships. Added: `announcements.course_id` (cascade to **restrict**) and `messages.course_id` (cascade to **set null**). The rest are listed in section 3.1 of the Phase 2.2 report. It changes no rows.

### 6.2 Verification

| Engine | Result | Condition |
|---|---|---|
| SQLite, in memory | Passed | |
| MySQL 8.4.8, temporary local server | Passed | Existing migrations reordered in a scratch copy |
| PostgreSQL 15.16, temporary local server | Passed | Reordered, and two statements corrected, in a scratch copy |

On MySQL and PostgreSQL: all 18 delete rules changed; seeded rows unchanged; unique and check constraint count unchanged; direct deletes of users, courses, payments, assignments and submissions with history refused; an announcement blocks course deletion; a message survives it without its course link; rollback restores the old rules; the migration can be applied again; an orphaned row stops it with nothing changed. `enrollments.payment_status` rejects unknown values on both (Phase 2.2 found the check missing on SQLite).

The temporary servers were stopped and their data deleted. No existing database was contacted.

### 6.3 Existing migrations fail on a new database

These problems predate this work. **No committed migration was changed.**

| Migration | Problem | MySQL | PostgreSQL |
|---|---|---|---|
| `2025_11_21_040218_create_course_modules_table` | Runs before `..._create_courses_table` but has a foreign key to `courses` | Fails | Fails |
| `2026_01_03_120000_add_published_price_...` | Writes `1`/`0` into the boolean `published` | Runs | Fails |
| `2026_01_06_000001_add_balance_fields_...` | Writes `0` into the boolean `access_locked` | Runs | Fails |

- Effect: a new MySQL or PostgreSQL database cannot be built from the repository, including by the `php artisan migrate --seed` step in `docs/DEPLOYMENT.md`. SQLite hides the first problem.
- Options for Member 7: use boolean literals; and fix the order without creating the table twice. `2026_01_03_120020_create_course_modules_table` already creates it when missing, with a slightly different definition. Renaming or removing a migration affects servers that recorded the old name, so check `php artisan migrate:status` there first, and check what depends on the table in between.

### 6.4 Blockers before it can be applied

1. Member 7 has not reviewed or approved it.
2. The production engine and version are not recorded. MariaDB was not tested.
3. No run on a copy of production data: orphaned rows, duration and table locking are unknown.
4. MySQL schema changes are not transactional. A failure between dropping and re-adding a key leaves it missing; the next run reports it and stops, and the key must be added by hand. Take a backup and use a maintenance window.
5. When moving the file to `database/migrations`, update `ProposedRetentionMigrationTest`, which expects the proposed folder.

## 7. Public image and signed link policy (Task 5)

**Pending agreement (Members 3 and 6, coordinated by Member 5).** This describes current behaviour. The image policy was not changed. Section 4.2 added assignment files and hosted recordings to the private set, as Task 3 required.

| Public | Private |
|---|---|
| Course thumbnails and banners | Uploads made with a `course_id` |
| Profile avatars | Student submissions |
| Images uploaded without a `course_id` | Resource files (older ones after the move command) |
| Older files that no protected material uses, including those linked only in descriptions | Files used by lessons, assignments and hosted recordings (older ones after the move command) |

| Question | Current behaviour | Recommendation |
|---|---|---|
| Can a link be shared while valid? | Yes. Whoever holds it can use it | Accept for now |
| Is 10 minutes appropriate? | Used for all files. Long videos may be affected | Keep; review after Member 6 tests video |
| Bound to a user or only signed? | Names a user inside the signature. Not bound to a session, device or address; still works after sign-out | Accept for now |
| Access removed after a link was issued? | Entitlement is checked on every request, so it stops at once (tested: enrollment removed, balance overdue, account suspended) | Keep |

Links appear in browser history and server logs.

## 8. Files changed in this phase

All paths are under `backend/`. Several already carried earlier uncommitted changes. No frontend, dependency, `.env` or committed migration file was changed.

| File | Change |
|---|---|
| `app/Http/Controllers/Api/SubmissionController.php` | Graded block, file cap, upload rules, locked grading |
| `app/Http/Controllers/Api/StudentAssignmentController.php` | `is_graded`; protected assignment files |
| `app/Http/Controllers/Api/AssignmentController.php` | Attachment input; protected assignment files |
| `app/Http/Controllers/Api/CourseController.php` | Deletion block; thumbnail rules |
| `app/Http/Controllers/Api/{CourseSessionsController,SessionsController}.php` | Protected recordings |
| `app/Http/Controllers/Api/{CurriculumController,StudentCoursesController}.php` | Private files in descriptions |
| `app/Http/Controllers/Api/{UploadController,UserProfileController}.php` | Shared upload rules |
| `app/Models/Assignment.php` | `attachment_url` can be saved |
| `app/Providers/AppServiceProvider.php`, `routes/api.php`, `config/downloads.php` (new) | Download rate limit |
| `app/Rules/FileContent.php`, `app/Support/UploadRules.php` (new) | Upload checks |
| `app/Support/AssignmentFiles.php` (new), `LessonFiles.php`, `ResourceFiles.php` | Protected material |
| `app/Support/Submissions.php` | Snapshot code removed |
| `routes/console.php` | Move command wording and coverage |
| `database/migrations-proposed/…restrict_historical_record_deletes.php` | Two relationships added |
| `tests/Feature/{GradedSubmission,ProtectedMaterial,DownloadLimitAndLink,UploadHardening}Test.php` | **New** |
| `tests/Feature/{SubmissionFile,CourseDeletion,ProposedRetentionMigration}Test.php` | Updated |

## 9. API changes (for Member 6 and Member 8)

| Endpoint | Change |
|---|---|
| `POST /api/student/assignments/{id}/submissions` | 422 `SUBMISSION_ALREADY_GRADED` (also in `errors.submission`); 422 on `file` for an 11th file or mismatched content; the 503 response no longer exists |
| `GET /api/student/assignments/{id}` | `my_submission.is_graded` (boolean, no grade) |
| `GET /api/student/assignments`, `/{id}`; `GET`, `POST`, `PUT /api/assignments…` | Add `file_access: {allowed, reason}` for assignments with a course. File links are signed, or `(file unavailable)` and `attachment_url: null` |
| `POST`, `PUT /api/assignments` | Accept `attachment_url`: the `reference` returned by an upload for that course. Otherwise 422. 422 on `instructions` for another course's file |
| `GET /api/courses/{id}/sessions`, `GET /api/sessions/{id}` | Hosted `recording_url` is a signed link |
| `GET /api/courses/{id}/curriculum`, `GET /api/student/courses/{id}/dashboard` | Private uploads in descriptions are signed for entitled users |
| `POST /api/admin/courses/{id}/curriculum` | Signed links in descriptions are stored as stable references |
| `DELETE /api/courses/{id}` | 409 also for `announcements` and `messages`, both listed in `records` |
| `POST /api/uploads`, course thumbnail, avatar | Limits and content checks in section 4.3 |
| All file download routes | New limits; 429 with `Retry-After` |

## 10. Frontend integration status (owner: Member 6)

Checked by reading the source under `src/`. Nothing was run in a browser or changed. The live site serves the committed bundle in `backend/public/app`.

| # | Requirement | Status | Needed |
|---|---|---|---|
| 1 | Submission screen sends files to the submission endpoint | **No.** `AssignmentView.tsx` uploads to `/api/uploads` (403 for students), then sends `file_url` | Send `body` and `file` as `multipart/form-data`; show server messages, including the graded one; use `is_graded` |
| 2 | Text-only submissions | Work (backend test added) | Nothing |
| 3 | Expired signed links handled | **No.** `Resources.tsx` is a plain link; the user sees raw JSON | Reload data and retry on `DOWNLOAD_LINK_INVALID` |
| 4 | Thumbnail pickers limited to supported formats | **No.** `CourseForm.tsx` and `CreateEditCourse.tsx` accept `image/*` and show a generic error | `accept=".png,.jpg,.jpeg,.webp,.gif"`; mention 5 MB; show the server message |
| 5 | Deactivate and reactivate controls | **None in the source** | Add them using the two endpoints |
| 6 | Restricted-access messages | Partly. Login shows the server message; `ACCESS_RESTRICTED` and `ACCOUNT_RESTRICTED` are not handled elsewhere | Show the server message |
| 7 | Instructors cannot use course deletion | Met in the source: no instructor page calls it, and the API refuses (403) | Show the server message on 409 in `CourseManagement.tsx` |
| New | `NewAssignment.tsx` sends no `course_id` (nor does the live bundle) | **Existing defect.** Such assignments are not listed to students and accept no submissions | Add a course selector (D9) |

Also: show the submission files and `grade_outdated` to instructors, and send `course_id` when uploading course material. This corrects Phase 2's mention of an instructor delete button: none exists in the current source.

## 11. Deployment requirements

Run from `backend` on the target server. Deployment of this code needs **no database migration**.

1. Back up the database and `storage/app`.
2. Complete the earlier checks if not already done: Phase 2 sections 2.1 and 2.2 (old `access_locked` flags, administrator accounts) and Phase 2.1 sections 2.1 and 2.2 (accounts that cannot sign in, public upload folder). None is confirmed as done.
3. Deploy the code, then rebuild caches: `php artisan config:cache` and `php artisan route:cache` if the server caches them. **With a stale configuration cache, `config/downloads.php` is missing and file downloads fail.**
4. Confirm `storage/app/private` is writable by the web user.
5. Confirm PHP `upload_max_filesize` and `post_max_size` exceed 10 MB (checked on the development machine only).
6. Find out whether a proxy or CDN is in front of the application (section 4.5).
7. Run `php artisan resources:secure-files`, read the output, then run it with `--apply`. If an earlier version of the command was already run, run it again: it now also covers assignments and recordings.
8. Release the matching frontend after verifying its build. Pushing to `main` triggers the Vercel frontend deployment.

What users will notice: graded work is final; more file and size refusals; assignment attachments must be course uploads; blocked students see `(file unavailable)`; courses with announcements or messages cannot be deleted.

## 12. Tests executed

Each file was run on its own against in-memory SQLite, with fake storage disks and a fake payment gateway. No real payment was made.

| Test file | Tests | Assertions |
|---|---|---|
| `GradedSubmissionTest` (new) | 7 | 55 |
| `ProtectedMaterialTest` (new) | 12 | 105 |
| `DownloadLimitAndLinkTest` (new) | 9 | 193 |
| `UploadHardeningTest` (new) | 7 | 64 |
| `SubmissionFileTest` | 11 | 108 |
| `CourseDeletionTest` | 6 | 36 |
| `ProposedRetentionMigrationTest` | 9 | 54 |
| `ResourceFileAccessTest` | 23 | 96 |
| `UserDeletionTest` | 15 | 92 |
| `LessonFileAccessTest` | 14 | 91 |
| `PaymentVerificationTest` | 14 | 67 |
| `PaymentInitiationAuthTest` | 10 | 30 |
| `InstructorOwnershipTest` | 9 | 39 |
| `LessonContentAccessTest` | 8 | 86 |
| `AdminPrivilegeTest` | 7 | 33 |
| `UploadValidationTest` | 5 | 29 |
| `ManualRestrictionTest` | 5 | 24 |
| `SessionsApiTest` | 5 | 13 |
| `AccountStatusTest` | 4 | 26 |
| `AssignmentDeletionTest` | 4 | 28 |
| `AuthRoleMismatchTest` | 3 | 10 |
| `AuthTest`, `PaymentBalanceTest`, `BalancePaymentInitiationTest`, `PaymentInitiationIdempotencyTest`, both `ExampleTest` | 6 | 34 |

**Total: 27 files, 193 tests, 1313 assertions, all passing.** Changed PHP files pass the syntax check. The API route list loads.

Most tests were written after the code, so there is no failing-before result for them. The server database checks in section 6.2 used a temporary script that is not in the repository.

## 13. Tests skipped and unverified

**Not run:** the full suite in one process, frontend tests, browser tests, builds, static analysis, security scans, dependency audit, benchmarks.

**Not verified:**

- The application test suite on MySQL, PostgreSQL or MariaDB (only the migration script ran there).
- Row locking under concurrent requests, including grading during a resubmission.
- Genuine legacy Office files (`.doc`, `.xls`, `.ppt`): only the signature check was tested.
- Signed links and video playback in a browser; large uploads through the production web server.
- The move command on real files; production configuration.

## 14. Remaining security risks

| Risk | Priority |
|---|---|
| Older files stay public until the move command is run | High |
| Direct database deletes still cascade until D2 | High |
| Uploads are not scanned for malware | Medium |
| A student can resubmit while the instructor is marking; the grade then attaches to the newer work and is not flagged | Medium |
| Blocked students still see assignment text and module titles (SEC-12) | Medium |
| Images uploaded without a course are public | Medium |
| No storage limit per user or course | Medium |
| `ADMIN_EMAILS` protection is lost with cached configuration (SEC-22) | Medium |
| `suspended` means both deactivation and manual suspension; `app:bootstrap-admin --force` overrides a restriction | Medium |
| Signed links can be shared for 10 minutes | Low |
| Older uploads are not tied to a course | Low |
| Download limits are untested against real traffic | Low |
| Unused files accumulate | Low |

SEC-09, 14, 15, 16, 19, 23 and TD-02 from the Phase 2 report are unchanged.

## 15. Tasks by member

None of these is confirmed as done.

| Member | Tasks | Blocks |
|---|---|---|
| 3 (Quality & Debt) | Review file access and signed links; D5, D6, D7, D10; public upload folder check | Task 5 |
| 4 (Testing) | Review coverage; browser tests for submission, files and video | |
| 5 (Coordination) | Confirm D8, D9, D11, D12; account and `access_locked` reviews; send sections 9 and 10 to Member 6; review and commit the changes | |
| 6 (Frontend) | Section 10; D5, D9 | Task 7; file submission on the live site |
| 7 (Database) | Review the migration (D2); fix the existing migrations (section 6.3); record the production engine; D4 | Task 2; new database setup |
| 8 (Documentation) | API documentation from section 9; update `docs/DEPLOYMENT.md` | |
| 9 (Testing) | Regression baseline on the production database engine; large uploads; row locking | |

## 16. Outstanding decisions

| ID | Decision | Who | Recommendation |
|---|---|---|---|
| D2 | Apply the retention migration | Member 7 | Approve after a run on a copy of production data |
| D4 | Archiving instead of deleting courses and assignments | Member 7 | Courses already have an `archived` status; consider the same for assignments later |
| D5 | Make every upload private by default | Members 3 and 6 | Yes, once the frontend states each upload's purpose |
| D6 | Authors keep their own files after losing course access | Members 3 and 5 | Keep |
| D7 | Signed link sharing and lifetime | Members 3 and 6 | Section 7 |
| D8 | Blocked students cannot submit (implemented in 2.2) | Member 5 | Confirm |
| D9 | Require a course for new assignments | Members 5 and 6 | Yes, when the screen sends it. Requiring it now would break creation |
| D10 | Malware scanning approach | Members 3 and 5 | Section 4.4, after confirming hosting |
| D11 | Correcting or reopening graded work | Team | An instructor or administrator "reopen" action in a later phase |
| D12 | Hide assignment text from blocked students | Member 5 | Decide together with SEC-12 |
