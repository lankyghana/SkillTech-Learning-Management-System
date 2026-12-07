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
| Student portal | `portal.student` | Yes | No | No |
| Instructor portal | `portal.instructor` | No | Yes | No |
| Admin portal | `portal.admin` | No | No | Yes |
| Own enrollment status/list | `enrollment.read.self` | Yes | No | No |
| Own payments and balance | `financial.read.self` | Yes | No | No |
| Own assignment list/detail | `assignment.read.self` | Yes | No | No |
| Own submission detail and grade | `submission.read.self` | Yes | No | No |
| Submit own work | `submission.create.self` | Yes | No | No |
| Own course content and certificates metadata | `course.content.read`, `certificate.read.self` | Yes | No | No |
| Course resource list | `course.resources.read` | Yes (enrolled) | Yes (own courses only) | Yes |
| Course/assignment teaching operations | `teaching.manage` | No | Yes (assigned courses only) | Yes |
| All administrative endpoints | `admin.manage` | No | No | Yes |

Permissions are cumulative by role: an admin may perform teaching operations at the API level, but the instructor portal is restricted to the instructor role by both middleware and frontend guards. Instructor access to courses, assignments and submissions is additionally narrowed to the courses they are currently assigned to by `CoursePolicy`, `AssignmentPolicy`, `SubmissionPolicy` and owner-scoped queries. Student enrollment ownership is enforced by `EnrollmentPolicy` and owner-scoped queries. Students never receive `teaching.manage` or `admin.manage`.

Within a course they teach, instructors change the teaching content only (#67): title, short description, description and thumbnail, plus the course's learning materials. Price, currency, start and end dates, duration, status and publication are administrator-only (`App\Support\CourseFields`); an instructor request that includes any of them is refused with `403 ADMIN_ONLY_FIELDS` and nothing is saved.

- **Instructor scope (#37).** An instructor may work on a course only while they hold a current assignment to it in `course_instructors`: from its `starts_on` day up to and including its `ends_on` day (open-ended when empty). `App\Support\InstructorScope` is the single check every instructor permission uses; `courses.instructor_id` only records who created the course. Administrators assign, re-date and end assignments (`/api/admin/courses/{courseId}/instructors`, `/api/admin/course-instructors/{id}`), so access changes immediately. Assignments are ended, never deleted, and each change is audited (`course_instructor.assigned`, `.updated`, `.ended`). An instructor who creates a course is given a current lead assignment to it.
- **Instructor course listing (#66) and dashboard (#65).** `GET /api/instructor/courses`, `GET /api/instructor/courses/{id}` and `GET /api/instructor/dashboard` (`portal.instructor`) return only the courses `InstructorScope` resolves (the dashboard's counts, sessions, deadlines and grading queue too); any other course is refused with 403. Every instructor endpoint checks the same resolver: course updates and uploads (`CoursePolicy::teach`), assignments, submissions and grading (`AssignmentPolicy`, `SubmissionPolicy`), course resources and files (`CourseAccess`), and the assignment listing (`InstructorScope::courseIds`).
- An assignment can be edited or deleted by an admin or by an instructor currently assigned to its course, whoever created it. An assignment without a course belongs to the instructor who created it.
- Only admins delete courses. An instructor archives their own course instead.

## Enforcement

- Every protected API endpoint requires `auth:sanctum` plus at least one named `permission:` middleware from the matrix. The exact route-to-permission mapping is in `config/rbac.php` under `route_permissions`.
- Resource ownership is enforced server-side by policies and owner-scoped queries. Client-side guards are navigation only and are never the sole authorization control.
- Role or policy denial returns HTTP 403 `{"code":"FORBIDDEN","message":"Forbidden."}`. This includes an instructor who requests another instructor's course, assignment or submission.
- A missing resource, or another student's record requested by a student, returns HTTP 404 `{"code":"NOT_FOUND","message":"Resource not found."}` so one student cannot probe another student's data.
- Student content restrictions are decided once by `EnrollmentAccessService`, reached through the `enrollment.content.access` middleware for course and session routes. Course start, outstanding balance, manual locks and installment eligibility are enforced server-side and returned as distinct API errors (`COURSE_NOT_STARTED`, `OUTSTANDING_BALANCE`, `ACCESS_RESTRICTED`, `INSTALLMENT_RESTRICTED`). A manual lock returns `ACCESS_RESTRICTED`; once a balance is also overdue the answer is `OUTSTANDING_BALANCE` with `manually_restricted: true`. Payment information, notices and payment initiation remain reachable while learning access is restricted.
- A restricted account is refused with `ACCOUNT_RESTRICTED`.
- A refused non-admin request to the user-management endpoints is recorded in the security audit log.
- Public routes are enumerated in `config/rbac.php` under `public_routes`: registration/login, password reset request and completion, administrator invitation acceptance, admin-existence check, published course catalog, public platform settings, and the capability-token payment onboarding/webhook flow. Capability tokens (enrollment intent IDs, single-use verify tokens, webhook signatures) are not roles and never grant a role permission.
- Private file downloads are listed under `signed_routes`. They have no login middleware; each controller requires a bearer token or a signed link, checks the user's entitlement on every request, and is rate limited.
- Instructors cannot read payment or balance endpoints; those require `financial.read.self` (student-owned records) or `admin.manage` (platform payment list).

## Tests and maintenance

- `RbacMatrixTest` checks that every API route is explicitly public, a signed download route, or has authentication and the exact permissions declared in `config/rbac.php`, that all permissions are documented above, and that instructors hold no financial or administrative permission.
- `RoleAccessTest` exercises allowed and denied calls for the main protected resource families: student portal/enrollments, financial records, submissions and grades, teaching resources, certificates, and administrative operations. Negative cases assert the consistent 403/404 response bodies.
- `RoleRefusalTest` calls every route in `route_permissions` signed out, and as each role that lacks its permission, and expects 401 or 403. It also checks that a student cannot read an assignment from another course.
- When adding an API route, add it to `route_permissions` (or `public_routes` / `signed_routes`) and add its permission code to the matrix above and to `config('rbac.permissions')` if it is new.
