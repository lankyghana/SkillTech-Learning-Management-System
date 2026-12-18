# Administrative endpoint security inventory

Issue: [#41 — Enforce permission controls on all administrative operations](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/41)

This is the complete current inventory of API routes whose `route_permissions` entry contains `admin.manage`. Each route below is registered inside `auth:sanctum` and `permission:admin.manage` middleware. Object-level policies and request validation still apply after this role gate where needed.

`RbacMatrixTest::test_every_administrative_route_is_in_the_security_inventory` checks that every `admin.manage` route in `backend/config/rbac.php` appears below. `RbacMatrixTest::test_every_api_route_matches_the_matrix` checks that route registration, authentication middleware and permission middleware exactly match that matrix. Adding an admin endpoint therefore requires updating the matrix and this inventory.

## Endpoint inventory

Every listed endpoint uses the named permission **`admin.manage`**.

### Roles, notifications and certificates

- `GET api/admin/roles`
- `POST api/admin/notifications`
- `GET api/admin/certificates`
- `POST api/admin/certificates/issue`
- `GET api/admin/certificates/{id}/pdf`

### User management and account administration

- `GET api/admin/users`
- `GET api/admin/users/{id}`
- `GET api/users`
- `POST api/users`
- `GET api/users/{id}`
- `PUT api/users/{id}`
- `PUT api/users/{id}/role`
- `POST api/users/bulk-role`
- `GET api/users/{id}/enrollments`
- `DELETE api/users/{id}`
- `POST api/users/{id}/deactivate`
- `POST api/users/{id}/reactivate`
- `DELETE api/users/{id}/admin-invitation`

### Courses and instructor assignments

- `DELETE api/courses/{id}`
- `GET api/admin/courses`
- `GET api/admin/courses/{id}`
- `POST api/admin/courses/{id}/curriculum`
- `GET api/admin/instructors`
- `GET api/admin/courses/{courseId}/instructors`
- `POST api/admin/courses/{courseId}/instructors`
- `PUT api/admin/course-instructors/{id}`
- `POST api/admin/course-instructors/{id}/end`

### Enrolments and installment plans

- `GET api/enrollments`
- `POST api/enrollments`
- `GET api/enrollments/{enrollment}`
- `PUT api/enrollments/{enrollment}`
- `DELETE api/enrollments/{enrollment}`
- `GET api/enrollments/{enrollment}/installments`
- `POST api/enrollments/{enrollment}/installments`
- `GET api/admin/installment-plans`
- `POST api/admin/installment-plans`
- `GET api/admin/installment-plans/{id}`
- `PUT api/admin/installment-plans/{id}`
- `POST api/admin/installment-plans/{id}/activate`
- `POST api/admin/installment-plans/{id}/deactivate`
- `GET api/admin/discount-codes`
- `GET api/admin/discount-codes/suggest`
- `POST api/admin/discount-codes`
- `GET api/admin/discount-codes/{id}`
- `PUT api/admin/discount-codes/{id}`
- `POST api/admin/discount-codes/{id}/activate`
- `POST api/admin/discount-codes/{id}/deactivate`
- `GET api/admin/discount-codes/{id}/redemptions`

### Sessions and cohorts

- `GET api/admin/session-courses`
- `GET api/admin/sessions`
- `POST api/admin/sessions`
- `PUT api/admin/sessions/{id}`
- `GET api/admin/cohorts`
- `POST api/admin/cohorts`
- `GET api/admin/cohorts/{id}`
- `PUT api/admin/cohorts/{id}`
- `POST api/admin/cohorts/{id}/activate`
- `POST api/admin/cohorts/{id}/archive`
- `POST api/admin/cohorts/{id}/courses`
- `DELETE api/admin/cohorts/{id}/courses/{courseId}`
- `POST api/admin/cohorts/{id}/enrollments`
- `POST api/admin/cohorts/{id}/enrollments/{enrollmentId}/remove`

### Notices, restrictions and announcements

- `GET api/admin/notices`
- `POST api/admin/notices`
- `GET api/admin/notices/{id}`
- `PUT api/admin/notices/{id}`
- `POST api/admin/notices/{id}/publish`
- `POST api/admin/notices/{id}/unpublish`
- `POST api/admin/notices/{id}/resolve`
- `POST api/admin/notices/{id}/archive`
- `DELETE api/admin/notices/{id}`
- `GET api/admin/restrictions`
- `POST api/admin/restrictions`
- `GET api/admin/restrictions/{id}`
- `POST api/admin/restrictions/{id}/release`
- `GET api/admin/announcements`
- `POST api/admin/announcements`
- `GET api/admin/announcements/{id}`
- `PUT api/admin/announcements/{id}`
- `POST api/admin/announcements/{id}/publish`
- `POST api/admin/announcements/{id}/unpublish`
- `POST api/admin/announcements/{id}/archive`

### Audit, payments and platform configuration

- `GET api/admin/audit-logs`
- `GET api/admin/audit-logs/events`
- `GET api/admin/audit-logs/{id}`
- `GET api/payments`
- `GET api/admin/payments`
- `GET api/admin/payments/overview`
- `GET api/admin/payments/outstanding`
- `GET api/admin/payments/overdue-installments`
- `GET api/admin/payments/reconciliation`
- `GET api/admin/payments/{id}`
- `POST api/admin/payments/{id}/review`
- `POST api/admin/payments/{id}/reverify`
- `POST api/admin/payments/{id}/refunds`
- `GET api/users/{id}/payments`
- `GET api/admin/metrics`
- `GET api/payment-gateway`
- `PUT api/payment-gateway`
- `GET api/admin/settings`
- `PUT api/admin/settings`
- `PUT api/platform-settings/currency`
- `PUT api/platform-settings/enrollment-fee`

## Public admin bootstrap routes

These two admin-named routes are intentionally outside `admin.manage`; they are not administrative management capabilities and remain in the separate `public_routes` allowlist:

- `GET api/admin/check` — `AuthController::checkAdmin` returns only whether an administrator exists. It does not disclose accounts or grant access.
- `POST api/admin-invitations/accept` — `AdminActivationController::accept` requires the one-time invitation token and a new confirmed password. `AdminInvitations::accept` hashes and validates the token, checks the invitation and inviter are still valid, consumes it once, revokes existing tokens, and records activation. It does not issue a session; the new administrator signs in separately.

`RbacMatrixTest::test_public_admin_bootstrap_routes_are_documented_as_narrow_exceptions` keeps these public boundaries explicit. `RbacMatrixTest::test_every_api_route_matches_the_matrix` separately verifies that they have no `auth:sanctum` or permission middleware.

## Denial and audit evidence

- `RoleRefusalTest` sends signed-out requests to every protected route, then sends each account role to every route whose permission it lacks. Students and instructors receive the standard 403 response on all `admin.manage` routes.
- `AdminRefusalLogTest` sends both student and instructor accounts to every `admin.manage` route and checks that each refusal adds exactly one `admin.access_refused` entry naming the actor, role, route and reason.
- The same audit test covers restricted and incomplete accounts, administrator-only course fields, signed-out refusal rate limiting, safe omission of request bodies and credentials, and the behavior when audit storage is unavailable.
- `docs/RBAC.md` documents the 401/403 behavior and what refusal fields are recorded. Request bodies, query strings and credentials are not included in refusal entries.

These tests verify the full route inventory, not only a sample of endpoint families. Execute them with the broader #84 role-restriction test pass before release sign-off.
