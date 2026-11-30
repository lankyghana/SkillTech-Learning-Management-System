# Phase 2.2: Remaining Backend Risks

**Project:** SkillTech Cohort Enrollment & Learning Management Platform
**Prepared for:** Member 5 (Modernization Lead 1) and the development team
**Date:** 2026-11-28
**Base:** branch `main`, commit `d7ac41c`, on top of the uncommitted Phase 2 and 2.1 changes. Nothing is committed or pushed.
**Builds on:** [PHASE_2_CRITICAL_FIXES.md](PHASE_2_CRITICAL_FIXES.md) and [PHASE_2_1_DATA_INTEGRITY_AND_ACCESS_CONTROL.md](PHASE_2_1_DATA_INTEGRITY_AND_ACCESS_CONTROL.md). IDs such as SEC-12 come from the Phase 1 assessment.

## 1. Status

| # | Task | Status | Still outstanding |
|---|---|---|---|
| 1 | Database referential integrity | **Migration prepared, not applied** | Member 7 approval (D2 to D4) |
| 2 | Private uploads and lesson files | **Implemented** | Images uploaded without a course stay public; older files stay public until the command is run |
| 3 | Student file submissions | **Backend implemented** | The live screen still cannot send files (Member 6) |
| 4 | Overwriting graded work | **Not decided.** Safeguards only | A business rule (D1). Students can still replace graded work |
| 5 | File security command | **Reviewed and extended** | Not run on real files |
| 6 | Deactivation and access status | **Reviewed, two gaps fixed** | Operational audit (section 8) |

No migration was run against a real database for this work, no existing data or file was changed, and no real payment was made. No frontend file, dependency or environment variable was changed.

This report replaces these Phase 2.1 statements: reactivation behaviour, what `POST /api/uploads` accepts, protection of lesson files, and what the move command covers.

## 2. Before deployment

### 2.1 What users will notice

| Change | Effect |
|---|---|
| Documents, archives and videos need a `course_id` when uploaded | Without it: 422. In the frontend source, only the student submission screen uploads documents this way, and it already fails |
| A student without current course access cannot submit | Includes overdue and manually restricted students, who could submit before |
| A submission needs text or a file | An empty submission is refused with 422 |
| `file_url` on a submission is refused | It was silently ignored before |
| Empty text no longer erases earlier text | Applies when resubmitting |
| Lesson file links expire after 10 minutes | Reload the page for new links |
| Any restricted account is refused on protected routes | Now includes staff with an existing session |

### 2.2 Steps, from the `backend` folder

1. Back up the database and `storage/app`.
2. Complete checks 2.1 and 2.2 of the Phase 2.1 report if not already done.
3. Deploy the code. If the server caches routes or configuration, rebuild both (`php artisan route:cache`, `php artisan config:cache`). There are new routes.
4. Confirm the web user can write to `storage/app/private`.
5. Confirm PHP `upload_max_filesize` and `post_max_size` are above 10 MB. The development machine is; production was not checked.
6. Run `php artisan resources:secure-files`, read the output, then run it with `--apply` (section 7).

The database migration in section 3 is **not** part of this deployment.

**Check the download rate limit (not tested).** The API allows 60 requests per minute. Links opened by the browser carry no sign-in token, so they are counted per IP address. A lesson with many images, or a class sharing one connection, could receive HTTP 429.

## 3. Task 1: Database referential integrity

**Root cause.** Most foreign keys use `cascade`. Phase 2.1 blocks the dangerous deletions in the API, but a direct database or console delete still removes history.

### 3.1 Proposed changes

| Relationship | Today | Proposed | Reason |
|---|---|---|---|
| `enrollments.student_id`, `enrollments.course_id` | cascade | restrict | Enrollment history |
| `enrollments.payment_id` | set null | restrict | Keeps the link to the payment that paid for it |
| `payments.student_id`, `payments.course_id` | cascade | restrict | Financial record |
| `certificates.student_id`, `certificates.course_id` | cascade | restrict | Awarded credential |
| `assignments.created_by` | cascade | restrict | Would remove every submission to those assignments |
| `submissions.user_id`, `submissions.assignment_id` | cascade | restrict | Student work |
| `submission_files.submission_id` | cascade | restrict | Student work |
| `grades.submission_id`, `grades.graded_by` | cascade | restrict | Academic record |
| `announcements.author_id` | cascade | restrict | Communication history |
| `messages.sender_id`, `messages.recipient_id` | cascade | restrict | Communication history |

### 3.2 Left unchanged

| Relationship | Today | Comment |
|---|---|---|
| `courses.instructor_id` | restrict | Already safe |
| `assignments.course_id` | set null | Keeps the assignment and its submissions. Students no longer see it |
| `announcements.course_id`, `messages.course_id` | cascade | **Decision D3** |
| `course_modules`, `course_lessons`, `course_sessions`, `resources` (course and module keys) | cascade, or set null for a session's module | Course content that follows its course |
| `enrollment_intents.user_id` | cascade | Unfinished registrations |

### 3.3 The migration

File: `backend/database/migrations-proposed/2026_11_28_000001_restrict_historical_record_deletes.php`

- `php artisan migrate` does **not** read this folder. After approval, move the file to `database/migrations`.
- Its date places it after the 36 existing migrations.
- Before changing anything it stops if a key is missing, has an unexpected delete rule, or has orphaned rows.
- Keys already changed are skipped, so it can be run again.
- It changes no rows. `down()` restores today's rules, and with them the cascade risk.
- On MySQL and PostgreSQL each key is dropped and added again.
- On SQLite each table is rebuilt from its own definition. Laravel's built-in rebuild drops check constraints, so it was not used.

**Verified on in-memory SQLite only:** rows, check constraints and unique indexes survive; direct deletes of history are refused; the API can still delete records without history; rollback and reapply work.

**Not verified:** MySQL and PostgreSQL, duration and table locking on real data.

**If it fails on MySQL:** schema changes there are not transactional. A failure between dropping and re-adding a key leaves that key missing. The next run reports it and stops; add the key by hand.

**When moving the file:** `ProposedRetentionMigrationTest` expects it in the proposed folder. Update that test in the same change.

**Found while testing:** in a SQLite database built from the current migrations, `enrollments.payment_status` has already lost its check constraint. MySQL and PostgreSQL were not checked.

## 4. Task 2: Private files

### 4.1 Upload pathways

| Pathway | Stored in | Visibility |
|---|---|---|
| `POST /api/uploads` with `course_id` | private, `course-files/{course}/` | **Private from the start (new)** |
| `POST /api/uploads` without `course_id` | public, `uploads/` | Public. **PNG, JPEG and WebP only (new)** |
| Course thumbnail on create or update | public, `uploads/` | Public on purpose |
| Profile avatar | public, `avatars/` | Public on purpose |
| Student submission | private, `submissions/{assignment}/{student}/` | **Private (new)** |

Private files are not reachable through `/storage/` (tested: 403). Downloads go through the application, which checks entitlement on every request.

Images uploaded without a course remain public so that existing thumbnail uploads keep working. Making every upload private needs the frontend to say what each upload is for (D5).

### 4.2 Files inside lesson text

**Root cause.** Phase 2 hid lesson text from users without access, but the files linked in it sat on the public disk. Anyone with the address could open them.

**Fix.**

- A course upload returns a stable `reference` (`/api/course-files/{course}/{name}`) to put in lesson text.
- When an entitled user loads the curriculum, that reference and older `/storage/uploads/...` links become signed links for that user, valid for 10 minutes.
- Saving the curriculum turns signed links back into stable references, so expiring or personal links are not stored.
- The file endpoint checks course access at the time of the request. Students receive only files that the course's lessons use. Administrators and the course instructor can also preview unused uploads for the course.
- A lesson cannot unlock another course's upload or a student's submission.
- Course resources may use the same reference. The resource download refuses submission folders and other courses' uploads.

**Fixed during final review:** a resource path written as `./submissions/...` passed that folder check and returned a student's file (reproduced by a test). Only plainly spelled paths are accepted now. No API creates or edits resource rows, so this needed direct database access.

**Not protected:**

- Links in course, module or lesson descriptions, topics and learning outcomes.
- `assignments.instructions` and `assignments.attachment_url`.
- Session recording and meeting links.
- Lesson links to public files outside `uploads/`.

**Limitation:** older files in `uploads/` do not record which course owns them. Any course whose lesson text links one gives its participants access to it. Only administrators can edit lesson text.

### 4.3 Deletion and replacement

- No endpoint deletes course, resource or submission files.
- Removing an avatar deletes that avatar file.
- Replacing a thumbnail or avatar, removing a lesson, or deleting a course leaves unused files behind. No cleanup was added.
- New files get random names, so uploads do not overwrite each other.

## 5. Task 3: Student file submissions

**Root cause.** Two failures in sequence. The screen uploads to `/api/uploads`, which students may not use (403). It then sends `file_url`, which the backend ignored. Nothing wrote to `submission_files`.

**Fix.** The submission endpoint accepts the file itself.

| Rule | Behaviour |
|---|---|
| Input | `multipart/form-data` with `body`, `file`, or both |
| Types | pdf, doc, docx, ppt, pptx, xls, xlsx, zip, txt, png, jpg, jpeg, webp. Content and extension are both checked |
| Size | 10 MB per file |
| Who may submit | Students with current access to the assignment's course (administrators bypass). Assignments without a course accept no student submissions |
| Storage | Private disk, random name. The original name, type and size are recorded |
| Download | The author, the course instructor, or an administrator. Restricted accounts are refused |
| Resubmission | One submission per student and assignment. Files are added, never replaced. The first creation time is kept and `submitted_at` is updated |

Authors can still download their own files after losing course access (D6). Existing grades are not changed by submitting.

## 6. Task 4: Resubmission after grading

**Current model.** One submission per student per assignment, and one grade per submission. Resubmitting overwrites the text. Regrading overwrites score and feedback. There is no version history.

### 6.1 Options

| | A. Block after grading | B. Allow, require regrade | C. Keep versions |
|---|---|---|---|
| Student | Clear and final. A mistake cannot be corrected without a new way to reopen | Can improve work. The old grade is pending until reviewed | Can improve work and see what each grade refers to |
| Instructor | No rechecking | Needs a regrade queue and more marking | Marks a specific version. More complex screens |
| History | Graded work stays as marked. Changing a grade still overwrites it | Old work and grade are lost unless stored separately | Complete. Best for disputes |
| Effort | Small. No migration | Small to medium, plus frontend | New tables and data migration (Members 6 and 7) |

**Recommendation:** adopt **A** now, because it needs no migration and keeps every grade matched to the work it was given for. Move to **C** if the team wants students to resubmit. **Neither is implemented.**

### 6.2 Safeguards implemented (no rule change)

- Before graded work is changed, a private copy of the text, grade and file list is written to `submission-history/`. If the copy cannot be written, the request returns 503 and nothing changes.
- The instructor's submission list includes `grade_outdated: true` when work was resubmitted after grading.
- Saving a grade again, even unchanged, clears that flag.
- Files are only added, and empty text no longer erases earlier text.

**Limits:** the copies have no screen or API; they must be included in backups; changing a grade still overwrites the earlier one; and if a student resubmits while the instructor is marking, the grade can attach to the newer work without being flagged.

## 7. Task 5: `resources:secure-files`

| Question | Answer |
|---|---|
| Default | Dry run. Lists what would happen and changes nothing |
| `--apply` | Copies each file to the private disk, compares checksums, then removes the public copy. No database row changes |
| Run twice | Safe. Moved files are counted as "Already private" |
| Missing file | Warning and count. Does not fail the command |
| Identical private copy exists | The public copy is removed |
| Different private file with the same name | "Conflict", also shown in the dry run. Neither file is changed |
| Copy cannot be verified | The public file stays; a copy made in that run is removed |
| Used by a public page, profile, assignment, session, announcement, message, certificate, or a lesson link it cannot rewrite | Skipped with a warning |
| Exit code | 1 only when `--apply` leaves a file public that needs attention. Read the dry-run output; it exits 0 |

**Coverage.** Files used by course resources, and older uploads under `uploads/` linked from lesson text. New course uploads and submissions are private already. It does not cover files that nothing references, files linked only from the places listed as not protected in section 4.2, or lesson links outside `uploads/`.

**Backup and recovery.**

- Back up `storage/app` and the database first.
- There is no reverse command. To undo one file, move it from `storage/app/private` back to the same path under `storage/app/public`.
- If the code is rolled back after files were moved, the old direct links stop working until the files are moved back.
- Run it as the web application's system user, and do not run two at once.

The command was tested only with fake storage disks.

## 8. Task 6: Deactivation and access status

| Check | Result |
|---|---|
| Only administrators can deactivate or reactivate | Confirmed: route role and controller check |
| Deactivated users cannot sign in | Confirmed (403), including after a payment is verified |
| Existing sessions | Tokens are revoked. **Fixed:** a restricted status now blocks any remaining token, for every role |
| Reactivation keeps manual restrictions | **Fixed:** deactivation no longer overwrites a different restricted status, and reactivation only undoes `suspended` (otherwise 409). A course-level restriction (`access_locked`) is untouched |
| Payment fulfilment | Records the payment and enrollment; does not reactivate or issue a token |
| History | No academic or financial record is changed |

**Known inconsistencies:**

- `suspended` is used both by deactivation and by any manual suspension. Reactivation cannot tell them apart.
- `app:bootstrap-admin --force` sets the account to `active`, overriding a restriction.
- SEC-22: `ADMIN_EMAILS` is read with `env()`, so with cached configuration protected administrators lose that protection.

**Audit queries** (read only; checked for syntax on an empty database, not run on real data):

```sql
-- Restrictions the API cannot lift
SELECT id, role, status FROM users WHERE status NOT IN ('', 'pending', 'active', 'suspended');

-- Confirm each suspension is intended before anyone reactivates it
SELECT id, role, updated_at FROM users WHERE status = 'suspended';

-- Staff still marked pending
SELECT id, role FROM users WHERE role IN ('instructor', 'admin') AND status = 'pending';

-- Students flagged as enrolled who have no enrollment
SELECT u.id FROM users u WHERE u.role = 'student' AND u.has_active_enrollment
  AND NOT EXISTS (SELECT 1 FROM enrollments e WHERE e.student_id = u.id);

-- Enrolled students who are not active
SELECT DISTINCT u.id, u.status, u.has_active_enrollment FROM users u
  JOIN enrollments e ON e.student_id = u.id
  WHERE u.role = 'student' AND (NOT u.has_active_enrollment OR u.status <> 'active');

-- Restricted accounts that still hold tokens
SELECT u.id, u.status, COUNT(*) AS tokens FROM users u
  JOIN personal_access_tokens t ON t.tokenable_id = u.id
  WHERE u.status NOT IN ('', 'pending', 'active') GROUP BY u.id, u.status;
```

## 9. API changes (Member 6)

| Endpoint | Change |
|---|---|
| `POST /api/uploads` | Optional `course_id` (403 if the user does not teach it). With it: `{url, reference, path, visibility: "private"}`; `url` is temporary, save `reference`. Without it: images only, `{url, path, visibility: "public"}`; otherwise 422 on `course_id` |
| `GET /api/course-files/{courseId}/{name}` | **New.** Signed link or bearer token. 401, 403 with `code`, 404 |
| `GET /api/course-files/{courseId}/legacy/{path}` | **New.** Same, for older uploads |
| `GET /api/courses/{id}/curriculum` | File links in `content` are signed, valid 10 minutes |
| `POST /api/admin/courses/{id}/curriculum` | Signed links are accepted and stored as stable references |
| `POST /api/student/assignments/{id}/submissions` | `multipart/form-data` `body`, `file`. 201 includes `submission_files`. 403 with `code`; 422 on `body`, `file` or `file_url`; 503 |
| `GET /api/student/assignments/{id}` | Adds `my_submission` (own work and files, no grade), or `null` |
| `GET /api/assignments/{id}/submissions` | Adds `submission_files` and `grade_outdated` |
| `GET /api/submission-files/{id}/download` | **New.** 401, 403, 404 |
| `GET /api/resources/{id}/download` | 404 for a submission or another course's upload |
| `POST /api/users/{id}/deactivate` | Keeps an existing different restricted status |
| `POST /api/users/{id}/reactivate` | 409 `STATUS_NOT_REACTIVATABLE` |
| Protected routes | 403 `ACCOUNT_RESTRICTED` for any restricted account |

Each item in `submission_files` has `id`, `original_name`, `mime_type`, `file_size` and a 10-minute `download_url`. Access `code` values are `NOT_ENROLLED`, `ACCESS_RESTRICTED`, `ENROLLMENT_INCOMPLETE`, `COURSE_NOT_STARTED` and `OUTSTANDING_BALANCE`. An expired or altered link gives `DOWNLOAD_LINK_INVALID`.

**Frontend follow-up:**

1. `AssignmentView.tsx`: send `body` and `file` as `multipart/form-data`; stop calling `/api/uploads`; show validation messages and `my_submission`.
2. `AssignmentSubmissions.tsx`: show files and the `grade_outdated` flag.
3. Send `course_id` when uploading course material.
4. Reload data when a link has expired.
5. The live site serves the committed bundle in `backend/public/app`. Verify a build before replacing it.

Text-only submissions from the current screen still work. Submissions with a file still fail until item 1 is done.

## 10. Security improvements

- Course material and student work are private from upload, with no public interval.
- Lesson-linked files follow the same payment, enrollment and restriction rules as resources.
- Students can reach only their own submissions; instructors only those for their own courses.
- Submitting now requires current course access.
- Path respelling can no longer get past the folder checks.
- Restricted staff lose access through existing sessions.
- Deactivation and reactivation can no longer lift an unrelated restriction.

Signed links work for anyone who holds them until they expire, including after sign-out, and appear in browser history and server logs (D7).

## 11. Files modified in this phase

All paths are under `backend/`. Several already carried earlier uncommitted changes.

| File | Change |
|---|---|
| `app/Http/Controllers/Api/UploadController.php` | Private course uploads; public images only |
| `app/Http/Controllers/Api/CourseFileController.php` | **New.** Serves lesson files |
| `app/Http/Controllers/Api/CurriculumController.php` | Signs links on delivery, stores stable references |
| `app/Http/Controllers/Api/CourseResourcesController.php` | Shared signed links; course path check |
| `app/Http/Controllers/Api/SubmissionController.php` | File submission, access check, download, safeguards |
| `app/Http/Controllers/Api/AssignmentController.php` | File links and `grade_outdated` |
| `app/Http/Controllers/Api/StudentAssignmentController.php` | `my_submission` |
| `app/Http/Controllers/Api/UserController.php` | Deactivation and reactivation rules |
| `app/Http/Middleware/EnsureActiveEnrollment.php` | Block restricted accounts of every role |
| `app/Models/SubmissionFile.php` | **New** |
| `app/Models/Submission.php` | Files relationship |
| `app/Support/{DownloadLinks,LessonFiles,Submissions}.php` | **New** |
| `app/Support/ResourceFiles.php` | Path and course checks; longer list of shared references |
| `routes/api.php`, `routes/console.php` | New routes; command extended |
| `database/migrations-proposed/…restrict_historical_record_deletes.php` | **New,** not applied |
| `tests/Feature/{LessonFileAccess,SubmissionFile,AccountStatus,ProposedRetentionMigration}Test.php` | **New** |
| `tests/Feature/{UploadValidation,ResourceFileAccess}Test.php` | Updated |

**Database changes:** none applied. See section 3.

## 12. Tests

Each file was run on its own against in-memory SQLite, with fake storage disks and a fake payment gateway.

| Test file | Tests | Assertions | Covers |
|---|---|---|---|
| `LessonFileAccessTest` (new) | 14 | 91 | Private uploads, lesson file access, command safety |
| `SubmissionFileTest` (new) | 11 | 103 | Upload, ownership, instructor limits, grading and resubmission |
| `AccountStatusTest` (new) | 4 | 26 | Deactivation, reactivation, payment fulfilment |
| `ProposedRetentionMigrationTest` (new) | 8 | 50 | Delete protection, rollback, preflight |
| `ResourceFileAccessTest` | 23 | 96 | |
| `UploadValidationTest` | 5 | 29 | |
| `UserDeletionTest` | 15 | 92 | |
| `PaymentVerificationTest` | 14 | 67 | |
| `PaymentInitiationAuthTest` | 10 | 30 | |
| `InstructorOwnershipTest` | 9 | 39 | |
| `LessonContentAccessTest` | 8 | 86 | |
| `AdminPrivilegeTest` | 7 | 33 | |
| `ManualRestrictionTest` | 5 | 24 | |
| `CourseDeletionTest` | 5 | 28 | |
| `SessionsApiTest` | 5 | 13 | |
| `AssignmentDeletionTest` | 4 | 28 | |
| `AuthRoleMismatchTest` | 3 | 10 | |
| `AuthTest`, `PaymentBalanceTest`, `BalancePaymentInitiationTest`, `PaymentInitiationIdempotencyTest`, both `ExampleTest` | 6 | 34 | |

**Total: 23 files, 156 tests, 879 assertions, all passing.** Files affected by the last edits were rerun after them. Changed PHP files pass the syntax check.

Unlike Phase 2.1, most tests were written after the code, so there is no failing-before result for them. Two defects were caught and fixed: a 500 instead of 503 when graded work could not be preserved, and the path respelling in section 4.2.

**Not run:** the full suite in one process, frontend tests, browser tests, builds, static analysis, security scans, dependency audit, benchmarks.

**Not verified:** MySQL or PostgreSQL; row locking under concurrent requests (SQLite ignores it); browser behaviour of signed links; large uploads through the production web server; the command on real files; production configuration.

## 13. Decisions awaiting approval

| ID | Decision | Who | Recommendation |
|---|---|---|---|
| D1 | Rule for resubmission after grading | Member 5, team | Option A now, C later if needed |
| D2 | Apply the retention migration | Member 7 | Approve after a run on a copy of production data |
| D3 | `course_id` on announcements and messages | Member 7 | Messages: set null. Announcements: restrict if they are records, and then update the course deletion check; otherwise leave |
| D4 | Archive instead of delete for courses and assignments | Member 7 | Add archive columns in a later phase |
| D5 | Make every upload private by default | Members 3 and 6 | Yes, once the frontend states each upload's purpose |
| D6 | Authors keep their own files after losing course access | Members 3 and 5 | Keep (current behaviour) |
| D7 | Signed link sharing and 10-minute lifetime | Member 3 | Accept for now |
| D8 | Block overdue and restricted students from submitting (implemented) | Member 5 | Confirm |

## 14. Remaining risks

| Risk | Priority |
|---|---|
| Older files stay public until the command is run | High |
| Direct database deletes still cascade until D2 | High |
| Students can still replace graded work (D1) | High |
| File submission unusable on the live screen until the frontend changes | High |
| Images uploaded without a course are public, including any used in lessons | Medium |
| Assignment attachments, descriptions and recording links are not protected | Medium |
| No per-student storage limit and no malware scanning of uploads | Medium |
| Download rate limit may block legitimate use (section 2) | Medium |
| SEC-12: assignment pages and the course dashboard still ignore balance restrictions. Submitting is now checked | Medium |
| SEC-22 and the shared `suspended` status (section 8) | Medium |
| Deleting a course with no protected records still removes its announcements, messages and resources | Low |
| Unused files accumulate | Low |
| Older uploads are not tied to a course | Low |
| `enrollments.payment_status` check constraint missing on SQLite | Low |

The other risks in section 8 of the Phase 2 report (SEC-09, 14, 15, 16, 19, 23 and TD-02) are unchanged.

## 15. Team coordination

None of these actions has been confirmed as done.

| Who | Action |
|---|---|
| Member 3 (Quality & Debt) | Review file access rules, signed links and deactivation; D5 to D7 |
| Member 4 (Testing) | Review the test coverage; browser tests for submission and lesson files |
| Member 6 (Frontend) | Section 9; D5 |
| Member 7 (Database) | Review the migration; D2 to D4; version tables if option C is chosen |
| Member 8 (Documentation) | API documentation from section 9; deployment steps; the command |
| Member 9 (Testing) | Regression baseline, including the production database engine |

No Phase 3 features, instalment plans or unrelated features were started.
