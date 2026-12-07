# Phase 3: Admin Dashboard Frontend Implementation

**Date:** 2026-12-01
**Status:** Implemented and checked locally. **Uncommitted, unstaged, not pushed, not built, not deployed**
**Base:** branch `fix/m0-enrollment-pricing-tests` at `f90a4a3`
**Design:** frame *Admin / Dashboard* (node `113-541`), from supplied screenshots. The Figma file itself was **not** opened: the connector is not authorized
**Preceded by:** [Discovery report](PHASE_3_ADMIN_DASHBOARD_FRONTEND_DISCOVERY.md) (dependency IDs B-n below come from its section 6)

Phase 2 release blockers are tracked separately. Completing this UI work does **not** authorize a production release.

## Summary

- `/admin` and the admin shell (sidebar, top bar, mobile menu) are rebuilt to follow the design. One route was added (`/admin/users/:id`, inside the existing admin guard); none was removed, and permissions are unchanged.
- A second pass built the **Users** list, a **User detail** page and the **Courses** list (shown as *Cohorts & courses*), and restyled the shared admin page heading so older pages match the new shell (see section 10).
- **Students** and **Enrolments** show real figures. **Confirmed** and **Overdue** say "Not available yet".
- The six panels below the cards and the weekly chart are **not** built: none has a data source. Neither are the *Enrolments*, *Notices* and *Audit log* screens, for the same reason.
- Frontend only. No backend, database or dependency change.
- 96 focused tests (including the 18 existing route-guard tests), the type check and a browser check against a throwaway local database passed.

### Visible changes to review before merging

| Change | Detail |
|---|---|
| Removed from the dashboard | *Published courses* card, *Top Courses*, *Recent Enrollments* and the monthly enrolment trend. These showed real data but are not in the design. The API still returns it |
| Also removed | Hard-coded "+18% vs last cohort" and "Live sync", and the actions that did nothing (*Last 6 months*, *Export data*, *View all*, *Generate report*) |
| Every admin page | The new sidebar, top bar and panel background wrap all admin pages |
| Sidebar | Six designed items have no page and are shown disabled with "Soon". Existing pages missing from the design are grouped under *Manage* |
| Conflict with issue #28 | That issue asks for user and course counts together; the design has no courses card |

## 1. Components implemented

| File | Change | Purpose |
|---|---|---|
| [Dashboard.tsx](../../src/pages/admin/Dashboard.tsx) | Rewritten | Heading, greeting, *Add user*, error notice, four statistic cards. Same `AdminDashboard` export |
| [AdminLayout.tsx](../../src/components/layouts/AdminLayout.tsx) | Rewritten | Shell grid, drawer state, sign-out, admin fonts |
| [AdminSidebar.tsx](../../src/components/layouts/AdminSidebar.tsx) | Rewritten | Logo, grouped navigation, active marker, disabled items, *Log out* |
| [AdminHeader.tsx](../../src/components/layouts/AdminHeader.tsx) | Rewritten | Menu button, search, profile |
| [adminNavigation.ts](../../src/components/layouts/adminNavigation.ts) | New | One navigation list for desktop and mobile |
| [AdminMobileDrawer.tsx](../../src/components/layouts/AdminMobileDrawer.tsx) | New | Slide-over menu: focus trap, Escape, focus return, scroll lock |
| [AdminSearch.tsx](../../src/components/admin/AdminSearch.tsx) | New | User search with Ctrl K or ⌘K and keyboard selection |
| [AdminProfileMenu.tsx](../../src/components/admin/AdminProfileMenu.tsx) | New | Avatar (initials if missing or broken), name, email, *Help center*, *Log out* |
| [StatCard.tsx](../../src/components/admin/StatCard.tsx) | New | Loading, ready, error and unavailable states; featured style |
| [AdminErrorNotice.tsx](../../src/components/admin/AdminErrorNotice.tsx) | New | Error message with *Try again* |
| [useAdminMetrics.ts](../../src/hooks/useAdminMetrics.ts) | Rewritten | Typed states, retry, ignores late responses, readable errors |
| [useUserSearch.ts](../../src/hooks/useUserSearch.ts) | New | Waits 300 ms after typing, needs 2 characters, cancels stale requests |
| [UserManagement.tsx](../../src/pages/admin/UserManagement.tsx) | Rewritten | Users list (section 10). Still reads `?search=` and `?add=user` |
| [UserDetail.tsx](../../src/pages/admin/UserDetail.tsx) | New | One account: profile, enrolments, edit, delete |
| [CourseManagement.tsx](../../src/pages/admin/CourseManagement.tsx) | Rewritten | Courses list |
| [AdminPageHeader.tsx](../../src/components/admin/AdminPageHeader.tsx) | Restyled | Flat heading, subtitle, actions. The `eyebrow` prop and glass panel were removed, so Students, Payments, Schedule, Certificates and course form headings change |
| [UserFormModal.tsx](../../src/components/admin/UserFormModal.tsx) | New | Create/edit form moved out of the old Users page |
| [Avatar](../../src/components/admin/Avatar.tsx), [StatusChip](../../src/components/admin/StatusChip.tsx), [FilterTabs](../../src/components/admin/FilterTabs.tsx), [Pagination](../../src/components/admin/Pagination.tsx), [adminButtonStyles](../../src/components/admin/adminButtonStyles.ts), [userDisplay](../../src/components/admin/userDisplay.ts) | New | Shared pieces for the three screens |
| [useAdminUsers](../../src/hooks/useAdminUsers.ts), [useAdminUserDetail](../../src/hooks/useAdminUserDetail.ts), [useAdminCourses](../../src/hooks/useAdminCourses.ts) | New | Typed loading, error and ready states with retry |
| [App.tsx](../../src/App.tsx) | One route | `/admin/users/:id` |
| [tailwind.config.js](../../tailwind.config.js) | Added only | `admin.panel`, `admin.navy`, `font-admin`, `font-admin-mono` |

Design notes:

- The logo is the image supplied by the project owner, saved as [skilltech-cohort-logo.png](../../src/assets/skilltech-cohort-logo.png) (cropped of its white margins, 31 KB) and shown in the sidebar and mobile menu. It has a white background, so it is blended into the panel colour; a transparent or SVG version would be cleaner. The card arcs are drawn in SVG, because that asset has not been exported.
- Colours were sampled from screenshots. Confirm them against the Figma variables.
- Nunito Sans and Geist Mono load from Google Fonts when the admin shell opens, so other portals and the HTML templates are untouched.
- The wave emoji in the greeting is part of the design's text. All interface icons are from `lucide-react`.
- The structure is flatter than the discovery proposal: no separate service, type file or panel folders until more panels need them.

## 2. Existing components reused

| Reused | Used for |
|---|---|
| [AdminRoute](../../src/components/auth/AdminRoute.tsx) | Access control, unchanged |
| [useAuth](../../src/hooks/useAuth.ts) and [authStore](../../src/store/authStore.ts) | Name, email, avatar, sign-out |
| [apiClient](../../src/services/apiClient.ts) | Both API calls |
| [apiErrorMessage](../../src/lib/apiError.ts) | Server error messages |
| Create-user form in [UserManagement](../../src/pages/admin/UserManagement.tsx) | *Add user*, including administrator invitations |
| React Router, `lucide-react`, `clsx`, existing colour tokens | Navigation, icons, styling |

`Button`, `Card` and `AnimatedMetricCard` were not used: their shadows and hover lift do not match the design, and changing them would affect other portals. [App.tsx](../../src/App.tsx) gained only the user-detail route (section 10).

## 3. API integrations

No endpoint was added or changed.

| Endpoint | Used by | Notes |
|---|---|---|
| `GET /api/admin/metrics` | Dashboard | Reads `total_students` and `total_enrollments` only |
| `GET /api/users?search=` | Top-bar search | Matches `name` and `email`. Returns every match; the box shows six |
| `GET /api/user` (existing auth store) | Greeting, profile | No new call |
| `POST /api/logout` (existing sign-out) | *Log out* | Goes to `/login`, as before |
| `GET /api/users` | Users list | Unpaginated; filtering, counts and paging are done in the browser |
| `POST /api/users`, `PUT /api/users/{id}` | Add / edit user | Existing form, unchanged requests |
| `GET /api/users/{id}`, `DELETE /api/users/{id}` | User detail | Delete asks for confirmation and is hidden on the signed-in administrator's own account |
| `GET /api/users/{id}/enrollments` | User detail | Students only. Returns course id, payment status and date |
| `GET /api/admin/courses` | Courses list; course names on User detail | Returns every course |
| `DELETE /api/courses/{id}` | Courses list | Confirmation first; the server's reason is shown if refused |

## 4. Metrics displayed and their data sources

| Card | Source | What it counts | Link |
|---|---|---|---|
| Students | `metrics.total_students` | Every student account, including suspended and never enrolled | `/admin/students` |
| Enrolments | `metrics.total_enrollments` | All except failed, including part-paid. Deliberately not called "active" | None |

The greeting adds "Current totals as of …". That is the time the browser received the figures, not a reporting period: the endpoint returns all-time totals.

| Situation | Card shows |
|---|---|
| Loading | Placeholder, no number |
| Real zero | `0`, "No student accounts yet" or "No enrolments yet" |
| Request failed, or response not understood | "—", "Couldn't load this figure", and *Try again* above the cards |
| Count missing or invalid | "Not available yet" |

## 5. Unsupported metrics intentionally omitted

| Design element | Treatment | Reason | Dependency |
|---|---|---|---|
| Confirmed amount and monthly change | **Built 2026-12-07** from `GET /api/admin/payments` totals for this and last month, one line per currency, change shown for the biggest currency. Payments are counted by the day they were *started* (the API filters on `created_at`), not confirmed; `total_revenue` is still ignored | Exact confirmation date would need B-2 | B-2 |
| Overdue amount and students | **Built 2026-12-07** from `GET /api/admin/payments/outstanding`: amount per currency and the number of *enrolments* past their payment deadline. "Students" and "paused" are not shown (no student count or pause state). This is the enrolment-level figure, so it can differ from the installments list | B-8 |
| "9 joined this week" | Omitted | No weekly count | B-3 |
| "3 active cohorts" | Omitted | Cohorts do not exist | B-5 |
| Collections by week | **Built 2026-12-07**: seven weeks, one payments-totals request each, in the currency with the most money (others noted, not drawn). This week's bar is hatched. Counted by start date, as above | B-2 for confirmation date | B-2 |
| Waiting for you | Panel kept in the design's position, saying there is no approval step (2026-12-07); no number or button | No approval process. Overdue access is blocked automatically, so it is not presented as pending approval | B-8 |
| Needs attention | **Partly built 2026-12-07**: only the two items with a source (overdue installments, payment records needing a check), the same checks as the header bell. Offline payments, instructor assignments, enrolments with no plan, announcement drafts and role changes are not shown | B-5, B-7, B-9, B-10, B-11 |
| Recent activity | **Built 2026-12-07** from `GET /api/admin/audit-logs` (newest five): who, what, category chip, time. Names are emails as recorded; there are no avatars. The *Audit log* button is omitted because that page does not exist | Audit log page |
| Cohort payments | Panel kept in position, saying "Not available yet" (2026-12-07); no gauge or figure | No cohorts or installment plans | B-5, B-7 |
| Next reminder run | Navy panel kept in position, saying nothing is scheduled (2026-12-07); no countdown or controls | No scheduled reminder job | B-13 |
| Export report | Omitted | No endpoint or definition | B-14 |
| Payments badge "28" | Omitted | No source | B-1 |
| Mobile app card | Omitted | No mobile app found in the repository | Product decision |
| Messages | Omitted (decided 2026-12-01: no placeholder controls) | No such feature | B-12 |
| Notifications | Bell added 2026-12-07 showing live alerts (overdue installments, payment records needing a check) read from the payments API. No stored notifications, read state or delivery | Stored notifications need #7 | B-12 |
| Search payments | Box says "Search users" | No payment search | B-14 |
| Enrolments, Notices, Audit log screens | Not built; sidebar items stay disabled | No enrolment list endpoint (`GET /api/enrollments` is empty), no notices or audit read API | B-4, B-6, B-9 |
| Users: Cohort and Payment columns and filters, *Import CSV* | Omitted | No cohorts; no per-user payment summary; no import endpoint | B-5, B-1 |
| User detail: outstanding balance, restriction, notices, audit trail, extra tabs | Omitted | No source for any of them | B-1, B-6, B-8 |
| Courses: cohort cards, enrolment counts | Omitted | No cohorts. `courses.enrollment_count` is never maintained, so it is not shown | B-5 |

Recharts remains unused; the chart can use it once weekly figures exist. Arrows appear only on cards with a page to open. *Confirmed* links to Payments; see issue 1 in section 9.

## 6. Responsive behaviour

Measured in headless Microsoft Edge. Mobile and tablet designs were not supplied, so layouts below desktop are our own.

| Window width | Navigation | Statistic cards | Content width |
|---|---|---|---|
| 1440 px | 236 px sidebar | 4 across | 1100 px |
| 1280 px | Sidebar | 4 across | 940 px |
| 1024 px | Sidebar | 2 × 2 | 684 px |
| 768 px | Drawer | 2 × 2 | 712 px |
| 390 px | Drawer | 1 column | 358 px |
| 320 px | Drawer | 1 column | 288 px |

- On the dashboard, at all six widths: nothing extended past the content panel or top bar, and no card text was clipped. No sidebar label was cut off.
- Below 640 px the shortcut-key hint is hidden. Below 768 px the profile shows the avatar only. The search field stays.
- The drawer opens with focus on *Close menu*, locks page scrolling, and closes on Escape, on following a link, and when the window widens past 1024 px.

**Users, User detail and Courses** were checked at 1440 and 390 px: nothing extends past the content panel; tables scroll inside their card on phones; the Users search spans the full width on phones. **Other admin pages** (Students, Payments, Schedule, Certificates, Payment Gateway) were first opened at 1440, 1024 and 390 px, and Students, Payments, Schedule and Certificates again at 1440 and 390 px after the heading restyle. Only **Students at 390 px** had content past the panel edge: the role menu and row buttons are cut off. By the old layout's CSS the available width was the same 358 px, so this appears to predate the change; the old version was not rendered to confirm it. Students' layout was not changed.

## 7. Tests executed and results

After the second pass all eight files above were run together (96 tests, about 25 seconds) and passed, as did `tsc --noEmit`. Under that load two AdminSearch tests asserted on navigation before it had finished and failed once; they passed alone, and were changed to wait for the navigation.

| Test file | Tests | Covers | Result |
|---|---|---|---|
| [Dashboard.test.tsx](../../src/__tests__/pages/admin/Dashboard.test.tsx) | 9 | Loading, figures, greeting, zero, missing figure, failure and retry, links, revenue never shown | Passed |
| [AdminShell.test.tsx](../../src/__tests__/components/layouts/AdminShell.test.tsx) | 27 | Links, disabled items, active state, profile, sign-out, drawer, access by role | Passed |
| [AdminSearch.test.tsx](../../src/__tests__/components/admin/AdminSearch.test.tsx) | 8 | Shortcut, minimum length, request, selection, empty and failed search | Passed |
| [UserManagementLinks.test.tsx](../../src/__tests__/pages/admin/UserManagementLinks.test.tsx) | 3 | `?search=`, `?add=user`, neither | Passed |
| [UserManagement.test.tsx](../../src/__tests__/pages/admin/UserManagement.test.tsx) | 10 | Loading, counts, filters, paging, failure and retry, empty states, Add user | Passed |
| [UserDetail.test.tsx](../../src/__tests__/pages/admin/UserDetail.test.tsx) | 12 | Profile, enrolments with course names, not-found, partial failure, edit keeps bio, delete flows, own account | Passed |
| [CourseManagement.test.tsx](../../src/__tests__/pages/admin/CourseManagement.test.tsx) | 9 | Listing, paginated reply, filters, errors, delete flows | Passed |
| [RouteGuards.test.tsx](../../src/__tests__/components/auth/RouteGuards.test.tsx) (existing) | 18 | Route guards | Passed |

| Other check | Result |
|---|---|
| `tsc --noEmit` | Passed |
| `git diff --check` | Passed |
| Browser check | Passed, apart from the Students page finding in section 6 |

**Browser check setup:** Vite development server and a second local Laravel server, using a temporary SQLite database with made-up accounts (9 students, 6 enrolments), with mail captured in memory. Verified: signed-out redirect, sign-in, both figures, search through to Users, *Add user*, profile menu, drawer, a blocked metrics request followed by *Try again*, and sign-out. No console errors and no HTTP responses of 400 or above. It found two layout faults, truncated sidebar labels and narrower content on phones; both were fixed and the check rerun.

**Second browser check** (Users, User detail, Courses, older pages): same setup with the local-only demo seeder (52 accounts, 5 courses). Verified: counts and paging, role and text filters, opening an account from the list, edit form prefilled, missing account, an instructor account, a blocked request followed by *Try again*, and no console errors. The only HTTP error was the deliberate request for a missing account.

**Not run:** full frontend suite after the change (it passed, 95 tests, before it), backend tests (no backend file changed), ESLint (`eslint-plugin-jsx-a11y` is declared but not installed), production build, MySQL, Firefox, Safari, physical devices, screen reader, any deployed server.

## 8. Remaining backend dependencies

Nothing below was built. Each needs its own authorization; payment, restriction and permission changes are `qd-required`.

| Priority | Needed | Unblocks | ID |
|---|---|---|---|
| 1 | Collected, outstanding and overdue totals per currency, for a period | Confirmed, Overdue | B-1 |
| 1 | Payment confirmation date; monthly and weekly totals | Monthly change, chart | B-2 |
| 2 | New students per week | Students card detail | B-3 |
| 2 | Enrolment status | An "active" enrolment figure | B-4 |
| 2 | User search limit, pagination and `full_name` matching | Search | B-14 |
| 3 | Audit read API and wider events | Recent activity, *Audit log* | B-6 |
| 4 | Cohorts, installment plans, approvals, offline payments, role approval, announcements, notifications, reminders, report export | Remaining panels, menu items and actions | B-5, B-7 to B-14 |

## 9. Outstanding issues

| # | Issue | Next step |
|---|---|---|
| 1 | The Payments page's "Settled revenue" mixes payment statuses and currencies (plan defect E-02), and *Confirmed* links there | Fix that page, or remove the link |
| 2 | The live site serves the committed bundle in `backend/public/app`, which was not rebuilt. These changes will not appear there | Build and release separately, after review |
| 3 | Figma not verified: card arcs, colour variables, hover and focus states, mobile layouts | Authorize the connector or export the assets; design review |
| 4 | Sign-out and expired sessions send administrators to `/login`, not `/admin-login` (E-09). Existing behaviour kept | Separate fix |
| 5 | Students page overflows on phones (section 6) | Separate page work |
| 6 | Search matches only `name` and `email` and is unpaginated | Backend (B-14) |
| 7 | Students, Payments, Schedule, Certificates and Payment Gateway keep their old bodies under the new heading, and use the undefined class `text-text-light` | Restyle page by page |
| 12 | Users counts and paging depend on the unpaginated `GET /api/users`; it will not scale to many thousands of accounts | Backend pagination (B-14) |
| 13 | Endpoints exist to deactivate and reactivate an account, but no screen offers them | Product decision |
| 14 | Editing a user used to send an empty bio, wiping the saved one. The form now starts from the saved bio | Behaviour change to review |
| 8 | Admin fonts load at runtime, so text may reflow once on first visit and falls back to Inter if Google Fonts is blocked | Add to the HTML templates when other portals can be checked |
| 9 | Tests print React `act()` warnings. Likely cause: two versions of `@testing-library/dom` are installed (10.4.1 and 9.3.4) | Align the test dependencies |
| 10 | The development `index.html` disables zoom (`user-scalable=no`). The served Blade page does not | Separate fix |
| 11 | Open decisions: disabled versus hidden menu items; where *Manage* pages belong; the issue #28 conflict; definitions of "Confirmed" and "Overdue" | Product owner (discovery report, section 9) |

## 10. Second pass: Users, User detail and Courses

Built from the supplied design images, using only data the API already returns.

- **Users** (`/admin/users`): role tabs with counts, name/email search, status filter, table of avatar, name, email, role, enrolment, joined date and account status, with *Manage* opening the account. Ten per page. Counts appear only once loaded. Delete and edit moved to the detail page.
- **User detail** (`/admin/users/:id`): breadcrumb, large avatar, role and status, *Edit profile* and *Delete user*, an Enrolments card (course title, date, payment status) and a Profile card (phone, joined, bio). Enrolments are loaded for students only and fail separately from the account.
- **Courses** (*Cohorts & courses*): title and summary, instructor, duration, price in the course's own currency, status, and Edit / Curriculum / Delete. The page is titled "Courses" because cohorts do not exist.
- **Account status wording:** *Active*, *Pending* (student without an active enrolment) and *Suspended*. Payment wording: *Paid in full*, *Balance due*, *Failed*.
- Nothing was committed, staged, built or deployed, and no backend file changed.

## Working tree

`src/services/assignments.ts` had an uncommitted whitespace change before this work and was left alone. Leave it, and other unrelated untracked files, out of any commit for this task.
