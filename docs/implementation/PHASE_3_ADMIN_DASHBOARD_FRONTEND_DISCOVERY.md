# Phase 3: Admin Dashboard Frontend Discovery

**Date:** 2026-12-01
**Type:** Discovery and preparation. No application code, route, package, schema or configuration was changed. Nothing was staged, committed, pushed or deployed
**Code inspected:** branch `fix/m0-enrollment-pricing-tests` at `f90a4a3`. This is `origin/main` (`a8bd010`) plus one test-only commit. One uncommitted whitespace change in `src/services/assignments.ts` was already present and was left alone
**Design inspected:** screenshots supplied with the task. The Figma file itself (node `113-541`, frame *Admin / Dashboard*) was **not** opened: the Figma connector is not authorized
**Related:** [Phase 3 Admin Portal plan](PHASE_3_ADMIN_PORTAL_IMPLEMENTATION_PLAN.md) (milestones M0 to M8, product decisions PD-n)

## Summary

- The dashboard route, guard, layout and a metrics endpoint **exist and work**. The screen and the shell look nothing like the new design and need rebuilding.
- **None of the six panels below the statistic cards has a usable backend source.**
- Of the four statistics, **Students** can be shown now. **Enrolments** needs a definition change. **Confirmed** and **Overdue** need backend work.
- Several design elements describe **behaviour the system does not have** (manual approval of access pauses, offline payments, two-administrator role changes, reminder runs, cohorts, installment plans). These are product decisions, not UI tasks.
- The existing `total_revenue` figure adds different currencies together. It must not be shown as "Confirmed".

| Dashboard block | Can be built with real data now? |
|---|---|
| Sidebar navigation | Layout yes. 5 of 9 menu items have no page |
| Top bar and profile | Profile and sign-out yes. Search partly (users only). Messages and notifications no |
| Heading and actions | Greeting and *Add user* yes. *Export report* no |
| Confirmed | No |
| Students | Total yes. "Joined this week" no |
| Enrolments | Partly (different definition). "Active cohorts" no |
| Overdue | No |
| Collections by week | No |
| Waiting for you | No |
| Needs attention | No |
| Recent activity | No |
| Cohort payments | No |
| Next reminder run | No |

---

## 1. Existing frontend architecture

### 1.1 Stack (installed versions)

| Area | Library | Version |
|---|---|---|
| Framework | React, TypeScript (strict) | 18.3.1, 5.9.3 |
| Build | Vite; `@` alias to `src` | 5.4.21 |
| Routing | React Router (lazy pages) | 6.30.2 |
| State | Zustand (auth, platform settings) | 4.5.7 |
| HTTP | axios | 1.13.2 |
| Styling | Tailwind CSS, `clsx`, `tailwind-merge` | 3.4.18 |
| Icons | `lucide-react` | 0.294.0 |
| Charts | Recharts: installed, **never imported** | 2.15.4 |
| Forms, validation | React Hook Form, Zod | 7.66.0, 4.1.12 |
| Dates, PDF | date-fns, jsPDF | 2.30.0, 2.5.2 |
| Tests | Vitest, Testing Library, jsdom | 1.6.1 |

There is no third-party component library and no server-data library (such as React Query).

Frontend rules are in [DEVELOPMENT.md](../DEVELOPMENT.md) section 2: data fetching in hooks or services, explicit loading, empty, error and success states, design tokens over hard-coded colours, 500 lines per file and 300 per function.

### 1.2 Admin routes and layout

All defined in [App.tsx](../../src/App.tsx) inside `<AdminRoute><AdminLayout/></AdminRoute>`:

`/admin`, `/admin/courses`, `/admin/courses/new`, `/admin/courses/:id/edit`, `/admin/courses/:id/curriculum`, `/admin/students`, `/admin/users`, `/admin/payments`, `/admin/payment-gateway`, `/admin/schedule`, `/admin/certificates`.

| Part | File | Current behaviour |
|---|---|---|
| Layout | [AdminLayout.tsx](../../src/components/layouts/AdminLayout.tsx) | Gradient background with blurred glows; header above; sidebar from `lg` (1024 px) |
| Sidebar | [AdminSidebar.tsx](../../src/components/layouts/AdminSidebar.tsx) | Eight items, exact-path highlighting (nested pages highlight nothing), "Generate report" button with no action |
| Header | [AdminHeader.tsx](../../src/components/layouts/AdminHeader.tsx) | Brand text, desktop *Logout*, small-screen dropdown. **No search, notifications or profile** |
| Navigation data | Both files above | The same list is written twice |

### 1.3 Styling and design tokens

- [tailwind.config.js](../../tailwind.config.js): `primary`, `secondary`, `accent`, `surface`, `text` colours; soft and lift shadows; **`rounded-xl` and `rounded-2xl` are redefined** (1.25 rem, 1.75 rem). Fonts: Inter, JetBrains Mono.
- [index.css](../../src/index.css): `glass-panel`, `surface-card`, `pill`, `eyebrow` and similar classes. Base styles give every `h1` to `h6` the dark text colour.
- Fonts are loaded in **two** places: [index.html](../../index.html) (development) and [app.blade.php](../../backend/resources/views/app.blade.php) (served by Laravel).
- Undefined classes in use: `text-text-light` and `primary-light` (about 100 matches together), and `bg-background` in `Loading`. They render nothing.
- No dark theme. No logo file was found in the repository.

### 1.4 Authentication and permissions

| Layer | Behaviour |
|---|---|
| Session | Bearer token in `localStorage` (`auth_token`). [authStore](../../src/store/authStore.ts) loads `GET /api/user` at start |
| Client guard | [AdminRoute](../../src/components/auth/AdminRoute.tsx): signed out goes to `/admin-login`; non-administrators go to their own portal. Navigation only, not security |
| Client roles | [useAuth](../../src/hooks/useAuth.ts) derives `isAdmin` from `role`. There is no permission list on the client |
| Server | `auth:sanctum`, `active.enrollment`, `permission:admin.manage` ([rbac.php](../../backend/config/rbac.php)), plus controller checks. One administrator level |
| Expiry | A 401 sends administrators to `/login`, not `/admin-login` (plan defect E-09) |

### 1.5 API services

| Item | Note |
|---|---|
| [services/apiClient.ts](../../src/services/apiClient.ts) | Used by admin pages. Paths include `/api/…`. Handles CSRF, 401, 419 and student redirects |
| [lib/api.ts](../../src/lib/api.ts) | Second client (`baseURL` `/api`), used by the auth store |
| [lib/apiError.ts](../../src/lib/apiError.ts) | `apiErrorMessage(error, fallback)`: reads the server's message. **Reuse** |
| [hooks/useAdminMetrics.ts](../../src/hooks/useAdminMetrics.ts) | Only dashboard data hook. Used by the dashboard alone. No retry or cancellation, never clears an earlier error, shows the raw axios message |
| [store/platformStore.ts](../../src/store/platformStore.ts) | Platform currency from `GET /api/platform-settings` |
| [utils/format.ts](../../src/utils/format.ts) | `formatCurrency`, `formatDate`, `formatDateTime`. **No compact money format** (`GHS 186k`) |
| [types/index.ts](../../src/types/index.ts) | **Does not match the API**: payment status `success` (API: `successful`), enrolment status `completed`/`refunded` (API: `paid`/`pending`/`failed`), string IDs where the API sends integers. Do not reuse these for the dashboard |

### 1.6 Loading, error and empty states

| State | What exists |
|---|---|
| Loading | `Loading` spinner; `PageLoader` in `App.tsx`; one-off skeletons in the course catalogue and student dashboard |
| Error | `ErrorBoundary` (one for the whole app, bare heading); plain red text on pages |
| Empty | Inline text; one local `EmptyState` inside the course catalogue |
| Shared admin states | **None.** No skeleton, error panel with retry, or empty-state component |

---

## 2. Existing reusable components

| Component | Verdict | Reason |
|---|---|---|
| `AdminRoute` | Reuse unchanged | Guard already correct |
| `AdminLayout` | Rework | Keep `Outlet` structure; replace background, spacing and header |
| `AdminSidebar` | Rework | New sections, active marker, badge and one shared navigation list |
| `AdminHeader` | Replace content | Becomes the top bar. Keep the sign-out handler |
| Drawer pattern in [DashboardLayout](../../src/components/layouts/DashboardLayout.tsx) | Adapt | Suits mobile admin navigation; add focus trapping and Escape |
| `Button` | Adapt | Has shadow and hover lift; design is flat with pill shapes. Add a variant or admin wrapper without changing other portals |
| `Card` | Adapt or wrap | Same shadow and lift. It uses `clsx`, so class overrides are unreliable; `cn` in [lib/utils.ts](../../src/lib/utils.ts) merges Tailwind conflicts |
| `Loading` | Reuse | For full-screen waits; panels need skeletons |
| `Modal` | Reuse with restyle | Needed if *Add user* opens in place. No focus trap |
| `Input` | Not a fit for search | Uppercase labels, no leading icon |
| `AdminPageHeader` | Adapt later | Used by six pages; its glass panel and eyebrow do not match. Restyle it with the shell or give the dashboard its own heading |
| `AnimatedMetricCard` | Do not use | Fixed placeholder icons; style does not match |
| `Tabs` | Not needed on the dashboard | |
| `CreateEditUserModal` | Extract if reused | Local to [UserManagement.tsx](../../src/pages/admin/UserManagement.tsx); already handles administrator invitations |
| Avatar with fallback ([InstructorHeader](../../src/components/layouts/InstructorHeader.tsx)) | Make shared | Inline today; the dashboard needs it twice |

New pieces with no existing equivalent: status chip, list row with icon, search box, bar chart, half-donut gauge, countdown, panel states.

---

## 3. Current Admin Dashboard route status

| Item | State |
|---|---|
| Route | `/admin` exists, lazy-loads `AdminDashboard` (named export) from [pages/admin/Dashboard.tsx](../../src/pages/admin/Dashboard.tsx). **No new route is needed** |
| Data | `GET /api/admin/metrics?months=6` |
| Shows | Four cards (students, published courses, enrolments, revenue), monthly enrolment bars (plain `div`s), top courses, recent enrolments |
| False or inert | Hard-coded "+18% vs last cohort" and "Live sync"; *Last 6 months*, *Export data* and *View all* do nothing; mixed-currency revenue (E-03, E-04, E-05) |
| Not in the new design | Published courses card, top courses, recent enrolments, monthly trend |
| Tests | No admin page tests |
| Live site | The plan records that the committed bundle `backend/public/app` lags `main`. Dashboard changes will not appear there without a release |

---

## 4. Figma-to-component mapping

### 4.1 Frame measurements (inferred from screenshots)

Sidebar image 236 × 1115, content image 1156 × 1115. This fits a **1440 px frame** with 16 px outer padding and gap. Top bar about 72 px; main panel padding about 28 px; card gap 16 px; card radius about 24 px.

| Role | Sampled colour | Existing token |
|---|---|---|
| Primary (featured card, bars, links) | `#2563eb` | `primary` |
| Navy (buttons, reminder card, peak bar) | `#172554` | none |
| Current bar | `#91b0f4` | none |
| Panel background | `#f1f5f9` | none |
| Card | `#ffffff` | `surface` |
| Text | `#0f172a` | `text` |
| Danger | `#dc2626` | none |

These are pixel samples, not Figma variables. Confirm names and values before adding tokens. Type appears to be **Nunito Sans** with a mono face (Geist Mono per the plan's reading of the Figma cover) for labels and the countdown. The cover rule puts money in mono, but the large money figures appear proportional: confirm (D-15).

### 4.2 Elements

| Design element | Existing | Proposed component | Behaviour or data |
|---|---|---|---|
| Logo | Text only | `AdminSidebar` | **Asset export needed** |
| MENU and GENERAL lists, active bar | `AdminSidebar` | `AdminSidebar` + `adminNavigation.ts` | See 4.3 |
| Payments badge "28" | none | `NavBadge` | No source |
| "Download our mobile app" card | Report card | `SidebarPromo` | No mobile app in the repository (D-9) |
| Search "Search users or payments", Ctrl K | none | `AdminSearch` | Users only |
| Mail and bell buttons | none | `IconButton` | No source |
| Avatar, name, email | none in admin | `AdminProfile` + shared `Avatar` | `GET /api/user` |
| "Dashboard", greeting | Page heading | `DashboardHeading` | First name from `full_name` or `name`; month from the data period (D-12) |
| *Add user* | `UserManagement` modal | `Button` | Link to `/admin/users`, or open the extracted modal (D-11) |
| *Export report* | Inert button | `Button` | No endpoint or definition |
| Confirmed card (featured) | `Card` | `StatCard variant="featured"` | Blocked. Arrow to `/admin/payments` |
| Students card | `Card` | `StatCard` | Total available. Arrow to `/admin/users` |
| Enrolments card | `Card` | `StatCard` | Partial. No target page |
| Overdue card | none | `StatCard tone="danger"` | Blocked. No overdue view |
| Decorative arcs (blue and navy cards) | none | SVG asset | **Export needed** |
| Collections by week | `div` bars | `CollectionsCard` + `WeeklyCollectionsChart` | Rounded bars; peak, current (marker and value) and hatched weeks W43 to W49 |
| Waiting for you, *Review now* | none | `PendingApprovalCard` | Blocked |
| Needs attention, *View all* | none | `NeedsAttentionCard` + `AttentionRow` | Five row types, all blocked |
| Recent activity, *Audit log* | none | `RecentActivityCard` + `ActivityRow` + `StatusChip` | Blocked |
| Cohort 7 payments | none | `CohortPaymentsCard` + `PaymentStatusGauge` | Half donut: paid up, upcoming, overdue (hatched) |
| Next reminder run, pause, stop | none | `ReminderRunCard` | Countdown and job controls, blocked |

The middle two statistic cards are about 12 px taller than the outer two. Confirm whether that is intended.

### 4.3 Sidebar items against existing pages

| Design item | Existing page |
|---|---|
| Dashboard | `/admin` |
| Users | `/admin/users` |
| Cohorts & courses | `/admin/courses` (courses only) |
| Enrolments | none |
| Payments | `/admin/payments` |
| Installment plans | none |
| Notices | none |
| Announcements | none |
| Audit log | none |
| Settings | Nearest: `/admin/payment-gateway` |
| Help | `/help-center` (public layout) |
| Log out | `signOut()` |

**Not in the design but live today:** Students, Payment Gateway, Schedule, Certificates. Replacing the sidebar as drawn would remove the only navigation to them (D-8).

---

## 5. Available dashboard API endpoints

**"Verified"** means called on this machine against in-memory SQLite with seeded records. Not tested on MySQL, in a browser or on any deployed server.

All admin endpoints below require `permission:admin.manage`. Results for `GET /api/admin/metrics`: guest 401; student and instructor 403 `FORBIDDEN`; suspended administrator 403 `ACCOUNT_RESTRICTED`. The general limit is 60 requests per minute.

### 5.1 Endpoints and responses

| ID | Endpoint | Permission | Response | Functional |
|---|---|---|---|---|
| A | `GET /api/admin/metrics?months=1..24` | `admin.manage` | See below | Verified, with the limits in 5.2 |
| B | `GET /api/user` | `account.self` | `{ id, name, full_name, email, avatar_url, role, status, has_active_enrollment, phone, bio, … }` | Verified |
| C | `GET /api/users?role&search` | `admin.manage` | **Unpaginated array** of user records | Verified |
| D | `POST /api/users` | `admin.manage` | 201 user; 202 `ADMIN_ACTIVATION_REQUIRED`; 502 `INVITATION_NOT_SENT`; 422 | Covered by backend tests |
| E | `GET /api/payments?status&limit≤500` | `admin.manage` | `{ data: [{ id, student_id, course_id, amount, amount_minor, currency, status, payment_type, reference, created_at, … }] }` | Verified. No names, date filter, search or totals |
| F | `GET /api/admin/courses?per_page` | `admin.manage` | Laravel paginator of courses with instructor | Verified |
| G | `GET /api/platform-settings` | public | `{ currency, supported_currencies, currency_aliases, enrollment_fee }` | Verified |
| H | `POST /api/logout` | `account.self` | Ends the session | Covered by backend tests |
| X | `GET /api/enrollments` (and its write routes) | `admin.manage` | **200 with an empty body** | **Not functional**: empty controller methods |

Response of A:

```jsonc
{
  "metrics": { "total_students": 5, "total_courses": 1, "total_enrollments": 2, "total_revenue": 140 },
  "trend": [ { "year": 2026, "month_index": 12, "month": "Dec", "enrollments": 3 } ],
  "top_courses": [ { "id": "uuid", "title": "…", "enrollment_count": 3 } ],          // up to 5
  "recent_enrollments": [ { "id": "uuid", "student_id": "3", "student_name": "…",
      "student_email": "…", "course_id": "uuid", "course_title": "…",
      "payment_status": "paid", "enrolled_at": "ISO 8601" } ]                       // up to 10
}
```

### 5.2 What the metrics really count (seeded check)

Seed: 5 students (one suspended, one never enrolled), 1 published and 1 draft course, 3 enrolments (paid, pending, failed), successful payments of GHS 100 and USD 40, one pending payment.

| Field | Result | Meaning |
|---|---|---|
| `total_students` | 5 | Every student account, including suspended and not yet enrolled |
| `total_courses` | 1 | Published only |
| `total_enrollments` | 2 | Paid and pending; failed excluded |
| `total_revenue` | 140 | All time, **GHS and USD added together** |
| `trend`, `top_courses` | 3 | Failed enrolments **included**, unlike the total |
| `recent_enrollments` | 3 rows | Failed included |

### 5.3 Dashboard items

| Item | Endpoint | Status | Backend work needed |
|---|---|---|---|
| Profile, greeting | B | Ready | None |
| Sign out | H | Ready | None |
| Currency | G | Ready | None |
| Add user | D | Ready | None |
| Students total | A `total_students` | Ready if "all student accounts" is the definition (the Users design shows the same 412 under *Students*) | None, or filter |
| Students "joined this week" | C has `created_at` | Not suitable: downloads every student | Add to A |
| Enrolments total | A `total_enrollments` | **Partial.** The Enrolments design shows 1,036 as *Active*, separate from waiting, completed and withdrawn. No such states exist; records are created by payment, and `pending` means a balance is owed | Enrolment status (plan M4), or an agreed label |
| Enrolments "active cohorts" | none | Missing | Cohorts (M3) |
| Confirmed amount and change on last month | A `total_revenue` | **Do not use** | Per-currency, per-period successful totals and a confirmation date |
| Overdue amount, students | none | Data partly exists: `balance_due > 0` and deadline passed ([EnrollmentAccessService](../../backend/app/Services/EnrollmentAccessService.php)) | Aggregate in A; currency rule (enrolments store none) |
| Overdue "paused" count | none | Missing. See D-3 | Behaviour decision |
| Search users | C `search` | **Partial**: `name` and `email` only, not `full_name`; no limit | Limit, pagination, `full_name` |
| Search payments | none | Missing | New search |
| Messages, notifications | none | `messages` table unused; no notification table (#7) | New feature |
| Export report | none | Missing | Definition and endpoint |
| Collections by week | E insufficient | Missing. Capped at 500 rows; **no confirmation date column** (`created_at` is when checkout started) | Weekly aggregate and confirmation date |
| Waiting for you | none | Missing | Plans and approval workflow |
| Needs attention: offline payments | none | Missing. Payments come only from gateways | Offline payment feature |
| Needs attention: instructor ending | none | Missing: one instructor per course, no dates | Assignments (M3) |
| Needs attention: no plan | none | Missing | Installment plans |
| Needs attention: announcement draft | none | Table exists; no model, route or draft state | M6 |
| Needs attention: role changes | none | No second-administrator approval. Email invitations exist but are a different process | Decision |
| Recent activity | none | `security_audit_logs` holds administrator security events only, with no read route. A's `recent_enrollments` is not this feed | M1 audit read API, plus payment, notice and course events |
| Cohort payments | none | Missing | Cohorts and installments |
| Next reminder run | none | No scheduled task or reminder job. `last_balance_reminder_sent_at` exists and is unused | Scheduler, job, status and controls |

---

## 6. Missing backend dependencies

No endpoint below exists. The plan **proposes** extending `GET /api/admin/metrics` (milestone M7, not agreed) with `users_by_role`, `courses_by_status`, `cohorts_by_status`, `enrollments_by_status`, per-currency `money`, `overdue` and `recent_activity`. That proposal does **not** cover several things this design shows.

| # | Dependency | Unblocks | Plan | Covered by M7 proposal |
|---|---|---|---|---|
| B-1 | Per-currency collected, outstanding, overdue | Confirmed, Overdue | M7, D-7 | Yes (totals, not monthly) |
| B-2 | Payment confirmation date; monthly and weekly aggregates | Confirmed change, chart | not planned | **No** |
| B-3 | New students this week | Students card | not planned | **No** |
| B-4 | Enrolment status | Enrolments card | M4 | Yes |
| B-5 | Cohorts and instructor assignments (#17) | Cohort counts, gauge, instructor alert | M3 | Counts only |
| B-6 | Audit read API and wider events (#9) | Recent activity, *Audit log* | M1, M6 | Partly: no names, descriptions or payment events |
| B-7 | Installment plans and schedules (#18, #42, #43, #46) | Gauge "upcoming", no-plan alert, approval card | Outside the seven modules (PD-9) | **No** |
| B-8 | Restriction records with approval (#33) | Paused count, *Review now* | M5; approval not designed | **No** |
| B-9 | Offline payment recording and confirmation | Alert, activity row | Conflicts with plan rule X-1 | **No** |
| B-10 | Two-administrator role approval | Alert | not planned | **No** |
| B-11 | Announcements (#40) | Draft alert, menu item | M6 | **No** |
| B-12 | Notifications and messages (#7) | Top-bar buttons | M6 | **No** |
| B-13 | Reminder scheduling and control | Reminder card | not planned | **No** |
| B-14 | Global search and report export | Search, export | not planned | **No** |

Backend work is outside this task and needs its own authorization. Payment, restriction and permission changes are `qd-required`.

**Requirement conflict:** issue #28 requires counts for users, courses, cohorts and enrolments from **one** API call. The design has no courses or users-by-role card (D-14).

---

## 7. Recommended component structure

### 7.1 Route and files

Keep `/admin` and the `AdminDashboard` export, so `App.tsx` needs no change.

```
src/
  pages/admin/Dashboard.tsx               composition only
  components/
    layouts/
      AdminLayout.tsx                     shell grid, mobile drawer
      AdminSidebar.tsx                    renders the shared list
      AdminHeader.tsx                     top bar: search, actions, profile
      adminNavigation.ts                  one list: label, icon, path, availability
    admin/
      shared/    Avatar, StatusChip, SectionCard, PanelState
      dashboard/ DashboardHeading, StatCard, CollectionsCard, PendingApprovalCard,
                 NeedsAttentionCard, RecentActivityCard, CohortPaymentsCard,
                 ReminderRunCard
      charts/    WeeklyCollectionsChart, PaymentStatusGauge, hatchPattern
  hooks/useAdminDashboard.ts              replaces useAdminMetrics
  services/adminDashboard.ts              API calls
  types/admin.ts                          response and view types
  utils/format.ts                         add compact money
  __tests__/…/admin/                      page, shell and component tests
```

Create a panel component only when its data source exists. An empty shell with sample figures would look like real data.

### 7.2 API integration

`Dashboard.tsx` → `useAdminDashboard` → `services/adminDashboard.ts` → `apiClient`.

- One request for dashboard figures. Profile comes from the auth store, currency from the platform store.
- The hook returns `loading`, `error` (through `apiErrorMessage`), `data` and `retry`, and ignores responses after unmount.
- The service converts the API response to view types, so components do not change when the API grows.
- No mock data in application code. Sample values belong in test fixtures.

### 7.3 Types

```ts
// Matches GET /api/admin/metrics today
export interface AdminMetricsResponse {
  metrics: { total_students: number; total_courses: number; total_enrollments: number; total_revenue: number }
  trend: { year: number; month_index: number; month: string; enrollments: number }[]
  top_courses: { id: string; title: string; enrollment_count: number }[]
  recent_enrollments: {
    id: string; student_id: string; student_name: string; student_email: string
    course_id: string; course_title: string
    payment_status: 'pending' | 'paid' | 'failed'; enrolled_at: string
  }[]
}

// View type: a figure is either real or explicitly unavailable, never zero by default
export type Figure<T> = { state: 'ready'; value: T } | { state: 'unavailable' }
```

Define money (`amountMinor`, `currency`), activity and chart types when their API contracts are agreed. Do not guess response shapes now.

### 7.4 Charts

| Chart | Recommendation |
|---|---|
| Weekly bars | Recharts `BarChart` with a custom bar shape (pill ends, hatch through an SVG `pattern`, current-week marker and label) |
| Half donut | Small custom SVG. The overlapping rounded segments are awkward with Recharts `Pie` |

- Components take typed props only and never fetch.
- Add a text or table alternative; do not rely on colour alone.
- Load the chart code only with the dashboard (a `charts` chunk is already configured).
- `ResponsiveContainer` needs a `ResizeObserver` stub in jsdom tests.

### 7.5 Responsive layout (proposed: only desktop was supplied)

| Width | Shell | Statistics | Panel rows |
|---|---|---|---|
| ≥ 1280 px | Fixed 236 px sidebar | 4 across | Row 2 `438fr 300fr 330fr`; row 3 `438fr 330fr 300fr` |
| 1024 to 1279 | Sidebar | 2 × 2 | 2 columns, chart full width |
| 640 to 1023 | Drawer | 2 × 2 | 2 columns, then 1 |
| < 640 | Drawer; search collapses to an icon | 1 | 1 |

Row 3 in the design has the gauge at about 330 px and the reminder card at 300 px. Keep 44 px touch targets. `index.html` blocks zoom (`user-scalable=no`); the served Blade page does not.

### 7.6 Styling approach

- Add admin tokens as CSS variables under an admin root class, read by Tailwind, so student, instructor and public pages do not change.
- Load Nunito Sans and Geist Mono in both `index.html` and `app.blade.php`.
- Flat surfaces: no shadows, blur, glows or hover lift. Arcs and hatching are line art.
- Set white explicitly on headings inside blue or navy cards (base styles force dark text).
- Do not add to undefined classes such as `text-text-light`.

### 7.7 Accessibility

Label every icon button (arrows, mail, bell, pause, stop). Ctrl K must also work as ⌘K and must not capture typing elsewhere. Mark the active menu item with `aria-current`. Do not announce the countdown every second. Pair red "overdue" text with its words and icon. Check contrast of small grey text.

---

## 8. Implementation sequence

Each step needs an explicit instruction to start.

| Step | Work | Depends on | Done when |
|---|---|---|---|
| 0 | Branch from `origin/main` once the test fix is merged (or include it). Install declared dependencies. Get Figma variables, logo, arcs, and hover, loading, empty and mobile states. Settle D-1, D-2, D-8, D-10 | Owners | Lint runs; assets in hand |
| 1 | Admin tokens, fonts, shared primitives | Step 0 | Other portals visually unchanged |
| 2 | Shell: navigation list, sidebar, top bar, profile, drawer | Step 1 | All existing admin pages still reachable and usable; shell tests |
| 3 | Data layer: types, service, hook, formatter | Existing API | Loading, error, retry and success tested |
| 4 | Dashboard with real data: heading, *Add user*, Students, Enrolments (agreed label), panel states | Steps 2, 3; D-2 | No hard-coded or mixed-currency figure; tests |
| 5 | Backend increments B-1 to B-4 | Separate authorization, review | Contract tests; seeded reconciliation |
| 6 | Confirmed, Overdue, chart | Step 5; D-5, D-13 | Totals match payment records per currency |
| 7 | Recent activity | B-6 | Matches audit entries |
| 8 | Attention, approval, gauge, reminder panels | B-5, B-7 to B-13 and their decisions | One panel at a time |
| 9 | Responsive and accessibility pass; build to a scratch folder and compare | All shipped panels | Reviewed. `backend/public/app` untouched |

Steps 1 to 4 can start without backend changes. This is earlier than the plan, which puts the dashboard (M7) after M1 to M5 and the design system in "Track D": confirm the change (D-1).

---

## 9. Risks and outstanding decisions

### 9.1 Risks

| Level | Risk | Mitigation |
|---|---|---|
| High | Showing sample or unreliable figures as financial fact | Render only sourced values; never reuse `total_revenue` |
| High | "Pause" approval conflicts with current rules: overdue enrolments are **already blocked automatically** | Product, security and database decision before any UI (D-3) |
| High | Pause and stop controls on a job that sends messages | No controls until server behaviour, confirmation and audit exist |
| High | New sidebar hides working admin pages | D-8 before step 2 |
| Medium | Shell restyle affects every admin page, which have no tests | Add smoke tests first; check each page |
| Medium | Shared `Button`, `Card` and token changes leak into other portals | Scope to admin |
| Medium | Design built from screenshots only | Verify against Figma in step 0 |
| Medium | A build overwrites the committed live bundle | Build elsewhere; release separately |
| Medium | Many blocked figures and panels depend on schema that is only a draft or not designed | Deliver incrementally |
| Low | Lint cannot run locally; CI does not start (plan) | Install the plugin; record local results |

### 9.2 Decisions needed

| ID | Question | Recommendation | Plan |
|---|---|---|---|
| D-1 | Build the shell and partial dashboard now, ahead of M7? | Yes, steps 1 to 4 | Sequence, O-2 |
| D-2 | Panels without data: hide, or show "Not available yet"? | Hide in released builds | new |
| D-3 | Do access pauses need manual approval, when overdue access is blocked automatically today? | Keep current behaviour until M5 and installments are agreed | PD-6a, PD-14 |
| D-4 | Are offline payments, second-administrator approval and reminder controls in scope? | Defer each | PD-9, new |
| D-5 | Definitions: "Confirmed" period and currency; "Overdue"; "paid up" and "upcoming" | Successful payments, per currency, calendar month | PD-11, D-7 |
| D-6 | What are "active cohorts"? The design says 3, but its Cohorts frame shows one of three as archived | Define with cohort states | PD-2 |
| D-7 | Are the Payments badge (28) and the overdue student count the same figure? | Same source | new |
| D-8 | Where do Students, Payment Gateway, Schedule and Certificates go? | Keep a temporary group until replaced | PD-10 |
| D-9 | Is there a mobile app to download? | Omit the card until there is | new |
| D-10 | Menu items with no page: hidden or disabled? | Hidden | new |
| D-11 | *Add user*: go to Users or open a dialog on the dashboard? | Open the extracted dialog | new |
| D-12 | Source of the month in the greeting. The mock-up says November while other frames show December dates | The period returned with the figures | new |
| D-13 | Chart: meaning of W45 dark, W47 light, W48 and W49 hatched; which weeks show; how other currencies appear | Confirm with the designer | new |
| D-14 | #28 requires course and user counts; the design omits courses and users by role | Amend the issue or the design | PD-1 |
| D-15 | Money typeface: mono (cover rule) or as drawn? | Follow the frame, after confirmation | PD-1 |

The supplied screenshots include Enrolments, Notices and Audit Log screens, which the plan records as not listed on the Figma cover. Confirming these as approved frames would narrow PD-1.

---

## Appendix: checks run (2026-12-01)

| Check | Result |
|---|---|
| `tsc --noEmit` | Passed |
| Vitest | 15 files, 95 tests passed (React `act` warnings in output) |
| PHPUnit, default suite, 1 GB memory limit | 481 tests passed, 1 PHPUnit deprecation. At the default 128 MB the run stopped in `UploadHardeningTest` |
| Endpoint probe | A temporary test outside the repository, in-memory SQLite: source of section 5 |
| ESLint | **Not run**: `eslint-plugin-jsx-a11y` is declared but not installed |
| Frontend build, browser check, MySQL | **Not run** |

These results are from the inspected branch. The plan records that `main` alone has 8 failing backend tests, fixed by `f90a4a3`.
