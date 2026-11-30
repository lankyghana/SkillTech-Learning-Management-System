# Architecture Review and Decision Records

**Work item:** QD-02 — Architecture review (Member 3)  
**Date:** 29 November 2026  
**Status:** Accepted — implementation programme baseline  
**Reviewer:** Member 3  
**Approval recorded by role:** Modernization Leads — agreed 29 November 2026; Configuration Manager — agreed 29 November 2026. Sign-off is recorded by role because the programme role allocation names roles, not individuals, and no approver identities are stored in this repository.

This document is the authoritative record of architectural decisions that the implementation programme depends on. It closes the open questions identified in QD-02 and in the complexity evidence in [`../software-evolution-research/lehman-laws/INCREASING_COMPLEXITY.md`](../software-evolution-research/lehman-laws/INCREASING_COMPLEXITY.md), items 5 and 6. Later work must follow these decisions; any change requires a new decision record that supersedes the relevant ADR below.

## Review basis and limits

The role-allocation PDF referenced by the programme is not present in this repository. This review therefore uses the QD-02 brief supplied with the work item, the existing architecture and deployment documentation, and the implemented configuration in the repository. The following evidence was reviewed:

- [`ARCHITECTURE.md`](./ARCHITECTURE.md), [`DEPLOYMENT.md`](./DEPLOYMENT.md), [`RBAC.md`](./RBAC.md), [`../README_MONOREPO.md`](../README_MONOREPO.md), and the ingested requirements in [`../knowledge/PRD_ingested.md`](../knowledge/PRD_ingested.md).
- Frontend build configuration: [`../package.json`](../package.json), [`../vite.config.ts`](../vite.config.ts), [`../tailwind.config.js`](../tailwind.config.js), [`../postcss.config.js`](../postcss.config.js), and [`../tsconfig.json`](../tsconfig.json).
- Backend build and serving configuration: [`../backend/package.json`](../backend/package.json), [`../backend/vite.config.js`](../backend/vite.config.js), [`../backend/resources/views/app.blade.php`](../backend/resources/views/app.blade.php), [`../backend/routes/web.php`](../backend/routes/web.php), [`../backend/composer.json`](../backend/composer.json), and [`../.cpanel.yml`](../.cpanel.yml).
- CI/CD: [`../.github/workflows/ci.yml`](../.github/workflows/ci.yml) and [`../.github/workflows/deploy.yml`](../.github/workflows/deploy.yml).
- Payment and restriction code: `backend/app/Support/Payments/*`, `backend/app/Http/Middleware/*`, `backend/app/Http/Controllers/Api/PaymentController.php`, `backend/app/Http/Controllers/Api/WebhookController.php`, `backend/routes/api.php`, `backend/bootstrap/app.php`, and `backend/config/rbac.php`.
- Complexity evidence: [`../software-evolution-research/lehman-laws/INCREASING_COMPLEXITY.md`](../software-evolution-research/lehman-laws/INCREASING_COMPLEXITY.md), especially items 5 and 6, which identify the two frontend toolchains, the committed compiled SPA, duplicated cross-cutting rules, and the payment strategy as both necessary structure and accumulated complexity.

## Architecture review findings

### Three-tier shape is sound but the boundary must be explicit

The implemented system is a React SPA, a Laravel 12 API, and a persistence/external-services tier. The SPA is presented to the browser by Laravel in the current hosting arrangement, but it remains a separate presentation tier: it does not own business rules or persistence. Laravel owns authentication (Sanctum), authorization, pricing, payment state, installment eligibility, enrollment restrictions, and external Paystack/email calls.

This is consistent with the requirements trace in [`../knowledge/PRD_ingested.md`](../knowledge/PRD_ingested.md) and with the partial-payment ambiguity recorded there: business rules must remain server-authoritative because partial payments are still being specified.

### Frontend toolchain and hosting are duplicated

Evidence:

- The root SPA uses React 18, TypeScript, Vite 5, Tailwind 3 via PostCSS, strict `tsc`, Vitest, and a root lockfile: [`../package.json`](../package.json):6-53, [`../vite.config.ts`](../vite.config.ts):24-77.
- The build writes to `backend/public/app` with base `/app/` and a custom manifest: [`../vite.config.ts`](../vite.config.ts):25-33.
- The backend package uses Vite 7, Tailwind 4 CSS-first, and `laravel-vite-plugin`, has no lockfile, and builds only `resources/css/app.css` and `resources/js/app.js`: [`../backend/package.json`](../backend/package.json):5-16, [`../backend/vite.config.js`](../backend/vite.config.js):5-12.
- The real SPA shell reads `backend/public/app/manifest.json`, not `@vite`: [`../backend/resources/views/app.blade.php`](../backend/resources/views/app.blade.php):16-45. The `@vite` directive is used only by `welcome.blade.php`, which has no application route.
- `composer setup` runs `npm install && npm run build` inside `backend/`, so it does not build the application SPA: [`../backend/composer.json`](../backend/composer.json):36-44.
- Vercel/static deployment is documented with output `dist`, and [`../.github/workflows/deploy.yml`](../.github/workflows/deploy.yml):25-38 builds then deploys to Vercel. The build no longer produces `dist`.
- The active cPanel path copies the committed `backend/public/app` and explicitly does not build on the server: [`../.cpanel.yml`](../.cpanel.yml):10-17.

Two toolchains and two deployment paths therefore describe the same product differently. This is the complexity item 5 in the Lehman evidence and must be resolved by decision, not by leaving both options live.

### Compiled SPA output is currently a source of truth

`backend/public/app` is tracked in Git (75 files at review time), is not ignored by either `.gitignore`, and is refreshed in the same commits as application source. `vite.config.ts` uses `emptyOutDir: true`, so stale hashed chunks are removed locally but can survive in a commit if the rebuild is skipped. The committed build is therefore a second, manually maintained artifact that can drift from `src/`; this is complexity item 5 and part of item 6 in the Lehman evidence.

### Payment strategy is a useful seam but is incomplete

`PaymentGatewayContract` exposes only `initialize()` and `verify()`: [`../backend/app/Support/Payments/PaymentGatewayContract.php`](../backend/app/Support/Payments/PaymentGatewayContract.php):5-20. `GatewayManager` is the single hard-coded factory: [`../backend/app/Support/Payments/GatewayManager.php`](../backend/app/Support/Payments/GatewayManager.php):14-23. Paystack is implemented; Bulkclix throws from both methods and is rejected by the admin API. Webhook verification lives in `WebhookController` and is Paystack-specific, while verification and fulfillment logic is duplicated between the callback and webhook paths.

The strategy pattern is the right containment boundary, but it is not yet sufficient for a second provider or for webhook-driven installment settlement. It must be completed without moving provider-specific logic back into controllers.

### Middleware chain is fit for coarse restrictions, not for the whole installment model

Named middleware and the RBAC matrix are strong: aliases are registered in [`../backend/bootstrap/app.php`](../backend/bootstrap/app.php):28-36, public/protected routes are enumerated in `backend/config/rbac.php`, and `RbacMatrixTest` fails on route/matrix drift. Enrollment status, course start, and outstanding-balance restrictions are enforced server-side with machine-readable error codes.

Gaps for the installment and restriction work:

- Balance-restriction logic is duplicated in `EnsureEnrollmentBalanceCleared` and `EnsureSessionEnrollmentBalanceCleared`.
- Student course dashboard is behind `course.started` but not `course.balance`, while resources and sessions carry both: `backend/routes/api.php`:78-95.
- There is no installment plan, schedule, sequence, or per-installment due date; only one `payment_deadline` and `balance_due` on the enrollment.
- Payment and enrollment authorization is split between middleware, inline `isAdmin()` checks, and controller queries; there are no Payment/Enrollment policies.
- The frontend handles `PENDING_PAYMENT_EXISTS`, which the backend does not emit.

The chain should remain the outer gate, but installment eligibility and per-enrollment ownership need one shared server-side access service rather than more duplicated middleware.

## Decision records

### ADR-001 — Keep the three-tier boundary and make Laravel authoritative

**Decision.** Retain the React SPA → Laravel API → data/external-services architecture. The SPA is presentation only. Laravel is the sole authority for authentication, RBAC, enrollment access, course/pricing data, payment state, installment schedules, and external service integration. No business rule, restriction, or amount may be enforced only in the browser.

**Rationale.** The Laravel tier already owns the security and payment invariants, including backend-authoritative amounts and a test-guarded RBAC matrix. The ingested requirements leave partial payments ambiguous, so the rule engine must remain in one server-side place. Keeping the boundary also avoids reintroducing the BaaS/data layer that was deliberately removed during earlier evolution.

**Consequences.** Installment work will add backend domain model, migrations, services, and tests before UI work. Frontend changes consume server-provided state and error codes. Direct client-to-database or client-to-gateway settlement designs are rejected.

**Status.** Accepted.

### ADR-002 — Root Vite 5 / Tailwind 3 is the single frontend toolchain

**Decision.** The root React/TypeScript toolchain is canonical: Vite 5, Tailwind 3 with PostCSS, strict TypeScript, Vitest, and the root `package-lock.json`. The backend Vite 7 / Tailwind 4 / `laravel-vite-plugin` toolchain is retired as an application build tool. `npm run build` means the root command only. `composer setup` must stop invoking a second frontend build.

**Rationale.** Only the root toolchain builds the SPA, has a lockfile, has type/lint/test configuration, and produces the manifest consumed by `app.blade.php`. The backend toolchain builds welcome-page assets that no application route renders and has no lockfile. Keeping both is accidental complexity and makes CI, dependency updates, and onboarding ambiguous.

**Consequences.** `backend/package.json`, `backend/vite.config.js`, and the welcome-only CSS/JS inputs are removed or reduced to static non-build assets in a dedicated cleanup change. `backend/composer.json` setup/dev scripts are corrected. Documentation must name one install/build command and one Node version. The root lockfile is the only npm source of truth.

**Rejected alternative.** Migrating the SPA to Vite 7 / Tailwind 4: this would require a backend lockfile, Node runtime upgrades in CI, a Tailwind 3→4 theme migration, and new manifest wiring, with no application benefit at this stage.

**Status.** Accepted.

### ADR-003 — One deployment model: Laravel-served SPA at a single origin

**Decision.** The application is deployed as one Laravel application that serves the SPA shell, hashed assets under `/app/`, and `/api/*` from the same origin. cPanel/shared hosting is the current concrete target, but the decision is the single-origin model rather than the hosting vendor. The standalone Vercel/static SPA deployment is retired; the Vercel workflow and `dist`-based documentation are removed or disabled.

**Rationale.** `vite.config.ts` already targets `/app/` and `backend/public/app`; `app.blade.php` and `routes/web.php` already implement the shell and SPA fallback; the frontend defaults to same-origin API calls with credentials; and Laravel provides the PHP runtime, queues, migrations, webhooks, and server-side restrictions that a static host cannot. The Vercel path is stale and would produce an empty `dist` with no documented SPA rewrite or CORS/session alignment.

**Consequences.** Deployment documentation describes only single-origin deployment. `.github/workflows/deploy.yml` no longer deploys a separate static frontend. `DEPLOYPATH` is supplied from a deployment secret/environment variable rather than a hard-coded placeholder. Any future move to a managed Laravel host must preserve the same origin and `/app/` asset contract.

**Status.** Accepted.

### ADR-004 — Compiled SPA output is not committed

**Decision.** `backend/public/app/` is a generated deployment artifact and is removed from Git tracking. It must be ignored by `.gitignore`. CI builds it from `src/` with the root toolchain and publishes the built artifact to the deployment target. Feature commits contain source and tests only; they do not contain hashed chunks, generated `index.html`, or `manifest.json`.

**Rationale.** A committed build is a second source of truth that must be regenerated and staged by hand. `emptyOutDir` means partial manual updates can leave stale chunks. The Lehman evidence explicitly records the committed compiled SPA as complexity that must be kept in step with source. A CI-built artifact gives one reproducible build and removes artifact drift.

**Consequences.** A dedicated transition change must first make CI/deployment produce and ship the artifact, then remove the tracked output and add ignore rules in the same release so deployment is not interrupted. Local Laravel serving requires `npm run build` before first use. Rollback uses a released source revision plus its CI artifact, not a rollback commit of stale bundles. The cPanel deployment script must consume the built artifact instead of copying it from the repository checkout.

**Rejected alternative.** Continue committing `backend/public/app` because cPanel currently copies it. This was rejected because it preserves the drift risk and leaves the deployment path dependent on a manual build step.

**Status.** Accepted.

### ADR-005 — Keep the gateway strategy; complete it before adding installment providers

**Decision.** Retain `PaymentGatewayContract` and `GatewayManager` as the only payment-provider seam. Paystack remains the sole enabled production gateway. Bulkclix remains disabled until it implements the full contract, including webhook verification. Webhook parsing/verification and payment verification are moved behind the gateway seam; a shared application service performs verification, idempotency, and fulfillment so callback and webhook paths cannot diverge. Installment scheduling is domain logic in Laravel and is independent of the gateway.

**Rationale.** The strategy pattern already contains provider coupling in two classes and was identified as a deliberate complexity-containment measure. Replacing it with controller conditionals would increase coupling. However, the contract currently omits webhooks, the webhook controller is Paystack-specific, and verification/fulfillment is duplicated; extending the domain without closing those seams would multiply the duplication.

**Consequences.** New gateway capabilities are added to the contract or a companion capability interface, not to `PaymentController`. All charge amounts originate in Laravel and are reconciled in minor units. Returned webhook events must be normalized before reaching fulfillment. Installment changes add plan/schedule state and tests without enabling a new provider. Gateway settings must have one documented source of truth (database settings with env fallback) and must not require ad hoc `.env` rewriting during normal operation.

**Status.** Accepted.

### ADR-006 — Keep named middleware as the outer gate; centralize installment restrictions in one server-side service

**Decision.** Continue using named middleware and the RBAC matrix for coarse role, active-enrollment, course-start, and balance restrictions. Consolidate the duplicated balance logic into one shared enrollment-access service used by a single middleware alias (with session resolution as a parameter). All student content routes, including the course dashboard, use the same restriction set. Per-installment eligibility, ownership, and access locking are decided by that service and supporting policies in Laravel; the frontend only renders server responses and error codes.

**Rationale.** The current chain is test-guarded and gives consistent machine-readable errors, so replacing it would discard working structure. But two balance middleware classes and uneven route coverage would make installment rules diverge by endpoint. Role checks alone are insufficient because access depends on enrollment and plan state, not just the user's role.

**Consequences.** New routes must remain in `config/rbac.php` or `RbacMatrixTest` will fail. Restriction behavior changes require shared service/policy tests plus route-level tests for dashboard, resources, and sessions. Client-side gating may improve UX but is never an authorization control. Any installment plan that changes access must be expressed as server state consumed by the shared service.

**Status.** Accepted.

## Decision summary

| Question | Decision |
|---|---|
| Overall architecture | Three tiers retained; Laravel is authoritative for all business rules. |
| Frontend toolchain | Root Vite 5 / Tailwind 3 / strict TypeScript only; backend frontend toolchain retired. |
| Frontend hosting | Single-origin Laravel-served SPA under `/app/`; Vercel/static path retired. |
| Compiled SPA in Git | No; CI-generated artifact, removed from tracking in a coordinated transition. |
| Payment strategy | Keep and complete the strategy seam; installments are backend domain logic; no new provider in this work. |
| Middleware/restrictions | Keep the chain as outer gate; consolidate balance logic into one service and apply it uniformly. |

## Required follow-up work

The following work is required by these decisions. Existing issues were updated with the relevant decisions; #119 and #120 were raised for gaps not already tracked.

1. Retire the backend frontend toolchain and correct composer/setup scripts (ADR-002) — #101.
2. Remove the Vercel/static deployment path and align CI tests (ADR-003) — #25.
3. Build and publish the SPA artifact in CI, then remove `backend/public/app` from Git and ignore it (ADR-004) — #101 and #25.
4. Complete the gateway seam and extract shared payment verification/fulfillment; keep Bulkclix disabled (ADR-005) — #119, coordinated with #45 and #99.
5. Add the installment plan domain model and server-authoritative schedule (ADR-001, ADR-005) — #18, #42 and #43.
6. Consolidate restriction middleware into one service and close the dashboard coverage gap (ADR-006) — #120, coordinated with #47 and #48.
7. Update `ARCHITECTURE.md`, `DEPLOYMENT.md`, and the technical debt register to match the decisions (all ADRs) — #113 and #96.
