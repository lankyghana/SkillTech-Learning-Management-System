# Phase 3: Admin Backend API Contracts

Status: **work in progress, uncommitted.** Updated after each module. Verified against the SQLite test database only; nothing here has been run against MySQL or production.

Companion documents: `PHASE_3_ADMIN_BACKEND_DISCOVERY.md` (what exists and why), and, once written, `PHASE_3_ADMIN_BACKEND_IMPLEMENTATION.md` (final report).

Modules documented so far: **1 Enrolments, 2 Installment plans, 3 Payments, 4 Notices, 5 Announcements, 6 Audit log, 7 Platform settings.**

---

## 0. Conventions that apply to every endpoint

**Base URL.** `/api`. Every endpoint below sits behind `auth:sanctum` and `active.enrollment`, plus the `admin.manage` permission. A guest gets `401`; a student or instructor gets `403`. No endpoint trusts a role sent by the client.

**Money.** Amounts are integers in minor units (`amount_minor`, 100 = 1.00) wherever a new field is added. A decimal field next to it (`amount`, `total`) is for display only. Totals are never summed across currencies. The client never sends a total, paid amount, balance, status or currency; fields that would carry one are rejected with `422`.

**Identifiers.** Courses, enrolments, plans, payments: UUID strings. Users: integers. A malformed UUID in a path is a `404`.

**Pagination.** Lists return a flat paginator:

```json
{ "data": [], "current_page": 1, "per_page": 25, "total": 0, "last_page": 1, "from": null, "to": null }
```

`page` (1 to 100000), `per_page` (1 to 100, default 25), `sort` (per-endpoint allow-list) and `direction` (`asc` or `desc`). An unknown `sort` value, `direction` or filter value is a `422`, never silently ignored.

**Search.** `search` is a case-insensitive "contains" match, at most 100 characters. `%` and `_` are matched literally.

**Errors.**

| Status | Body | When |
|---|---|---|
| 401 | `{ "message": "Unauthenticated." }` | no or invalid token |
| 403 | `{ "message": ... }` | authenticated, not permitted |
| 404 | `{ "message": ... }` | record or route not found |
| 409 | `{ "message", "code", ...details }` | the request is valid but conflicts with current state |
| 422 | `{ "message", "errors": { "field": ["..."] } }` | validation, or a business rule tied to one field |
| 422 | `{ "message", "code", ...details }` | a business rule not tied to one field |

`code` is a stable machine-readable string. Codes are listed per endpoint.

**Audit.** Every write below records an audit event in the same database transaction as the change, with the acting administrator, the target, before and after values where they exist, and the reason the administrator gave. If the audit write fails, the change is rolled back.

**Reasons.** State-changing enrolment calls require `reason`, 3 to 500 characters.

---

## 1. Enrolments

Replaces the empty `apiResource('enrollments')` stub. Student-facing enrolment behaviour (`/api/student/...`, payment initiation) is unchanged apart from honouring `withdrawn`.

### Enrolment object

```json
{
  "id": "uuid",
  "student": { "id": 12, "name": "Ama Mensah", "email": "ama@example.com", "status": "active" },
  "course": { "id": "uuid", "title": "Data Analysis", "status": "published" },
  "status": "pending | active | withdrawn | completed",
  "payment_status": "pending | paid | failed",
  "enrolled_at": "ISO-8601", "activated_at": null, "withdrawn_at": null, "completed_at": null,
  "currency": "GHS",
  "total_price": 1000.0, "total_minor": 100000,
  "amount_paid": 400.0, "paid_minor": 40000,
  "balance_due": 600.0, "balance_minor": 60000,
  "payment_deadline": null,
  "access": { "withdrawn": false, "overdue": false, "manually_restricted": false }
}
```

`currency` is the course's currency (an enrolment stores none). `student` and `course` are `null` only if the relation was not loaded; every endpoint below loads them.

### `GET /api/enrollments`

Query parameters, all optional:

| Param | Values |
|---|---|
| `search` | matches student name, full name, email, and course title |
| `course_id` | UUID |
| `student_id` | integer |
| `status` | `pending`, `active`, `withdrawn`, `completed` |
| `payment_status` | `pending`, `paid`, `failed` (a part-paid enrolment is `pending` with a paid amount above zero) |
| `balance` | `outstanding` (balance above zero) or `settled` |
| `access` | `overdue` (balance outstanding, deadline passed, not withdrawn) or `restricted` (manually locked) |
| `from`, `to` | `YYYY-MM-DD`, filters `enrolled_at`, inclusive |
| `sort` | `enrolled_at` (default), `student`, `course`, `status`, `balance_due`, `amount_paid`, `total_price` |
| `direction` | `desc` (default) or `asc` |
| `page`, `per_page` | see conventions |

Response `200`: paginator of enrolment objects.

### `GET /api/enrollments/{id}`

`200` `{ "data": <enrolment object> + "payments": [ <payment object> ], "installments": [ <installment row> ] }`. `payments` are all payments for that student and course, newest first, all statuses. `installments` is the current schedule (section 2), `[]` if none was issued. `404` if unknown.

Payment object (also used by Module 3): `id`, `reference`, `student_id`, `course_id`, `student`, `course`, `amount`, `amount_minor`, `currency`, `status`, `payment_method`, `gateway`, `payment_type`, `created_at`, `verified_at`, `latest_review`. Provider responses, verification tokens and checkout URLs are never returned.

### `POST /api/enrollments`

Enrol a student. Body:

| Field | Rules |
|---|---|
| `student_id` | required, existing user |
| `course_id` | required, existing course UUID |
| `payment_deadline` | optional, date, today or later |
| `reason` | required, 3 to 500 characters |

Prohibited (`422` if present): `total_price`, `amount_paid`, `balance_due`, `payment_status`, `status`, `access_locked`.

The server sets the price from the course, counts the student's existing successful payments for that course, derives the balance, sets the status to `active`, and activates the student's account unless it is restricted. Without a `payment_deadline` the course start date is used if it is still in the future; otherwise there is no deadline. The `total_price` set here is the enrolment's **agreed price**: no endpoint changes it afterwards, and a later course price edit does not reach it (`PHASE_3_COURSE_PRICING_POLICY_DECISION.md`).

`201` `{ "data": <enrolment object> }`.

| Status | `code` | Meaning |
|---|---|---|
| 422 | `NOT_A_STUDENT` | the user is not a student |
| 422 | `ACCOUNT_RESTRICTED` | suspended, deactivated or otherwise restricted |
| 422 | `COURSE_NOT_AVAILABLE` | course is not published |
| 409 | `ALREADY_ENROLLED` | an enrolment exists; response includes `enrollment_id` |
| 409 | `ENROLLMENT_WITHDRAWN` | a withdrawn enrolment exists; reinstate it instead; includes `enrollment_id` |

### `PUT /api/enrollments/{id}`

Change an enrolment's status. Body: `status` (`active`, `withdrawn` or `completed`), `reason` (required). Amounts cannot be sent.

Allowed moves:

| From | To |
|---|---|
| `pending` | `withdrawn` |
| `active` | `withdrawn`, `completed` |
| `withdrawn` | `active` (reinstate) |
| `completed` | none |

Withdrawing records `withdrawn_at`, keeps every amount and payment as it was, and removes portal access for that course. If the student has no other current enrolment, `has_active_enrollment` becomes false and the existing portal gate then answers `403` with `next_step: "select-course"` on student routes. Reinstating keeps `withdrawn_at` as history. Account status is not changed by a withdrawal.

`200` `{ "data": <enrolment object> }`. `409 INVALID_TRANSITION` with `status` and `allowed`. `404` if unknown.

### `DELETE /api/enrollments/{id}`

Only for an enrolment that never took effect. Refused with `409 ENROLLMENT_HAS_RECORDS` and a `records` object (flags and counts) when any of these exist: `payments` (any status) for that student and course, `submissions` for the course's assignments, `certificates`, `installment_schedules`, `paid_amount` (money recorded on the enrolment), `withdrawal_history`, `activation_history` (it was ever activated: `activated_at` set or status `active`) and `completion_history` (`completed_at` set or status `completed`). An enrolment created through `POST /api/enrollments` is active from the start, so it can be withdrawn but not deleted. The answer for a protected enrolment is to withdraw it. `200` `{ "message": "Enrolment deleted." }`; `404` if unknown.

---

## 2. Installment plans

A plan is a template tied to a course. **Issuing** a plan to an enrolment copies its items into that enrolment's own schedule. After that, nothing about the plan reaches the enrolment: editing, re-pricing, retiring or replacing the plan leaves every issued schedule exactly as it was. Re-issuing replaces an enrolment's current schedule and keeps the old rows as history.

**A schedule is also issued automatically** when an enrolment is created for a course with an active plan, and **a course has at most one active plan** (#43). Full rules, including the student endpoint: [PHASE_3_INSTALLMENT_SCHEDULES.md](PHASE_3_INSTALLMENT_SCHEDULES.md).

A schedule is a reminder structure, not a ledger. It never changes an enrolment's balance and never writes a payment. What a student owes remains the enrolment's agreed total less successful payments. The paid part of each installment is calculated on every read from the enrolment's successful payments in the schedule's currency, applied to installments oldest first; payments in another currency are ignored, never converted.

### Plan object

```json
{
  "id": "uuid",
  "course": { "id": "uuid", "title": "Data Analysis", "fee_minor": 100000 },
  "name": "Three part plan",
  "currency": "GHS",
  "total_minor": 100000, "total": 1000.0,
  "installment_count": 3,
  "grace_days": 5,
  "status": "draft | active | retired",
  "version": 1,
  "reconciles": true,
  "issued_count": 0,
  "items": [ { "sequence": 1, "amount_minor": 40000, "due_on": "2026-12-31", "grace_ends_on": "2027-01-05", "description": null } ],
  "created_at": "ISO-8601", "updated_at": "ISO-8601"
}
```

`reconciles` is false when the course price or currency changed after the plan was written. `issued_count` is the number of enrolments whose current schedule came from this plan.

### Rules for items

- 2 to 24 items. `amount_minor` an integer of at least 1. `due_on` as `YYYY-MM-DD`, strictly increasing.
- The sum of `amount_minor` must equal the course price in minor units exactly. Otherwise `422` on `items`.
- A free course cannot have a plan (`422` on `course_id`).
- The plan's currency is the course's currency; `total_minor` is the sum of the items. Both are set by the server and rejected if sent.
- `grace_days`: 0 to 90. If omitted on create, the platform setting `default_installment_grace_days` is used.

### `GET /api/admin/installment-plans`

Filters: `course_id`, `status` (`draft`, `active`, `retired`), `search` (plan name). Sort: `created_at` (default), `name`, `status`, `total_minor`; anything else is a `422`. Paginated.

### `POST /api/admin/installment-plans`

Body: `course_id`, `name` (2 to 120), `grace_days` (optional), `items` (array, as above). Prohibited: `currency`, `total_minor`, `status`. Creates a **draft**. `201` `{ "data": <plan> }`.

### `GET /api/admin/installment-plans/{id}`

`200` `{ "data": <plan> }`; `404` if unknown or not a UUID.

### `PUT /api/admin/installment-plans/{id}`

Body, all optional: `name`, `grace_days`, `items` (replaces the whole list and is checked against the course fee again). Prohibited: `course_id`, `currency`, `total_minor`, `status`. A draft stays at version 1. Changing `items` or `grace_days` on an active or retired plan raises `version` by 1. A rename alone is not a change of terms. Issued schedules are not touched. `200` `{ "data": <plan> }`.

### `POST /api/admin/installment-plans/{id}/activate`

Draft or retired to active. Refused `409 COURSE_HAS_ACTIVE_PLAN` (with `active_plan_id`) while the course has another active plan; `409 PLAN_OUT_OF_SYNC` (with `fee_minor`, `plan_total_minor`, currencies) if the plan no longer adds up to the course fee; `409 INVALID_STATE` if already active.

### `POST /api/admin/installment-plans/{id}/deactivate`

Active to retired. `409 INVALID_STATE` otherwise. Issued schedules are untouched. There is no delete endpoint: a plan that was ever issued is history.

### Installment row

```json
{ "id": "uuid", "sequence": 1, "amount_minor": 40000, "paid_minor": 40000, "outstanding_minor": 0,
  "currency": "GHS", "due_on": "2026-12-31", "grace_ends_on": "2027-01-05",
  "status": "paid | upcoming | due | overdue" }
```

`overdue` means something is unpaid and today is after `due_on` plus the grace days fixed when the schedule was issued. `due` means the due date has been reached but the grace period has not ended.

### `GET /api/enrollments/{id}/installments`

`200` `{ "data": [ <installment row> ] }` (`[]` if none). `404` if the enrolment is unknown.

### `POST /api/enrollments/{id}/installments`

Issue a plan to an enrolment. Body: `plan_id` (UUID, required), `reason` (required). `201` `{ "data": [ <installment row> ] }`, or `200` with the same body when the enrolment already has this version of the plan and nothing was written. The enrolment row and all payments are unchanged. Refusals:

| Status | `code` | Meaning |
|---|---|---|
| 409 | `ENROLLMENT_NOT_OPEN` | enrolment is withdrawn or completed |
| 409 | `PLAN_NOT_ACTIVE` | plan is draft or retired |
| 422 | `PLAN_COURSE_MISMATCH` | plan belongs to another course |
| 409 | `PLAN_OUT_OF_SYNC` | plan no longer adds up to the course fee |
| 409 | `PLAN_FEE_MISMATCH` | enrolment was priced at a different amount than the plan |

Issuing locks the plan row (shared), so it waits for a plan edit or retirement already in progress and then copies the new version or refuses. After a course price change, an enrolment at the old price cannot be given a new schedule: a plan must match the course fee and the enrolment's total. Schedules already issued are unaffected.

---

## 3. Payments

What an administrator can do to a payment is deliberately small: **read it, add a note to it, and ask the provider about it again.** There is no endpoint that marks a payment successful, changes its amount, status, reference or currency, or deletes it. The Paystack webhook and its signature check are unchanged, and the legacy `GET /api/payments` is kept as it was. What the student payment flow does with a course price is described next.

Statuses are `pending`, `successful`, `failed`. There is no refunded or reversed state in the database, so no endpoint can report one.

### Price rules in the student payment flow

`POST /api/payments/initiate` records the total the payment was started against (`payments.agreed_total_minor`, migration `2026_12_07_000005`): the enrolment's agreed total, or the course price when there is no enrolment yet. Settlement uses it to price an enrolment it creates, and never changes the total of one that exists. The field is not returned by any endpoint.

| Status | `code` | Meaning |
|---|---|---|
| 409 | `BALANCE_CHANGED` | the amount, currency, gateway or agreed total changed while the provider was being asked; nothing was recorded, try again |
| 422 | `ENROLLMENT_PRICE_UNDER_REVIEW` | the student's enrolment has a stored total of 0 although the course has a price or a balance is shown; an administrator has to look at it |

Settlement **flags** a payment for review (a `flagged` review with no reviewer and a `payment.price_review_required` audit event, `kind` in its context) when: it was started against a different total than the enrolment has; the enrolment has no recorded price (its balance and payment status are then left alone); nothing recorded the total and the course price had to be used; or an older `full` payment was settled for its own amount and that is not the course price now. The flag shows as `latest_review` on the payment. These flags are **not** a section of the reconciliation report.

Read-only console report of enrolments with a stored total of 0: `php artisan enrollments:zero-total-report [--json]`.

### Payment object

```json
{
  "id": "uuid", "reference": "…", "student_id": 12, "course_id": "uuid",
  "student": { "id": 12, "name": "Ama Mensah", "email": "ama@example.com" },
  "course": { "id": "uuid", "title": "Data Analysis" },
  "amount": 1000.0, "amount_minor": 100000, "currency": "GHS",
  "status": "pending | successful | failed",
  "payment_method": "paystack", "gateway": "paystack", "payment_type": "full",
  "created_at": "ISO-8601",
  "verified_at": null,
  "latest_review": { "decision": "flagged", "note": "…", "created_at": "ISO-8601" }
}
```

`verified_at` is set only by server-side provider verification. Payments confirmed before the field existed carry their last update time, which is **approximate**. The provider's response, the verification token and the checkout URL are never returned by any endpoint.

### `GET /api/admin/payments`

| Param | Values |
|---|---|
| `search` | reference, student name or email, course title |
| `student_id`, `course_id` | filters |
| `status` | `pending`, `successful`, `failed` (anything else is `422`) |
| `method` | payment method, for example `paystack` |
| `currency` | three letters, any case |
| `payment_type` | as stored |
| `verified` | `yes` or `no` (needs the `verified_at` migration; ignored before it) |
| `from`, `to` | `YYYY-MM-DD`, filters `created_at`, inclusive; `to` not before `from` |
| `sort` | `created_at` (default), `amount`, `status`, `student`, `course`, `verified_at` |
| `direction`, `page`, `per_page` | see conventions |

Response: the paginator plus `totals`, computed over the **whole filtered set**, not just the page, one entry per currency:

```json
"totals": [ { "currency": "GHS", "successful_count": 2, "successful_minor": 35000,
              "pending_count": 1, "pending_minor": 7000, "failed_count": 1, "failed_minor": 3000 } ]
```

Amounts of different currencies are never added together. Pending and failed amounts are reported beside successful ones, never inside them.

### `GET /api/users/{id}/payments`

One student's history. Same filters, sort, pagination and `totals` as above; the student comes from the path and a `student_id` query value cannot widen it. `404` for an unknown or non-numeric id.

### `GET /api/admin/payments/{id}`

`200` `{ "data": <payment> + "reviews": [ {id, decision, note, reviewer{id,name}, created_at} ], "enrollment": <enrolment object> | null }`. `enrollment` is the student's enrolment in that course, so the screen can show what the payment did to the balance. `404` if unknown or not a UUID.

### `GET /api/admin/payments/outstanding`

What is still owed on enrolments that are not withdrawn, by currency. Optional `course_id`. Per-enrolment detail is already available from `GET /api/enrollments?balance=outstanding` (and `&access=overdue`); this endpoint adds the totals.

```json
{ "data": [ { "currency": "GHS", "enrolments": 2, "outstanding_minor": 125000,
              "overdue_enrolments": 1, "overdue_minor": 25000 } ] }
```

`overdue` here means the enrolment's own `payment_deadline` has passed. It is separate from installment overdue below.

### `GET /api/admin/payments/overdue-installments`

Installments that are unpaid and past due date plus grace, from the schedules currently in force, on enrolments that are not withdrawn. Filters: `course_id`, `student_id`, `search`; `page`, `per_page`. Sorted by due date, oldest first.

```json
{ "data": [ { "id": "uuid", "enrollment_id": "uuid", "sequence": 2, "amount_minor": 30000, "paid_minor": 5000,
              "outstanding_minor": 25000, "currency": "GHS", "due_on": "2026-11-11", "grace_ends_on": "2026-11-16",
              "status": "overdue", "days_overdue": 15,
              "student": { "id": 12, "name": "…", "email": "…" }, "course": { "id": "uuid", "title": "…" } } ],
  "totals": [ { "currency": "GHS", "installments": 1, "overdue_minor": 25000 } ],
  "truncated": false, "total": 1, "current_page": 1, "per_page": 25, "last_page": 1, "from": 1, "to": 1 }
```

The report examines at most 2000 enrolments per request; `truncated: true` says there were more, and a filter should be used. Paying is applied to installments oldest first, in the schedule's currency only.

### `GET /api/admin/payments/reconciliation`

Read-only list of places where records disagree. Nothing is corrected. Optional `stale_hours` (1 to 720, default 24). Each section gives its full `total` and at most 100 items.

| Section | Meaning |
|---|---|
| `enrolment_amount_mismatches` | an enrolment's recorded paid amount differs from its successful payments; items carry `recorded_paid_minor`, `payments_total_minor`, `mixed_currencies` |
| `successful_without_enrolment` | successful payment with no enrolment for that student and course |
| `stale_pending` | still pending after `stale_hours` |
| `successful_unverified` | successful but `verified_at` empty (present only once the `verified_at` migration has run; `verified_at_available` says which) |
| `received_on_withdrawn_enrolment` | payments that settled after the student's enrolment was withdrawn. Settlement records them, flags them (a `flagged` review with no reviewer, and a `payment.received_on_withdrawn_enrollment` audit event) and leaves the enrolment withdrawn; a later administrator review does not remove a payment from this list. Present once the `payment_reviews` migration has run |

An enrolment's recorded paid amount counts only successful payments in the course's currency, so a payment in another currency shows up in `enrolment_amount_mismatches` (as `payments_total_minor` greater than `recorded_paid_minor`) instead of paying the enrolment.

### `POST /api/admin/payments/{id}/review`

Body: `decision` (`reviewed` or `flagged`), `note` (required for `flagged`, 3 to 1000 characters). `status`, `amount`, `amount_minor`, `currency`, `reference` and `verified_at` are prohibited. Adds an append-only note and an audit event (`payment.reviewed` or `payment.flagged`); **the payment row is not touched.** Reviews cannot be edited or deleted. `201` `{ "data": { id, payment_id, decision, note, created_at } }`.

### `POST /api/admin/payments/{id}/reverify`

For a payment that is **pending or failed**: asks the provider again and applies the answer with the same code the webhook and the browser callback use (amount and currency are checked, rows are locked, a confirmed payment is never downgraded, the enrolment is updated once). Body: `reason` (required). `status`, `outcome`, `amount`, `amount_minor` and `verified` are prohibited: the provider decides, never the request. Rate limited by `throttle:payments`.

`200` `{ "data": <payment>, "outcome": "successful | pending | failed | amount_mismatch | currency_mismatch", "message": "…" }`. `pending` means the provider has not completed it and nothing changed.

| Status | `code` | Meaning |
|---|---|---|
| 409 | `ALREADY_SUCCESSFUL` | a confirmed payment is never re-run or changed |
| 422 | `NO_REFERENCE` | the payment has no provider reference |
| 502 | `GATEWAY_UNAVAILABLE` | provider could not be reached; nothing changed |
| 501 | `GATEWAY_NOT_AVAILABLE` | gateway unsupported or not configured |
| 404 | | unknown payment |

Two audit events are written: `payment.reverify_requested` before the provider is asked (so an attempt is on record even if the provider is down), and `payment.reverified` with the outcome and the status before and after.

---

## 4. Notices

A notice is a message from the administration to **one student, the students of one course, or all students**. It is separate from an announcement (section 5), which addresses a role or the whole platform. The text is **plain text**: clients must show it as text and never as markup.

**This phase manages notices. It does not deliver them.** No student-facing endpoint reads notices yet, and a test pins that a published notice does not appear in the existing student dashboard. Showing notices to students is a separate piece of work (see the unresolved dependencies).

### Notice object

```json
{
  "id": "uuid", "title": "Class moved", "body": "…",
  "category": "informational | academic | payment | account",
  "audience": "student | course | all_students",
  "student": { "id": 12, "name": "…", "email": "…" },
  "course": { "id": "uuid", "title": "…" },
  "status": "draft | published | unpublished | archived",
  "phase": "draft | scheduled | live | expired | unpublished | archived",
  "publish_at": null, "expires_at": null, "published_at": null, "unpublished_at": null,
  "protected": false,
  "created_by": { "id": 1, "name": "…" }, "created_at": "ISO-8601", "updated_at": "ISO-8601"
}
```

`status` is what an administrator decided. `phase` is what recipients would experience now: a published notice is `scheduled` before `publish_at`, `live` after, and `expired` after `expires_at`. `student` is set only for the `student` audience, `course` only for the `course` audience. `protected` is true when the notice can never be deleted.

### Endpoints

| Method and path | Purpose |
|---|---|
| `GET /api/admin/notices` | list |
| `POST /api/admin/notices` | create a draft |
| `GET /api/admin/notices/{id}` | detail |
| `PUT /api/admin/notices/{id}` | edit (rules below) |
| `POST /api/admin/notices/{id}/publish` | draft or unpublished to published |
| `POST /api/admin/notices/{id}/unpublish` | published to unpublished |
| `POST /api/admin/notices/{id}/archive` | any state except archived, to archived |
| `DELETE /api/admin/notices/{id}` | only when not protected |

**List filters:** `search` (title and body), `status`, `phase`, `audience`, `category`, `course_id`, `student_id`; `sort` one of `created_at` (default), `publish_at`, `expires_at`, `title`, `status`; `direction`, `page`, `per_page`. Unknown values are `422`.

**Create and edit body:** `title` (2 to 191), `body` (1 to 5000), `category` (optional, default `informational`), `audience`, `user_id` (required for `student`, must be a student), `course_id` (required for `course`, must exist), `publish_at`, `expires_at` (optional dates). A target that does not belong to the audience is dropped. `expires_at` must be in the future and after `publish_at`. Prohibited: `status`, `published_at`, `unpublished_at`, `created_by`; the lifecycle changes only through the endpoints above. `201` on create.

**Publish, unpublish, archive:** optional body `{ "reason": "…" }` (3 to 500 characters, recorded in the audit log). Publishing with no `publish_at` means now; a future `publish_at` is kept and the notice is `scheduled`. Publishing sets `published_at` once and keeps the first date. A `scheduled` notice has not been seen by anyone, so it stays fully editable and deletable until its `publish_at` passes; unpublishing it before then keeps it unseen.

**What may be edited:**

| State | Editable |
|---|---|
| draft, or never published | everything above |
| ever live (its start time has passed: live, expired, or unpublished after going live) | **only `expires_at`**. Anything else is `409 PUBLICATION_PUBLISHED_IMMUTABLE` with `editable` and `rejected`. People have seen the wording, so a correction is a new notice. |
| archived | nothing: `409 PUBLICATION_ARCHIVED` |

**Delete** is refused with `409 NOTICE_PROTECTED` (and `reasons`: `previously_published`, `protected_category`) when the notice was ever live (see above; a scheduled one that has not started is not), or its category is `payment` or `account`. Unpublishing does not make it deletable. The way to retire a kept notice is to archive it.

| Status | `code` | Meaning |
|---|---|---|
| 409 | `INVALID_TRANSITION` | the move is not allowed from the current status; `allowed` lists the moves that are |
| 422 | `ALREADY_EXPIRED` | publishing a notice whose expiry has passed; change the expiry first |
| 422 | `RECIPIENT_NOT_A_STUDENT` | the target user is no longer a student |
| 409 | `PUBLICATION_ARCHIVED`, `PUBLICATION_PUBLISHED_IMMUTABLE`, `NOTICE_PROTECTED` | as above |

Notices block deleting their student or course: `DELETE /api/users/{id}` and `DELETE /api/courses/{id}` answer `409` with `records.notices` (the same `USER_HAS_RECORDS` and `COURSE_HAS_RECORDS` refusals as for other records). A course with installment plans is refused the same way (`records.installment_plans`).

---

## 5. Announcements

A broadcast to **everyone (`platform`), all students, all instructors, one course, or one cohort**. Same lifecycle, listing and scheduling rules as notices, with these differences: the text field is `content`, the audiences are `platform`, `students`, `instructors`, `course` (`course_id` required for `course` only) and `cohort` (`cohort_id` required for `cohort` only, and not an archived one), there is no category, and **there is no delete at all**: an announcement is unpublished or archived.

**Editing (#40):** unlike a notice, an announcement that was ever live can still have its `title`, `content` and `expires_at` changed. Its audience and `publish_at` cannot. Delivery: [NOTIFICATIONS.md](../NOTIFICATIONS.md), "Announcements".

| Method and path | Purpose |
|---|---|
| `GET /api/admin/announcements` | list (filters `search` over title and content, `status`, `phase`, `audience`, `course_id`; same sorts and paging) |
| `POST /api/admin/announcements` | create a draft: `title`, `content`, `audience`, `course_id`, `cohort_id`, `publish_at`, `expires_at` |
| `GET /api/admin/announcements/{id}` | detail |
| `PUT /api/admin/announcements/{id}` | edit (rules above) |
| `POST /api/admin/announcements/{id}/publish`, `/unpublish`, `/archive` | lifecycle, optional `reason` |

Announcement object: `id`, `title`, `content`, `audience`, `course` (or `null`), `cohort` (`{id, code, name}` or `null`), `status`, `was_live`, `phase`, `publish_at`, `expires_at`, `published_at`, `unpublished_at`, `author` (`{id, name}`), `created_at`, `updated_at`. Error codes are the same as for notices.

Announcements that already existed carry the migration's backfill (`audience: course`, `status: published`). A row written with only the original columns gets the column defaults (`course`, `draft`).

**Audit events for modules 4 and 5:** `notice.created|updated|published|unpublished|archived|deleted` and `announcement.created|updated|published|unpublished|archived`, each with the actor, the target id, before and after values, and the reason where one was given. For an edit, the audit record names the fields changed and says whether the body changed, but does not store the body text. The one exception: when the wording of an announcement people had already seen is changed, `before.content` and `after.content` are recorded, cut at 500 characters (#40).

---

## 6. Audit log

A read-only view of the audit trail. **There is no endpoint that writes, changes or removes an entry, for any role**: `POST`, `PUT`, `PATCH` and `DELETE` on these paths answer `404` or `405`, and a test pins it. The application also refuses to update or delete an entry through the model or a mass query. That control is in the application only; see the unresolved dependencies for the database-level option.

### Audit entry

```json
{
  "id": 412, "event": "notice.published", "category": "notice",
  "actor": { "id": 1, "email": "admin@example.com" },
  "subject": { "id": 12, "email": "ama@example.com" },
  "target": { "type": "notice", "id": "uuid" },
  "reason": "Term start", "source": "api", "ip_address": "203.0.113.5",
  "context": { "before": { "status": "draft" }, "after": { "status": "published" }, "request": { "method": "POST", "path": "api/admin/notices/…/publish" } },
  "created_at": "ISO-8601"
}
```

`category` is the part of the event name before the first dot. `actor`, `subject` and `target` are `null` when they do not apply. Emails are kept as they were at the time, so an entry about a deleted account still says who it was about. `context` is redacted when written and again when read: any key containing `pass`, `token`, `secret`, `signature`, `authorization`, `api key`, `credential`, `private` or `cookie`, and any value that looks like a payment key or bearer token, is replaced by `[redacted]`. Long text is recorded as "changed", not copied.

### `GET /api/admin/audit-logs`

| Param | Meaning |
|---|---|
| `event` | exact event name |
| `category` | events whose name starts with `category.` |
| `actor_id`, `subject_id` | user ids |
| `target_type`, `target_id` | the resource the entry is about. Before migration `2026_12_01_100007` these cannot be answered and the request is refused with `409 AUDIT_TARGET_UNAVAILABLE`; `q` then searches event and emails only |
| `source` | `api`, `console` or `seeder` |
| `from`, `to` | `YYYY-MM-DD`, inclusive |
| `q` | contains, over event, both emails, reason and target id |
| `sort` | `created_at` (default), `id`, `event` |
| `direction`, `page`, `per_page` | newest first by default |

### `GET /api/admin/audit-logs/{id}` and `GET /api/admin/audit-logs/events`

Detail (`404` for an unknown or non-numeric id), and `{ "data": ["course.created", "notice.created", …] }`, the distinct event names, for a filter list.

### What is recorded

| Area | Events |
|---|---|
| Users | `user.created`, `user.updated` (changed fields with before and after for name, email, role, full name, phone; password and biography only as "changed"), `user.role_changed`, `user.deactivated`, `user.reactivated`, `user.deleted` |
| Enrolments | `enrollment.created`, `enrollment.status_changed`, `enrollment.deleted`, `enrollment.installments_issued` |
| Courses | `course.created`, `course.updated` (changed fields; descriptions only as "changed"), `course.deleted`, `course.curriculum_replaced` (counts) |
| Installment plans | `installment_plan.created`, `.updated`, `.activated`, `.deactivated` |
| Payments | `payment.reviewed`, `payment.flagged`, `payment.reverify_requested`, `payment.reverified` |
| Notices and announcements | see section 4 and 5 |
| Settings | `settings.updated` (before and after of the changed keys), `settings.payment_gateway_updated` (**field names only, never a value**) |
| Administrator accounts | the existing `admin.*` events are unchanged: `admin.invited`, `admin.activated`, `admin.demoted`, `admin.deleted`, `admin.deactivated`, `admin.reactivated`, `admin.password_changed`, `admin.email_changed`, `admin.access_refused`, `admin.change_refused` and others |

An action on an administrator account writes both its `admin.*` event and the matching `user.*` event: they are different records (the first is the security record that existed before, the second the general change record). Every write above is made inside the same database transaction as the change, so a change is never kept without its record, and a failed audit write undoes the change.

---

## 7. Platform settings

Settings an administrator may change from the dashboard, from an **allow-list**. Values are saved in the `settings` table. Nothing reads or writes the server's environment file, and nothing rewrites configuration or its cache.

### `GET /api/admin/settings`

```json
{ "data": {
  "general": { "platform_name": "…", "support_email": null, "support_phone": null },
  "payment": { "default_installment_grace_days": 0 },
  "read_only": {
    "payment": { "platform_currency": "GHS", "active_gateway": "paystack",
                 "paystack_public_key_set": true, "paystack_secret_key_set": true,
                 "edit_with": "PUT /api/payment-gateway and PUT /api/platform-settings/currency" },
    "enrollment": { "enrollment_fee": 20, "edit_with": "PUT /api/platform-settings/enrollment-fee" }
  } } }
```

`platform_name` shows the application name when none was saved. `read_only` lists settings that exist but are changed through their own endpoints, so one screen can show everything. **No credential is ever returned**, only whether one is set.

### `PUT /api/admin/settings`

Send any of these, all optional, at least one required. `null` or an empty string clears a value.

| Key | Rules |
|---|---|
| `platform_name` | up to 100 characters |
| `support_email` | a valid email, up to 191 |
| `support_phone` | digits, spaces and `+ - ( )`, 5 to 30 characters |
| `default_installment_grace_days` | integer 0 to 90; used when an installment plan is created without its own grace days |

Any other key is `422` with the message "This setting cannot be changed here", **including when it is sent next to a valid one, in which case nothing is saved**. This is how credentials (`paystack_secret_key` and the rest), `platform_currency`, `enrollment_fee`, the active gateway, and anything environment-like (`APP_KEY`, `app.debug`) are kept out. Changed keys are saved together in one transaction with an audit entry (`settings.updated`, before and after); saving the same values again changes and records nothing; the settings cache is cleared after the commit. `200` returns the same body as `GET`.

### Settings that already had endpoints

`PUT /api/payment-gateway`, `PUT /api/platform-settings/currency` and `PUT /api/platform-settings/enrollment-fee` behave as before, and now also write an audit entry in the same transaction (`settings.payment_gateway_updated` with field names only, and `settings.updated`).

---

## Unresolved dependencies (all modules)

- **Module 3 needs the `verified_at` migration** (`2026_12_01_100002`) for the `verified` filter and the `successful_unverified` section, and the **`payment_reviews` migration** (`2026_12_01_100004`) for review. Without the second, `POST …/review` and the payment detail's `reviews` fail. Settlement itself works before and after the `verified_at` migration.
- **Concurrency.** Re-verification relies on the existing student lock and row lock in `PaymentSettlement`. The tests prove a repeat request is refused and nothing is counted twice, but they run on one SQLite connection: **truly parallel requests were not exercised**, and neither were MySQL row locks.
- **Reconciliation compares decimal amounts**, as payment fulfilment does. An enrolment with payments in more than one currency is flagged `mixed_currencies` and needs a person to read it.
- **Refunds, chargebacks and manual (offline) payments are not modelled**, by design: "no manual payment confirmation" is enforced by there being no way to do it.

- **Migrations need the database owner's approval before they are run anywhere.** Module 1 needs `enrollments.status` and its date columns (migration `2026_12_01_100001`). Module 2 needs `installment_plans`, `installment_plan_items`, `student_installments` (`2026_12_01_100003`). Code that reads `status` checks the column exists, so the payment path keeps working before the migration, but the admin endpoints in this document need it.
- **Design deviations** from the unsigned `docs/database/DB_DESIGN.md`: no `suspended` enrolment status; installment paid amounts are calculated, not stored; due dates are absolute dates, not offsets. Recorded in the discovery document, section 7.
- **Refunds are not modelled.** `payments.status` has no refunded value, so no endpoint can report one.

## Addendum 2: platform currency lock and per-currency revenue

**`PUT /api/platform-settings/currency`** (administrators only, body `{ "currency": "USD" }`, validation as before). New refusal: `409` with `code: "PLATFORM_CURRENCY_LOCKED"` when the change would alter the currency of any course that has no currency of its own and already has an enrolment or a payment (any status). Body: `message`, `code`, `currency` (in force), `requested_currency`, `records` `{ courses, enrollments, payments }` (totals over all affected courses) and `courses` (up to 20, most used first, each `{ id, title, enrollments, payments }`). Nothing is saved and nothing is audited. Sending the currency already in force is `200` and does nothing. Success returns the same body as `GET /api/platform-settings`.

**`GET /api/admin/metrics`**, `metrics` object, revenue fields:

| Field | Type | Meaning |
|---|---|---|
| `revenue_by_currency` | list | `{ currency, total_minor (int), total (number), payments (int) }`, one per currency, largest first. Successful payments, all time. Never summed across currencies. `currency` is `null` only when no source says what a payment was in |
| `total_revenue` | number or null | the one currency's total; `0` with no payments; **`null` when two or more currencies have revenue** |
| `total_revenue_currency` | string or null | the currency of `total_revenue`; `null` when it is `0` or `null` |

All other fields in the response are unchanged. Clients must treat `total_revenue` as nullable and should render `revenue_by_currency`, one line per currency.

## Addendum: existing endpoint changed after the independent review

`PUT /api/courses/{id}` now answers `409` with `code: "COURSE_CURRENCY_LOCKED"`, `currency` (the course's current currency) and `records` (`enrollments`, `payments`) when the body changes `currency` on a course that has any enrolment or any payment, whatever its status. Nothing is saved. Sending the currency the course already has, or changing any other field, still works; a course with no enrolments or payments can change currency. The admin course form should disable the currency field for such a course and say why.
