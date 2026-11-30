## Issue

Closes #

## Summary

What changed and why?

## Review checklist

Before requesting review, complete the checklist in [`../docs/CODE_REVIEW.md`](../docs/CODE_REVIEW.md).

- [ ] Correctness: acceptance criteria, edge cases, API contract and migrations checked.
- [ ] Security: authentication, authorization, validation, secrets and client-side-only rules checked.
- [ ] Coding standard: [`../docs/DEVELOPMENT.md`](../docs/DEVELOPMENT.md), ESLint/TypeScript/PHP lint and build pass.
- [ ] Test coverage: new logic and negative/unauthorized cases tested; full relevant CI suite passes.
- [ ] Documentation: README, API, RBAC and environment/deployment notes updated where relevant.
- [ ] Maintainability: no duplicated logic; new complexity has an explicit policy, service, contract or hook seam.
- [ ] `qd-required` label added if the change touches authentication, permissions, payments, enrollment restrictions, sensitive migrations or deployment/security configuration.

## Mandatory Quality & Debt Lead review

- [ ] Not required, or
- [ ] Required and Member 3 (Quality & Debt Lead), or Member 2 acting as Quality & Debt reviewer, is assigned and recorded here: __________

## Testing

List commands run and results:

- [ ] Frontend lint/typecheck/tests:
- [ ] Backend tests/lint:
- [ ] Manual verification or screenshots:

## Reviewer

- Primary reviewer: Member 3 — Quality & Debt Lead
- Backup reviewer: Member 2 — Configuration Manager
- Escalation after two business days without review: Configuration Manager

## Checklist confirmation

- [ ] I have read [`../docs/CODE_REVIEW.md`](../docs/CODE_REVIEW.md) and completed the applicable checklist.
- [ ] I understand that approval requires all blocking comments resolved, passing CI and the required Quality & Debt review where applicable.
