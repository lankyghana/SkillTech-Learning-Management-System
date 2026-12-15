# Role-Based Access Control (SYS-02)

This is the single authoritative permission model for SkillTech. [`backend/config/rbac.php`](../backend/config/rbac.php) is the machine-checkable source of truth: it lists the roles, the role-to-permission map, the public API routes, and the permission middleware expected on every other API route. [`backend/tests/Feature/RbacMatrixTest.php`](../backend/tests/Feature/RbacMatrixTest.php) fails if code, configuration and this document drift apart. The API documentation links to this matrix from [`API.md`](./API.md).

## Roles

| Role | Portal | Scope |
| --- | --- | --- |
| Student | `/dashboard` | Own enrollments, submissions, grades, certificates and payment records only. |
| Instructor | `/instructor` | Courses they teach, their assignments, submissions and grades. No financial records and no administrative operations. |
| Admin | `/admin` | Platform-wide management: users, courses, enrollments, payments, certificates, gateway and settings. Admin is not an instructor portal role. |

A user may access only the portal matching their `users.role`. Public registration always creates a student account. Roles come only from `users.role`: the `ADMIN_EMAILS` allowlist protects existing administrators and never grants the role. An administrator added in user management activates the account through an emailed invitation. Login never changes a role.

## Permissions matrix

| Operation / resource family | Permission | Student | Instructor | Admin |
| --- | --- | --- | --- | --- |
| Account and profile | `account.self` | Self | Self | Self |
| Own notifications (list, read, dismiss) | `notification.self` | Self | Self | Self |
| Student portal | `portal.student` | Yes | No | No |
| Instructor portal | `portal.instructor` | No | Yes | No |
| Admin portal | `portal.admin` | No | No | Yes |
| Own enrollment status/list | `enrollment.read.self` | Yes | No | No |
| Own payments and balance | `financial.read.self` | Yes | No | No |
| Notices on the own account | `notice.read.self` | Yes | No | No |
| Own assignment list/detail and released results | `assignment.read.self` | Yes | No | No |
| Own submission detail and grade | `submission.read.self` | Yes | No | No |
| Submit own work | `submission.create.self` | Yes | No | No |
| Take quizzes (own attempts only) | `quiz.take.self` | Yes (enrolled courses) | No | No |
| Own course content and certificates metadata | `course.content.read`, `certificate.read.self` | Yes | No | No |
| Course resource list | `course.resources.read` | Yes (enrolled) | Yes (own courses only) | Yes |
| Course/assignment teaching operations | `teaching.manage` | No | Yes (assigned courses only) | Yes |
| All administrative endpoints | `admin.manage` | No | No | Yes |

Permissions are cumulative by role: an admin may perform teaching operations at the API level, but the instructor portal is restricted to the instructor role by both middleware and frontend guards. Instructor access to courses, assignments and submissions is additionally narrowed to the courses they are currently assigned to by `CoursePolicy`, `AssignmentPolicy`, `SubmissionPolicy` and owner-scoped queries. Student enrollment ownership is enforced by `EnrollmentPolicy` and owner-scoped queries. Students never receive `teaching.manage` or `admin.manage`.

Within a course they teach, instructors change the teaching content only (#67): title, short description, description and thumbnail, plus the course's learning materials. Price, currency, start and end dates, duration, status and publication are administrator-only (`App\Support\CourseFields`); an instructor request that includes any of them is refused with `403 ADMIN_ONLY_FIELDS` and nothing is saved. They also build the course's modules and lessons (#68): create, edit, reorder, publish, unpublish and remove (archive) them, on assigned courses only. They author the course's quizzes (#72) the same way: draft, configure, publish, and an edit rule that protects marks once students have attempted a quiz ([QUIZ_AUTHORING.md](QUIZ_AUTHORING.md)).

- **Instructor scope (#37).** An instructor may work on a course only while they hold a current assignment to it in `course_instructors`: from its `starts_on` day up to and including its `ends_on` day (open-ended when empty). `App\Support\InstructorScope` is the single check every instructor permission uses; `courses.instructor_id` only records who created the course. Administrators assign, re-date and end assignments (`/api/admin/courses/{courseId}/instructors`, `/api/admin/course-instructors/{id}`), so access changes immediately. Assignments are ended, never deleted, and each change is audited (`course_instructor.assigned`, `.updated`, `.ended`). An instructor who creates a course is given a current lead assignment to it.
- **Instructor course listing (#66) and dashboard (#65).** `GET /api/instructor/courses`, `GET /api/instructor/courses/{id}` and `GET /api/instructor/dashboard` (`portal.instructor`) return only the courses `InstructorScope` resolves (the dashboard's counts, sessions, deadlines and grading queue too); any other course is refused with 403. Every instructor endpoint checks the same resolver: course updates and uploads (`CoursePolicy::teach`), assignments, submissions and grading (`AssignmentPolicy`, `SubmissionPolicy`), course resources and files (`CourseAccess`), and the assignment listing (`InstructorScope::courseIds`).
- An assignment can be edited or deleted by an admin or by an instructor currently assigned to its course, whoever created it. An assignment without a course belongs to the instructor who created it.
- Only admins delete courses. An instructor archives their own course instead.
- A course an instructor creates is an unpriced draft; an administrator prices and publishes it.
- Students' work is read and graded by an instructor only through a course they are currently assigned to.
- The instructor boundary is inventoried and reviewed in [`INSTRUCTOR_BOUNDARY.md`](./INSTRUCTOR_BOUNDARY.md) (#78).

## Role assignment (#31)

Roles are given to accounts at runtime, with no deployment: `PUT /api/users/{id}/role`, `POST /api/users/bulk-role`, `PUT /api/users/{id}` with a `role`, and `POST /api/users` (all `admin.manage`). What each role may do is the matrix above; what each role may **give** is `role_grants` in `config/rbac.php`, with `role_rank` (student 1, instructor 2, admin 3):

| Role | May give |
| --- | --- |
| Admin | student, instructor, admin |
| Instructor | nothing |
| Student | nothing |

- The rule is checked on every route above, inside the same transaction as the change. A role the actor may not give is refused with `403` and `code: ROLE_GRANT_NOT_ALLOWED`, nothing changes, and the attempt is recorded as `admin.change_refused` naming the actor. A role of higher rank than the actor's own is never grantable, whatever the configuration says.
- A student or instructor cannot reach these routes at all (`403`), so cannot raise their own role or anyone else's.
- Giving a role the account already has changes nothing and is not recorded.
- **Admin is given by invitation.** The account keeps its role until its owner opens the activation link and sets a new password; its earlier sessions then end. Only then is it an administrator. Accounts holding a protected address cannot be given the role through the API, and the last active administrator cannot be removed ([AUTHENTICATION.md](./AUTHENTICATION.md)).
- **Takes effect on the next request.** The role is read from the account on every request and the matrix from configuration on every request; nothing is cached, so there is nothing to invalidate. Demoting an administrator also ends their sessions.
- **Audit.** Every change writes `user.role_changed` with the actor, the account, and the role before and after. A demotion also writes `admin.demoted`, an invitation `admin.invited`, and its acceptance `admin.activated` ([AUDIT.md](./AUDIT.md)).
- **Reading roles.** `GET /api/admin/roles` returns each role with its `rank`, its `permissions`, the roles it can grant (`can_grant`) and its account counts (`users.total`, `users.active`).

**The permissions themselves are not editable at runtime.** They are in `config/rbac.php`, so a change is reviewed, checked by `RbacMatrixTest` and deployed like any other change to who can do what; assigning roles to people needs no deployment. Making the matrix editable in the admin portal would need its own table, audit and test for lockout, and is not part of this issue.

## Enforcement

- Every protected API endpoint requires `auth:sanctum` plus at least one named `permission:` middleware from the matrix. The exact route-to-permission mapping is in `config/rbac.php` under `route_permissions`.
- Resource ownership is enforced server-side by policies and owner-scoped queries. Client-side guards are navigation only and are never the sole authorization control.
- Role or policy denial returns HTTP 403 `{"code":"FORBIDDEN","message":"Forbidden."}`. This includes an instructor who requests another instructor's course, assignment or submission.
- A missing resource, or another student's record requested by a student, returns HTTP 404 `{"code":"NOT_FOUND","message":"Resource not found."}` so one student cannot probe another student's data.
- Student content restrictions are decided once by `EnrollmentAccessService`, reached through the `enrollment.content.access` middleware for course and session routes. Course start, outstanding balance, manual locks and installment eligibility are enforced server-side and returned as distinct API errors (`COURSE_NOT_STARTED`, `OUTSTANDING_BALANCE`, `ACCESS_RESTRICTED`, `INSTALLMENT_RESTRICTED`). A manual lock returns `ACCESS_RESTRICTED`; once a balance is also overdue the answer is `OUTSTANDING_BALANCE` with `manually_restricted: true`. Payment information, notices and payment initiation remain reachable while learning access is restricted.
- A restricted account is refused with `ACCOUNT_RESTRICTED`.
- Refused administrative requests are recorded in the security audit log (see below).
- Public routes are enumerated in `config/rbac.php` under `public_routes`: registration/login, password reset request and completion, email verification request and completion, administrator invitation acceptance, admin-existence check, published course catalog, public platform settings, and the capability-token payment onboarding/webhook flow. Capability tokens (enrollment intent IDs, single-use verify tokens, webhook signatures) are not roles and never grant a role permission.
- Private file downloads are listed under `signed_routes`. They have no login middleware; each controller requires a bearer token or a signed link, checks the user's entitlement on every request, and is rate limited.
- Instructors cannot read payment or balance endpoints; those require `financial.read.self` (student-owned records) or `admin.manage` (platform payment list).

## Audit of refused administrative requests (#41)

The complete current endpoint inventory and its tests are listed in [`ADMIN_ENDPOINT_SECURITY.md`](./ADMIN_ENDPOINT_SECURITY.md). The inventory is checked against `config/rbac.php` so a new administrative permission route cannot silently be omitted.

`App\Support\AdminRefusals` writes one `admin.access_refused` entry for each of these refused requests:

| `reason` | When |
| --- | --- |
| `MISSING_PERMISSION` | A signed-in user without the permission calls a route that requires `admin.manage`. |
| `ACCOUNT_RESTRICTED`, `ENROLLMENT_INCOMPLETE` | A restricted or unfinished account calls such a route. |
| `ADMIN_ONLY_FIELDS` | A non-administrator sends administrator-only course fields. |
| `UNAUTHENTICATED` | A request without a valid sign-in calls such a route. No actor is recorded. At most 10 an hour per address. |

Each entry holds the actor's id and role (when signed in), the permission, route, controller action, path, method, time, and `X-Request-ID` when the client sends a plain one (letters, digits, `.`, `_`, `-`, up to 64). Request bodies, query strings, passwords and tokens are not stored.

Not recorded: validation errors, refusals on public or non-administrative routes, resource-ownership refusals on shared teaching routes, and the business rules of individual operations (the protected-administrator rules record their own `admin.change_refused`). A failure to write the entry is logged and does not change the response.

Entries are read through the administrator audit log (`GET /api/admin/audit-logs`, `admin.manage`). No application route edits or deletes them.

### Storage growth (open operational risk)

Entries are never deleted, so refused requests add rows for as long as they continue.

- A signed-in account is held to the global API limit of 60 requests a minute, so one account can add at most 60 entries a minute (86,400 a day). It must be an account that can hold a session.
- Signed-out attempts add at most 10 entries an hour per network address. Many addresses together are not capped.

Nothing prunes or archives these entries: the audit log is append-only. Production should watch the size of `security_audit_logs` and deactivate an account that keeps being refused. Any retention rule is a separate decision.

## Tests and maintenance

- `RbacMatrixTest` checks that every API route is explicitly public, a signed download route, or has authentication and the exact permissions declared in `config/rbac.php`, that all permissions are documented above, and that instructors hold no financial or administrative permission.
- `RoleAssignmentTest` follows the role assignment criteria: each role given and taken, refusals beyond the actor's authority on every route, effect on the next request, audit entries naming the administrator, and the roles endpoint.
- `RoleAccessTest` exercises allowed and denied calls for the main protected resource families: student portal/enrollments, financial records, submissions and grades, teaching resources, certificates, and administrative operations. Negative cases assert the consistent 403/404 response bodies.
- `InstructorBoundaryTest` checks every route an instructor can pass against `instructor_boundary`: unassigned courses are refused and no response carries student financial data.
- `RoleRefusalTest` calls every route in `route_permissions` signed out, and as each role that lacks its permission, and expects 401 or 403. It also checks that a student cannot read an assignment from another course.
- When adding an API route, add it to `route_permissions` (or `public_routes` / `signed_routes`) and add its permission code to the matrix above and to `config('rbac.permissions')` if it is new. If instructors can pass it, also add it to `instructor_boundary` and to `INSTRUCTOR_BOUNDARY.md`.
