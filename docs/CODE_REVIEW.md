# Code Review Standard

**Work item:** QD-05 — code review and maintainability  
**Issue:** #104  
**Date:** 29 November 2026  
**Status:** Accepted — review baseline for all pull requests  
**Primary reviewer:** Member 3 — Quality & Debt Lead  
**Backup reviewer:** Member 2 — Configuration Manager  
**Agreement:** Recorded by role because the programme role allocation names roles, not individuals, and no approver identities are stored in this repository.

This document defines the substance of code review: what reviewers check and when a pull request may be approved. The mechanism for opening, assigning and merging pull requests is covered by #23. Coding conventions are defined in [`DEVELOPMENT.md`](./DEVELOPMENT.md) (#93), which supersedes conflicting notes in `.assistant_rules.json`.

## Review roles and assignment

- Every pull request has one primary or backup reviewer assigned before review starts.
- Standard changes may be approved by Member 3 (Quality & Debt Lead) or Member 2 (Configuration Manager) acting as backup. When neither has acknowledged within one business day, a subject reviewer for the changed area may approve a standard (non-`qd-required`) change, as set out in the reviewer rotation in [`PULL_REQUEST_WORKFLOW.md`](./PULL_REQUEST_WORKFLOW.md#2-reviewer-assignment-and-rotation).
- Changes marked `qd-required` must be reviewed by Member 3. If Member 3 is unavailable or authored the change, Member 2 acts as the Quality & Debt reviewer and records that decision in the PR; Member 3 performs a retrospective spot-check within two business days.
- If both Member 3 and Member 2 are unavailable, Member 1 (Team Lead) assigns a reviewer and records the reason for the escalation.
- The author must not approve their own pull request.
- Reviewers may split a large PR into separate review sessions, but a single approving reviewer remains accountable for the checklist.

## How a review is carried out

1. **Author self-check.** The author completes the pull request template, links the issue, runs the relevant tests and linters, and marks whether the change is `qd-required`.
2. **Reviewer read-through.** The reviewer reads the issue/acceptance criteria and the full diff before commenting. Local reproduction is required when the change affects authentication, permissions, payments, migrations or deployment.
3. **Checklist review.** The reviewer applies the checklist below and labels each comment as **blocking** or **non-blocking**.
4. **Decision.** The reviewer approves, requests changes, or leaves comments. Approval requires every blocking item to be resolved.
5. **Re-review.** Substantive changes after approval require the affected areas to be reviewed again. Non-blocking suggestions may be recorded as follow-up issues when agreed by both author and reviewer.
6. **Merge.** After approval and passing checks, the PR is merged with a merge commit. The author merges, except for dependent, overlapping, CI/deployment or release-time PRs, which the Configuration Manager merges in the agreed order ([`PULL_REQUEST_WORKFLOW.md`](./PULL_REQUEST_WORKFLOW.md#3-merge-strategy), #23).

## Review checklist

### Correctness

- [ ] The change satisfies the linked issue's acceptance criteria and does not silently expand scope.
- [ ] Logic handles empty, null, duplicate, boundary and error states relevant to the change.
- [ ] API responses, status codes and error codes match the documented contract.
- [ ] Database migrations are backward compatible, include a rollback path, and preserve existing data.
- [ ] No debugging code, temporary flags, hardcoded test data or unrelated generated artifacts remain.
- [ ] The change follows the recorded architecture decisions; business rules stay server-side.

### Security

- [ ] Authentication and session handling are not weakened.
- [ ] Authorization is enforced on the server with policies, permissions and owner-scoped queries; frontend checks are presentational only.
- [ ] User input is validated, and output is escaped or sanitized where it can be rendered.
- [ ] No secrets, tokens, private keys or customer data are committed or logged.
- [ ] Payment amounts and entitlement decisions originate in the backend, never in client-supplied values.
- [ ] External integrations, webhooks and admin endpoints verify their inputs and signatures.
- [ ] Error messages do not leak sensitive data or allow resource probing across users.

### Coding standard

- [ ] The change follows [`DEVELOPMENT.md`](./DEVELOPMENT.md).
- [ ] Naming, file placement and component/service boundaries follow existing conventions.
- [ ] Controllers remain thin; reusable logic is placed in services, policies, hooks or utilities.
- [ ] ESLint, TypeScript, PHP syntax/lint, formatter and build commands relevant to the change pass locally and in CI.
- [ ] New dependencies are justified, pinned and free of known critical advisories.

### Test coverage

- [ ] New logic has unit or feature tests, including negative and unauthorized cases where relevant.
- [ ] Role, ownership and permission changes update `RbacMatrixTest` or the equivalent role-access tests.
- [ ] Payment and restriction changes test idempotency, error paths and server-authoritative amounts.
- [ ] Migrations and data transformations have tests or a documented verification query.
- [ ] No test is skipped, weakened or deleted to make CI pass.
- [ ] CI is green for the full relevant suite, not only the test added by the author.

### Documentation

- [ ] User-facing or API-visible changes update `README.md`, `docs/API.md`, `docs/RBAC.md` or other relevant documentation.
- [ ] New environment variables, deployment steps and operational commands are documented without revealing values.
- [ ] Architecture-affecting changes record or link a decision; changes that supersede a decision open a new decision record.
- [ ] The PR description states what changed, why, how it was tested and which issue it closes.
- [ ] Significant changes add a release note or changelog entry when required by the release process.

### Maintainability and debt

- [ ] The change does not duplicate existing logic; reuse is preferred over a second implementation.
- [ ] New complexity is contained behind an explicit seam such as a policy, service, contract or hook.
- [ ] Follow-up debt is recorded as an issue rather than left as an unexplained `TODO`.
- [ ] Performance-sensitive paths avoid unnecessary queries, re-renders and large client bundles.

## Mandatory Quality & Debt Lead review

A `qd-required` label is mandatory for the following changes. These changes cannot be approved under the standard backup-only path without the acting Quality & Debt reviewer recorded on the PR:

- Login, registration, logout, password reset, tokens, sessions and account status.
- Roles, permissions, RBAC configuration, middleware, policies, owner-scoped queries and admin access.
- Payment initialization, verification, webhooks, refunds, pricing, balances, installment eligibility and enrollment access restrictions.
- Migrations or schema changes to users, enrollments, payments, permissions or any table used for authorization.
- Secrets, environment configuration, CI/CD, deployment permissions, CORS and security headers.
- Changes that add or modify an external integration handling personal or financial data.

## Turnaround expectations

- Reviewers acknowledge a review request within **one business day**.
- Initial review feedback is provided within **two business days** for a standard PR and **one business day** for a small or urgent production PR.
- PRs larger than roughly 400 changed lines should be split; if they are not split, a three-business-day review window may be agreed on the PR.
- Authors respond to blocking feedback within **one business day** or state when the response will be provided.
- If the primary reviewer has not acknowledged after one business day, the author may request the backup reviewer. If there is still no review after two business days, the author escalates to the Configuration Manager for reassignment.
- Business days exclude weekends and public holidays. Deadlines measure acknowledgement and feedback, not immediate merge.
- Current turnaround expectations were recorded and agreed by role on 29 November 2026: Quality & Debt Lead, Configuration Manager and Modernization Leads.

## Approval rule

A pull request may be approved only when:

1. The author completed the pull request template and linked the issue.
2. All checklist items relevant to the change are satisfied.
3. All blocking comments are resolved.
4. Required tests and linters pass in CI.
5. Required documentation is updated.
6. At least one eligible reviewer has approved.
7. A `qd-required` change has the recorded Quality & Debt review described above.

A reviewer must request changes for any correctness defect, security weakness, missing authorization check, data-loss risk, missing required test, failing CI, or undocumented API/configuration change. Non-blocking preferences must be labelled as such and must not be used to withhold approval.
