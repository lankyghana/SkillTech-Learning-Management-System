# Phase 3: Admin Frontend Integration, Money First

Branch: `fix/m0-enrollment-pricing-tests`. Date: 2026-12-02.
**Status: built and verified in tests and in a real browser against a throwaway database. Uncommitted, unstaged, unpushed, unbuilt, undeployed. `backend/public/app` was not touched, so the live site does not have any of this.**

Related: `PHASE_3_ADMIN_BACKEND_IMPLEMENTATION.md` (the API), `PHASE_3_ADMIN_BACKEND_API_CONTRACTS.md` (every field and rule), `PHASE_3_ADMIN_DASHBOARD_FRONTEND_IMPLEMENTATION.md` (the shell these pages sit in).

---

## 1. Scope

Agreed with the project owner: **money first**. Enrolments, the rebuilt Payments page (review, re-verify, outstanding, overdue, reconciliation) and Installment plans. Notices, Announcements, Audit log and Settings are not part of this step (section 8).

Limits kept: nothing committed, staged, pushed or deployed; `backend/public/app` never overwritten; `src/services/assignments.ts` not edited; no new dependencies; no production access.

## 2. What an administrator can now do

| Screen | Route | What it does |
|---|---|---|
| Enrolments | `/admin/enrollments` | Search, filter (status, balance, access, course), sort, page. Paid, price and balance in the **course's** currency. "Enrol a student" dialog. |
| Enrolment | `/admin/enrollments/:id` | Summary, payments, installment schedule. Withdraw, Mark completed, Reinstate (only the moves the API allows from the current status). Issue or replace an installment schedule. |
| Payments | `/admin/payments` (`?view=`) | Four tabs: all payments (per-currency totals, filters), outstanding balances, overdue installments, reconciliation. |
| Payment | `/admin/payments/:id` | Amount, who and what, effect on the enrolment, notes history. Add a review note or flag. "Check with provider" for pending and failed payments. |
| Installment plans | `/admin/installment-plans` | List and filter plans. |
| Plan editor | `/admin/installment-plans/new`, `/:id` | Create or edit a plan: items, split evenly, total against the fee, activate and retire. |

Filters, tab and page live in the address, so a link from one screen (for example "See the overdue ones") lands on the right filtered list and Back works.

## 3. API endpoints used

All through `src/services/adminApi.ts`; types in `src/types/adminApi.ts`.

| Call | Endpoint |
|---|---|
| list / get / create enrolment | `GET /api/enrollments`, `GET /api/enrollments/{id}`, `POST /api/enrollments` |
| change status | `PUT /api/enrollments/{id}` (`status`, `reason`) |
| issue schedule | `POST /api/enrollments/{id}/installments` (`plan_id`, `reason`) |
| payments | `GET /api/admin/payments`, `/payments/{id}`, `/payments/outstanding`, `/payments/overdue-installments`, `/payments/reconciliation` |
| review, re-verify | `POST /api/admin/payments/{id}/review`, `/reverify` |
| plans | `GET/POST /api/admin/installment-plans`, `GET/PUT /{id}`, `POST /{id}/activate`, `/{id}/deactivate` |
| pickers | `GET /api/admin/courses` (existing), `GET /api/users` (existing, student search) |

Note the enrolment routes have **no** `admin` segment (`/api/enrollments`); the others do. Confirmed against the running server.

## 4. Safety rules the screens enforce

- **The client never sends** a total, balance, status (except the move the person chose), currency or amount for a payment. Enrolment creation sends student, course, optional deadline and reason. Plan creation sends course, name, optional grace days and items, never a currency or total.
- **No control exists** to mark a payment paid, edit an amount, status or reference, refund, delete an enrolment, delete a plan, or edit or delete a note. Tests and the browser check both assert there are none.
- **Every state-changing action needs a reason** of 3 to 500 characters (flagging also needs a note); the button stays disabled until it is valid. The API's own refusal is shown in the dialog, which stays open.
- **Currencies are never added together.** Every total is one card per currency. A payment's enrolment effect is shown in the enrolment's currency, not the payment's.
- **Only complete plans can be saved:** 2 to 24 items, positive amounts with at most two decimals, strictly increasing dates, total equal to the course fee. The page shows how much is still to allocate or over the fee. The server checks again and has the last word.
- **Money is handled as whole minor units** (`*_minor`), with amounts parsed from text, never through floating point.
- **"Check with provider"** is offered only for pending and failed payments, sends only a reason, and explains each outcome in plain words (confirmed, still pending, amount mismatch, currency mismatch, failed). It cannot confirm anything itself.

## 5. What was removed or replaced

- The old Payments page's **Export CSV button**, which did nothing, and its **client-side summing** of amounts across currencies.
- Enrolments and Installment plans in the sidebar changed from "Soon" to real links.

## 6. Behaviour that depends on the pending migrations

The seven migrations are still unapproved and unrun on any real database. Until they are:

- Enrolment status, installment plans, schedules and payment notes do not exist, so these screens will show the API's error state on a database without them.
- Reconciliation shows "Not available yet" for the two sections an older server leaves out, instead of showing them as clean.
- Do not build or deploy this frontend ahead of the migrations and the backend changes.

## 7. Verification

| Check | Result |
|---|---|
| `npx tsc --noEmit` | clean |
| ESLint (the repo's rules, see note) | 0 errors; 1 warning in `src/components/admin/Avatar.tsx` (from the earlier admin work, not this phase). `max-warnings 0` would fail on it until it is fixed. |
| `npx vitest run` (whole frontend suite) | **306 passed, 30 files** |
| New or rebuilt page tests | Enrolments list 12, enrolment detail 17, payments 19, payment detail 17, plans list 11, plan editor 23, money and plan helpers with API layer 32, shell 29 |
| Browser check | 4 scripted passes in headless Chrome against a throwaway database (below). All behaviours passed. |

**ESLint caveat.** `npm run lint` cannot start here: `eslint-plugin-jsx-a11y` is in `package.json` but not installed in `node_modules`. I did not install anything. I linted with a temporary copy of the config without that plugin (deleted afterwards) and checked its three rules by hand (images without `alt`, anchors with `#` or `javascript:` links, redundant roles): no findings. Run `npm install` and `npm run lint` once for the real result.

**Browser check.** A scratch SQLite file in the session scratchpad, migrated with all migrations (including the seven pending ones, which is safe on a throwaway file), seeded with an administrator, students, GHS and USD courses, enrolments, payments in every status, and plans issued through the real API. Laravel on port 8000 and the Vite dev server on 5173; the project's own database file was confirmed unchanged afterwards (same size and timestamp). `backend/.env` holds Paystack keys, so the scratch server was started with them blanked: the provider check was exercised only to its "not configured" refusal (`501`), and the provider was never contacted.

Covered: list and filters, detail, enrol dialog (including the duplicate refusal), withdraw and reinstate, plan create (split, dates, validation), activate, edit with the version warning, flag a payment, provider-check refusal, all four payment tabs, and every new screen at 390 px wide (no page-level horizontal scroll).

One real finding, fixed: the loading skeleton on Outstanding and Reconciliation was pale grey on the pale page and looked like a blank page; both now sit in a white card like the other views. The unit tests found and fixed an earlier bug: a currency filter bound straight to the address dropped letters under the router's deferred updates, so it now keeps its own text and commits only a complete code.

**Not covered:** a successful provider check against a real or mocked Paystack (the unit tests cover every outcome; nothing end to end); Firefox and Safari; a screen reader or a keyboard-only walk; the production build (the dev server was used, not a built bundle); MySQL (the scratch database is SQLite).

## 8. What remains

- Pages not built yet: **Notices, Announcements, Audit log, Settings** (the API exists; the sidebar still says "Soon").
- Dashboard per-currency revenue panels (the metrics API supports them).
- Fix the `Avatar.tsx` lint warning (move `initialsOf` out of the component file) and install the missing lint plugin.
- Decide how and when to build the bundle into `backend/public/app` and upload it to cPanel, after the migrations are approved and applied.

## 9. Review needed

- **Payments owner:** the wording of the provider-check outcomes and the reconciliation descriptions (section 4); the rule that a failed payment may be re-checked.
- **Database owner:** approval of the seven migrations, which these screens need.
- **Frontend lead:** the new route structure and the decision to keep filters in the address.

## 10. Files

New: `src/types/adminApi.ts`, `src/services/adminApi.ts`, `src/lib/money.ts`, `src/lib/planItems.ts`, `src/hooks/useAdminQuery.ts`, `src/hooks/useListParams.ts`, `src/components/admin/{AdminDialog,ReasonDialog,CurrencyTotals,TableSkeleton,DebouncedSearch,EnrolStudentDialog,adminStatus}`, `src/pages/admin/{EnrollmentManagement,EnrollmentDetail,PaymentDetail,InstallmentPlans,InstallmentPlanEditor}.tsx`, `src/pages/admin/payments/{AllPayments,Outstanding,OverdueInstallments,Reconciliation}View.tsx`, and the tests under `src/__tests__/`.
Changed: `src/App.tsx` (lazy routes), `src/components/layouts/adminNavigation.ts`, `src/lib/apiError.ts` (added `apiErrorDetails`, `apiErrorMessages`), `src/pages/admin/PaymentManagement.tsx` (rebuilt as the tab host), `src/__tests__/components/layouts/AdminShell.test.tsx`.
