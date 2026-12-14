# Performance review

Issue: [#105](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/105)

## Scope and conditions

Reviewed the admin, instructor and student dashboard/listing request paths, their query construction, route-level frontend splitting, and one production frontend build. The build ran from the repository root on Windows with Node/npm dependencies already installed, TypeScript compilation enabled, Vite 5.4.21, and production mode. It completed in 17.18 seconds after transforming 1,993 modules. The summary below is Vite's emitted bundle size, not a browser download or page-load measurement.

The worktree has no backend `vendor/`, `.env`, or configured application database. Consequently, endpoint latency, SQL query counts, query plans and representative data volume could not be measured here. The database findings below are a source-path audit; they do not claim a runtime N+1 test.

## Measurements

| Measurement | Result | Conditions / interpretation |
| --- | ---: | --- |
| Production build | 17.18 s | Vite output; local Windows environment, warm installed dependencies |
| Modules transformed | 1,993 | Vite build output |
| CSS entry | 108.00 kB raw / 18.27 kB gzip | Single emitted CSS asset |
| JavaScript entry | 111.01 kB raw / 29.31 kB gzip | `index-DuK9wk0Z.js` |
| React vendor chunk | 141.27 kB raw / 45.41 kB gzip | `react-vendor-CvSz1nqv.js` |
| Entry + React vendor JS | 252.28 kB raw / 74.72 kB gzip | Excludes route chunks, CSS, browser transfer headers and cache effects |
| Largest emitted page chunks | Landing page 33.48 kB; payment management 27.58 kB raw | Routes remain separately emitted; these are not part of the entry pair above |

The build also reported stale `baseline-browser-mapping` and `caniuse-lite` data. This is a maintenance signal, not evidence of slower application runtime.

## Dashboard and listing query review

| Path | Evidence | Finding |
| --- | --- | --- |
| Admin dashboard `GET /api/admin/metrics` | `AdminMetricsController` delegates grouped totals to `DashboardReports`; recent/top enrollment rows join users and courses and cap results at 10/5. The response is assembled in one endpoint for the dashboard. | No per-row relationship access was found in the reviewed path. Counts are aggregate queries; query count still needs runtime capture. |
| Instructor dashboard `GET /api/instructor/dashboard` | Course IDs are resolved once; summary values use aggregate queries; deadline rows use `withCount('submissions')`; grading rows eager-load assignment and user; lists are capped at five. | No N+1 pattern found in the inspected dashboard path. `nextSession` currently loads all matching sessions from the last six hours onward before selecting the first active one in PHP. This can grow with schedule history; see recommendation PERF-1. |
| Student course list `GET /api/student/courses` | Enrollment and course details are joined in one query; `CourseProgress::forStudent` receives the complete course ID set for a bulk progress calculation. | No per-course query loop found in the inspected path. Runtime scaling with unusually large enrolment counts remains unmeasured. |
| Admin course listing | `CourseController::adminIndex` eager-loads the instructor and paginates. | No N+1 pattern found in the inspected listing path. |

### Actionable finding

**PERF-1 — Bound instructor dashboard session lookup (medium).** `InstructorDashboardController::nextSession` materializes every scheduled/live session matching `scheduled_at >= now - 6 hours`, then scans in PHP for a session whose duration has not elapsed. Unlike the dashboard's other lists, this query has no result limit. Add a database-side bound/selection or a narrow, index-backed query after confirming the overlapping-session rule. Track under existing issue [#105](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/105) until a dedicated implementation issue is opened. Owner: Quality & Debt Lead to coordinate with the instructor backend owner. Acceptance: a query plan and query-count/latency comparison on a seeded schedule with many past and future sessions, plus regression coverage for an already-running session.

No other N+1 finding was confirmed by the source review. That is a bounded conclusion about the named paths, not a claim about every endpoint.

## Frontend loading and rendering review

- `src/App.tsx` lazy-loads the public, student, instructor and admin page modules behind `Suspense`; production output contains route-specific chunks.
- Build output shows the shared entry and React vendor chunks total 252.28 kB raw (74.72 kB gzip), with the CSS at 108.00 kB raw (18.27 kB gzip). This confirms that the page modules are split, but does not establish first-route network transfer because shared chunks, preloads, compression at the server and browser cache were not measured in a browser.
- No React Profiler recording or browser network trace was available. Unnecessary re-renders and request over-fetching therefore remain unmeasured; no code change is recommended solely from source impressions.

## Follow-up needed for a full runtime profile

Run the admin, instructor and student dashboard/list routes against the same seeded database, with SQL query logging enabled and cold/warm requests recorded. Capture SQL count, duplicate query signatures, p50/p95 latency, row counts and `EXPLAIN` plans. Use React Profiler and browser network traces on the same set of dashboard pages. Record database engine/version, fixture sizes, Node/browser versions, cache state and command/tool versions alongside the results. The current report supplies the build measurement and source-path evidence but leaves these runtime checks outstanding.
