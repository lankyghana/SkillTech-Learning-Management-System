# Phase 2.1: Data Integrity and Access Control

**Project:** SkillTech Cohort Enrollment & Learning Management Platform
**Prepared for:** Member 5 (Modernization Lead 1) and the development team
**Date:** 2026-11-28
**Base:** branch `main`, commit `d7ac41c`, on top of the uncommitted Phase 2 changes. Nothing is committed or pushed.
**Builds on:** [PHASE_2_CRITICAL_FIXES.md](PHASE_2_CRITICAL_FIXES.md), section 8. IDs such as SEC-07 come from the Phase 1 assessment.

## 1. Status

Each problem below was reproduced by new tests before it was fixed. **Do not deploy before completing section 2.**

| # | Task | Status | Still outstanding |
|---|---|---|---|
| 1 | User deletion destroys records | **Fixed in the API** | Database cascades remain; no deactivate button in the UI |
| 2 | Assignment deletion destroys student work | **Fixed in the API** | Database cascades remain; no archive option; resubmission still overwrites work (R-1) |
| 3 | Resource files are public | **Fixed in code. Existing files stay public until the move command is run** (2.3) | Other uploaded files are still public (section 9) |
| Extra | Unsafe files could be uploaded to the public disk | **Fixed** | Production upload folder needs a check (2.2) |

No migration, schema change, dependency, environment variable or frontend file was changed.

## 2. Before deployment

Run these from the `backend` folder on the target server. Take a backup of the database and of `storage/app` first.

### 2.1 Accounts that will no longer be able to sign in (Member 5 to review)

Login now refuses any account whose status is not empty, `pending` or `active`. List them first:

```sql
SELECT id, role, status FROM users
WHERE status NOT IN ('', 'pending', 'active');
```

### 2.2 Check the public upload folder (Member 3)

Before this change, an HTML file could be uploaded as a course thumbnail and would then be served from the application's own domain. List anything with an unexpected type:

```bash
find storage/app/public -type f ! -name .gitignore ! \( -iname '*.png' -o -iname '*.jpg' -o -iname '*.jpeg' -o -iname '*.webp' -o -iname '*.gif' -o -iname '*.pdf' -o -iname '*.doc' -o -iname '*.docx' -o -iname '*.ppt' -o -iname '*.pptx' -o -iname '*.xls' -o -iname '*.xlsx' -o -iname '*.zip' -o -iname '*.mp4' \)
```

Treat any `.html`, `.htm`, `.svg`, `.xml`, `.js`, `.php` or extensionless file as suspicious and investigate it before removing it. The production folder has not been checked.

### 2.3 Move resource files off the public disk

```bash
php artisan resources:secure-files           # dry run: lists what would move, changes nothing
php artisan resources:secure-files --apply   # moves the files
```

- Moves only files referenced by rows in `resources`, from `storage/app/public` to `storage/app/private`. No database row is changed.
- A public file is removed only after an identical private copy exists. A different private file with the same name is never overwritten.
- A file that is also used as a thumbnail, avatar or inside course or assignment text is **skipped**, because moving it would break that page. The command then exits with code 1. Resolve each case by hand.
- Run it as the same system user as the web application, or the application may be unable to read the moved files.
- **Run it again after any new resource is added** (see section 9).

Until it has run, the old `/storage/...` address of each resource file still works for anyone who has it. Downloads through the new endpoint work both before and after.

### 2.4 After deploying the code

Refresh cached routes and configuration if the server caches them (`php artisan route:cache`, `php artisan config:cache`, or the matching `:clear` commands). There is a new route.

## 3. Task 1: Records and user deletion

**Root cause.** `UserController::destroy` deleted the row directly. Foreign keys then cascaded to enrollments, payments, certificates, submissions (and their grades and files), grades given, assignments created (and every submission to them), announcements and messages. Deleting an instructor who owned a course failed with an unhandled HTTP 500, because that one key restricts.

**Fix.**

- Deletion is refused with HTTP 409 when any of these exist: enrollments, payments (any status), certificates, submissions, grades given, assignments created, courses taught, announcements, messages sent or received.
- The response explains why, includes counts, and suggests deactivation. The existing user management screen already shows this message.
- The check and delete run in one transaction with the user row locked.
- Users with none of these records can still be deleted, including unfinished registrations (`enrollment_intents` is not treated as a protected record). Their access tokens are now removed too.
- Self-deletion is still refused.

**Deactivation (new).** Refusing deletion would otherwise leave administrators with no way to remove someone's access.

- `deactivate` sets `users.status` to `suspended` and revokes all of the user's tokens. No record is touched, so financial and academic history stays visible to administrators.
- Login refuses restricted accounts for every role, and only after the password is verified.
- `reactivate` restores `active`, or `pending` for a student who never completed a paid enrollment, so reactivation cannot skip payment.
- Administrators cannot deactivate themselves or a protected administrator.
- A deactivated instructor's courses and assignments remain in place.

## 4. Task 2: Assignment deletion

**Root cause.** `AssignmentController::destroy` deleted the row; the cascade removed submissions, grades, feedback and submission file records.

**Fix.**

- Deletion is refused with HTTP 409 when the assignment has any submission, graded or not. This applies to administrators as well.
- The response reports the number of submissions, grades and files.
- The check and delete run in one transaction with the assignment row locked.
- The permission rule from Phase 2 is unchanged and is checked first, so unauthorized users learn nothing about the records.
- Assignments without submissions are deleted as before.

**Archiving** was considered and not implemented: `assignments` has no column for it, and hiding assignments from students needs a migration and query changes (Member 7).

## 5. Task 3: Resource files

**Root cause.** The resource listing returned a direct `/storage/...` address on the public disk. The web server serves those files without asking the application, so payment, enrollment and restriction rules never applied.

**Fix.**

- For a stored file, `file_url` is now a link to `GET /api/resources/{id}/download`, signed for one user and valid for **10 minutes**. The existing Resources page uses a plain link, so it should keep working without a rebuild (not tested in a browser).
- The endpoint also accepts a normal bearer token.
- Entitlement is checked **at the time of download**, so a restriction applied after a link was issued takes effect at once.
- Allowed: administrators, the course's instructor, and students who are enrolled, active, past the start date, not overdue and not manually restricted. A balance that is not yet due does not block.
- Deactivated staff are refused as well.
- Files are looked for on the private disk first, then the public disk (until moved).
- PDF, common images and MP4 open in the browser. Everything else downloads as a file. The content type is taken from a fixed list and `nosniff` is set. Responses are marked private and not to be stored.
- Paths containing `..` are rejected. Stored paths and file names are not exposed.
- External links are returned unchanged. A URL pointing at the application's own `/storage/` area is treated as a stored file.
- Course thumbnails, banners, avatars and images in course text remain public on purpose.
- Administrators and course instructors can now call the resource listing. Before, it was limited to students.
- `HandleCors` was adjusted because it failed on file responses.

**For Member 3 to review:** a signed link works for whoever holds it until it expires (10 minutes), including after the user signs out. Links appear in browser history and server access logs. If that is not acceptable, the alternative is a token-based download in the frontend (Member 6).

## 6. Related security fix: uploads

Found while inspecting how files reach the public disk.

| Problem | Before | Now |
|---|---|---|
| Course thumbnail (create and update) accepted **any file** | HTML was saved as `.html` on the application's domain, so an instructor could run script in another user's session (stored cross-site scripting). Sign-in tokens are kept in browser storage | Only PNG, JPEG, WebP or GIF content, up to 10 MB |
| `POST /api/uploads` kept the uploader's file extension | Image content named `page.html` or `vector.svg` was accepted | The extension must also be in the allowed list |

Script (PHP) content was also accepted as a thumbnail. On the development machine it was saved without a file extension, and no code execution was demonstrated. The server configuration in production was not tested.

**This had to be fixed before deployment**, and is fixed. The folder check in 2.2 remains.

## 7. API changes (Member 6)

| Endpoint | Change |
|---|---|
| `DELETE /api/users/{id}` | May return 409 `USER_HAS_RECORDS` with `message` and `records` |
| `POST /api/users/{id}/deactivate` | **New**, admin only. 200 `{message, user}`; 400 for self or protected admin |
| `POST /api/users/{id}/reactivate` | **New**, admin only. 200 `{message, user}` |
| `POST /api/login` | 403 `ACCOUNT_RESTRICTED` for restricted accounts |
| `DELETE /api/assignments/{id}` | May return 409 `ASSIGNMENT_HAS_SUBMISSIONS` with `records` |
| `GET /api/courses/{courseId}/resources` | Same fields. `file_url` for stored files expires after 10 minutes. Also open to admins and the course instructor |
| `GET /api/resources/{id}/download` | **New.** 401; 403 `DOWNLOAD_LINK_INVALID`, `NOT_ENROLLED`, `ACCESS_RESTRICTED`, `ENROLLMENT_INCOMPLETE`, `COURSE_NOT_STARTED` or `OUTSTANDING_BALANCE`; 404 |
| `POST /api/uploads` | 422 for a disallowed file extension |
| `POST /api/courses`, `PUT /api/courses/{id}` | 422 for a `thumbnail` file outside the allowed types or size. SVG, BMP and AVIF are now rejected |

Frontend follow-up:

1. Add deactivate and reactivate controls to user management.
2. Refetch the resource list when a link has expired. Today the user would see an error message as raw JSON in a new tab and has to reload the page.
3. Limit the thumbnail picker (currently `image/*`) to the accepted types.
4. Check that the login screen shows the restricted-account message.

## 8. Files, database and tests

### Files changed in this phase

All paths are under `backend/`. Several already carried Phase 2 changes.

| File | Change |
|---|---|
| `app/Http/Controllers/Api/UserController.php` | Deletion guard, deactivate, reactivate |
| `app/Http/Controllers/Api/AuthController.php` | Refuse restricted accounts at login |
| `app/Http/Controllers/Api/AssignmentController.php` | Deletion guard |
| `app/Http/Controllers/Api/CourseResourcesController.php` | Signed links, download endpoint, staff listing |
| `app/Http/Controllers/Api/CourseController.php` | Thumbnail validation |
| `app/Http/Controllers/Api/UploadController.php` | Extension validation |
| `app/Http/Middleware/HandleCors.php` | Support file responses |
| `app/Support/CourseAccess.php` | Restricted staff cannot access content |
| `app/Support/ResourceFiles.php` | **New.** Locating, serving and moving resource files |
| `routes/api.php` | New routes; resource listing moved out of the student-only group |
| `routes/console.php` | `resources:secure-files` command |
| `tests/Feature/{UserDeletion,AssignmentDeletion,ResourceFileAccess,UploadValidation}Test.php` | **New** |

### Database changes

None.

### Tests run

Each file was run on its own against an in-memory SQLite database, with fake storage disks.

| New test file | Failing before the fix | Final result |
|---|---|---|
| `UserDeletionTest` | 12 of 15 | 15 passed, 92 assertions |
| `AssignmentDeletionTest` | 2 of 4 | 4 passed, 28 assertions |
| `ResourceFileAccessTest` | 16 of 19 | 20 passed, 84 assertions (one test added during review) |
| `UploadValidationTest` | 3 of 5 | 5 passed, 28 assertions |

| Existing test file | Final result |
|---|---|
| `ManualRestrictionTest` | 5 passed |
| `LessonContentAccessTest` | 8 passed |
| `InstructorOwnershipTest` | 9 passed |
| `AdminPrivilegeTest` | 7 passed |
| `CourseDeletionTest` | 5 passed |
| `PaymentInitiationAuthTest` | 10 passed |
| `PaymentVerificationTest` | 14 passed |
| `AuthTest` | 1 passed |
| `AuthRoleMismatchTest` | 3 passed |
| `SessionsApiTest` | 5 passed |

**Total: 111 tests, 567 assertions, all passing.** Files that exercise the last review edits were rerun after them. Changed PHP files pass the syntax check.

### Skipped or unverified

- Not run: `PaymentBalanceTest`, `BalancePaymentInitiationTest`, `PaymentInitiationIdempotencyTest`, `ExampleTest`, the full suite, frontend tests, browser tests, builds, static analysis, security scans, dependency audit.
- Not verified: browser behaviour of download links, the cPanel web server, MySQL or PostgreSQL, row locking under concurrent requests (SQLite ignores it), and the move command on real files.

## 9. Remaining risks

| ID | Risk | Priority | Blocks deployment? |
|---|---|---|---|
| - | Direct database or console deletes still cascade (users, assignments, submissions) | High | No; restrict direct access until Member 7 changes the keys |
| - | Files uploaded through `/api/uploads` stay public until they are listed in `resources` **and** the move command is run. No screen or API creates resources | High | No, if 2.3 is run and repeated |
| - | Files linked inside lesson text, or stored in `assignments.attachment_url` or `submissions.file_url`, remain public. No current backend code writes the last two or `submission_files` | Medium | No; check production for such data |
| R-1 | A student can resubmit after grading. The earlier work is overwritten and the old grade stays attached to the new work. Regrading also overwrites earlier scores and feedback | High | Not introduced here. Team decision needed: block resubmission after grading, or keep a history |
| R-2 | Student file submission does not work: the frontend sends `file_url`, the backend ignores it, and students may not use `/api/uploads` | Medium | No (existing defect) |
| R-3 | Deleting a course that has no enrollment, payment, certificate or submission records still cascades its announcements, messages and resources | Low | No |
| SEC-06 | Partly addressed. A status changed directly in the database does not end a staff member's existing sessions | Medium | No |
| SEC-22 | `ADMIN_EMAILS` is read with `env()`. With cached configuration, protected administrators can be demoted or deactivated | Medium | Check whether production caches configuration |
| SEC-12 | Assignments, submissions and the course dashboard still ignore balance restrictions | Medium | No |

The other risks in section 8 of the Phase 2 report (payments, SEC-09, 14, 15, 16, 19, 23, TD-02) are unchanged.

## 10. Team coordination

| Who | Action |
|---|---|
| Member 3 (Quality & Debt) | Review signed download links, deactivation, upload validation; do check 2.2 |
| Member 6 (Frontend) | Section 7 |
| Member 7 (Database) | Change cascading keys to restrict: `enrollments.student_id`, `payments.student_id`, `certificates.student_id`, `submissions.user_id`, `grades.graded_by`, `assignments.created_by`, `announcements.author_id`, `messages.sender_id` and `recipient_id`, `submissions.assignment_id`, `grades.submission_id`, `submission_files.submission_id`. Decide on assignment archiving and submission history |
| Member 8 (Documentation) | New endpoints, error codes, deactivation, the move command and deployment steps |
| Members 4 and 9 (Testing) | Browser tests for resource downloads, user deletion and login; repeat on the production database engine |

No Phase 3 features were started.
