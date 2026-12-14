# Coding standards issue review

Issue: [#93 — Establish coding standards for the implementation](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/93)

## Baseline evidence on current main

- [`DEVELOPMENT.md`](DEVELOPMENT.md) is identified as the single source of truth and covers TypeScript/React conventions, hooks/state/forms, Laravel structure/validation/authorization, PHP conventions, file/method limits and definition of done.
- [`CONTRIBUTING.md`](../CONTRIBUTING.md) links to the coding standard and directs contributors to its lint/build checks.
- `.assistant_rules.json` states that the standard supersedes it.
- `.eslintrc.cjs` enables strict `any`, hook, accessibility, frontend file-size and function-size rules.
- `backend/pint.json` defines the Laravel style profile, and `.github/workflows/ci.yml` runs frontend ESLint/typecheck/build, Pint and the backend suite on pull requests.

## Clarification made for #93

The standard now distinguishes checks the tools actually enforce from review gates. ESLint enforces the frontend size rules. Pint enforces PHP style, but it does not enforce the PHP file/class/method line limits. Those remain blocking review requirements; current legacy controllers exceed them, so claiming that CI enforces them would be inaccurate. The standard requires reviewers to track and avoid growing those exceptions.

## Acceptance status

| Criterion | Evidence / status |
| --- | --- |
| One frontend/backend standard linked from contributor guidance | Present on current main. |
| Naming, structure, hooks, state, validation and size limits | Present in `DEVELOPMENT.md`. |
| ESLint/PHP style checks run in CI | Present in `.github/workflows/ci.yml`; exact enforcement coverage is now stated in the standard. |
| Maximum sizes and rationale | Present in `DEVELOPMENT.md`. |
| Modernization Leads reviewed and accepted | **Pending.** The two named reviewers must complete the acceptance table in `DEVELOPMENT.md` before this criterion is met. |

This branch clarifies the enforcement contract and does not claim the required reviewer approvals on behalf of either lead.
