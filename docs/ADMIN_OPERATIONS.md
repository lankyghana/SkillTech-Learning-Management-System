# Administrator screens added for issue #185

Backend features that had no screen, and the decisions made about the ones that should not have one. Nothing here adds an API route; every action below already wrote its audit entry (see [AUDIT.md](./AUDIT.md)).

| Action | Where | Route | Audit event |
| --- | --- | --- | --- |
| Delete a notice | Notices | `DELETE /api/admin/notices/{id}` | `notice.deleted` |
| Issue a certificate | Certificates, **Issue certificate** | `POST /api/admin/certificates/issue` | `certificate.issued` (first time only) |
| Send a notification to one account | A user's page, **Send notification** | `POST /api/admin/notifications` | `notification.sent` |
| Change platform settings | Settings | `GET` and `PUT /api/admin/settings` | `settings.updated` |
| Delete an enrolment made by mistake | An enrolment's page, **Delete** | `DELETE /api/enrollments/{enrollment}` | `enrollment.deleted` |

Payment history and the installment schedule for a student (`GET /api/student/payments`, `GET /api/student/enrollments/{enrollment}/installments`) were already on the student's Payments page ([STUDENT_FEES.md](./STUDENT_FEES.md)). The paused-access page now links to it, so a student whose course is paused can reach their history and schedule from there. An administrator reads a student's payments from the Payments button on the user's page ([ADMIN_PAYMENTS.md](./ADMIN_PAYMENTS.md)). Editing and deleting assignments is in [INSTRUCTOR_PORTAL.md](./INSTRUCTOR_PORTAL.md); deleting a notice is in [NOTICES.md](./NOTICES.md).

## Certificates

**Issue certificate** asks for a student and a course. The server issues one only to a student with a paid enrolment in the course (`422`, "Student is not enrolled (paid) for this course."), and the dialog shows that message. Issuing one that already exists changes nothing and writes no audit entry; the page says the student already had it instead of saying it was issued.

There is no certificate template feature on the server (the PDF is a fixed view), so the **New template** button was removed rather than left doing nothing.

## Notifications to one account

The title is required. The message and a link are optional; a link must be a path inside the application, such as `/dashboard/payments`, and the server rejects anything else. The notification reaches the account's bell at once and cannot be unsent, which the dialog says. Something that must stay on a student's account is a notice, not a notification. An administrator is not offered the button on their own account.

## Platform settings

`PUT /api/admin/settings` accepts an allow-list, and the screen shows exactly that list: platform name, support email, support phone and the default installment grace days. It never carries a payment credential, the currency or the enrolment fee. Those stay on the payment gateway page, and the Settings screen only shows where they stand (with a link). Only fields that changed are sent, and an emptied field is sent as `null`, which clears it.

Only the grace days setting has an effect today: a new installment plan that does not set its own grace period takes it. The platform name and the support email and phone are stored and audited, but nothing in the application shows them yet, and the screen says so.

## Deleting an enrolment

Decision: administrators can delete an enrolment, but only one that was made by mistake. The server refuses (`409 ENROLLMENT_HAS_RECORDS`) as soon as the enrolment has a payment of any status, money recorded, submitted work, a certificate, an installment schedule, or any activation, completion or withdrawal history, and tells the administrator to withdraw it instead. Withdrawing is how every real enrolment ends, because it keeps the history. The page offers **Delete** only for a pending enrolment that shows none of those records, and the server checks again.

## Routes removed

- `GET /api/courses/featured` queried `courses.is_featured`, a column no migration creates, so every call failed. Nothing called it, and the catalogue chooses its own highlighted course. It was removed. Showing real featured courses would need a migration for the column and an administrator control to set it; both can be added later if wanted.
- `GET /api/payments` returned up to 500 unpaginated payments with bare ids. Nothing used it: the admin Payments screen uses `GET /api/admin/payments` (paginated, searchable, with names and totals). It was removed and the tests that used it now use the admin list.
