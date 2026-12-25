# Platform Test Strategy

## Purpose

This strategy defines how the Cohort Enrollment Platform is tested and records the exit criteria for each test level.

## Test Levels and Ownership

| Level | Scope | Owner | Exit Criteria |
|---|---|---|---|
| Unit | Validation, services, state and isolated components | QA Engineer / feature implementer | Relevant tests pass in local and CI runs |
| Frontend integration | React components and frontend API services | Test Lead | UI/API request and response contracts pass |
| Backend feature/integration | Laravel routes, policies, payments and restrictions | QA Engineer | Relevant PHPUnit feature tests pass |
| Portal/functional | Student, Instructor and Admin workflows | Test Lead | Deliverables pass or have defect references |
| Security/RBAC | Roles, ownership, direct-object access and privilege escalation | Test Lead | All denial cases pass; findings have severities |
| Regression | Authentication, enrollment, payment, content access, submission and grading | QA Engineer | Critical set passes before merge/release |
| Acceptance | Release candidate against requirement identifiers | Test Lead | Team Lead records acceptance or rejection |

## Responsibility Split

- Test Lead (`Rocksontech1`) owns #79–#85: strategy, requirement test cases, frontend/API integration, portal validation, payment testing, RBAC/security testing and acceptance testing.
- QA Engineer (`Saaddo026`) owns #86–#92: continuous feature testing, regression, automated coverage, defect reporting, retesting, cross-portal workflows and release validation.
- Feature implementers add unit/feature coverage for new logic.
- The Team Lead makes the final acceptance decision.
- The Quality & Debt Lead reviews security-sensitive test coverage and findings.

## Test Environments

| Environment | Purpose | Data |
|---|---|---|
| Local | Developer and tester validation | SQLite; seeded or test-created accounts |
| CI | Automated lint, typecheck, build and test gates | Ephemeral SQLite/database state |
| Staging | Cross-portal, payment and release validation | Isolated test accounts and Paystack test credentials |
| Production | Post-deployment smoke checks only | Sanitized or production-safe test data |

## Coverage Expectations

Tests must cover:

- Positive and negative behavior
- Unauthorized and cross-owner access
- Invalid and expired authentication
- Validation failures and boundary values
- Payment replay, amount mismatch and invalid webhook signatures
- Due-date, grace-period and post-grace restriction boundaries
- Empty states, loading states and error states
- Mobile, tablet and desktop frontend behavior

## Defect Handling

Every failure must be raised as a GitHub issue, except security issues, which are reported privately. [Defect Reporting](./DEFECT_REPORTING.md) defines the report format, severity scale and lifecycle. Each report must include:

- Environment and build/commit tested
- Preconditions
- Reproduction steps
- Actual and expected results
- Severity
- Screenshots or logs where available

The implementer fixes the defect. The QA Engineer independently verifies the original reproduction steps and related regression cases.

## Release Exit Criteria

Release validation passes only when:

- The regression suite passes against the exact release candidate
- Critical smoke paths pass
- The requirements traceability matrix has no unexplained failures
- Blocking and critical defects are closed and independently verified
- The Team Lead has recorded acceptance or rejection
- Test evidence is linked from the issue closure comment

## Review and Maintenance

This strategy is maintained with #114. Requirement or test-plan changes require an impact review before the traceability matrix is updated.
