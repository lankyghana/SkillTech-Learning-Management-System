## Contributing to Cohort Enrollment Platform

Thank you for your interest in contributing. This project follows open-source best practices and aims to keep the contribution process simple and predictable.

Please read these guidelines before submitting work.

### Code of conduct

Be respectful and professional. Treat contributors and maintainers with courtesy. If you need a formal code of conduct, please open an issue to suggest one.

### License

Contributions are accepted under the project's existing license (MIT). By submitting a pull request, you agree to license your contribution under the MIT License and confirm that you have the right to submit the code.

### How to contribute

1. Fork the repository and create a descriptive branch from `main`:

```bash
git checkout -b feat/my-feature
```

2. Make small, focused changes with clear commit messages (see commit conventions below).
3. Run the checks in [Coding Standards](docs/DEVELOPMENT.md#5-enforcement) locally. Ensure the frontend build and backend test suite pass.
4. Open a pull request against `main` using [`.github/PULL_REQUEST_TEMPLATE.md`](./.github/PULL_REQUEST_TEMPLATE.md), with a clear description, testing notes and the applicable [code review checklist](./docs/CODE_REVIEW.md) completed. Every issue and PR must meet the [Definition of Done](./docs/DEFINITION_OF_DONE.md) before it can be closed or merged.

### Branching & workflow

- Work off `main` and open feature branches named `feat/`, `fix/`, `chore/`, or `docs/`.
- Rebase or merge `main` before opening a PR to keep changes small and reviewable.
- PRs should include screenshots or steps to reproduce for UI changes.

### Review and approval

- The [Definition of Done](./docs/DEFINITION_OF_DONE.md) is the single completion standard for every issue and PR. The substantive review standard is [`docs/CODE_REVIEW.md`](./docs/CODE_REVIEW.md); the pull request mechanism and merge sequencing are tracked in issue #23.
- Member 3 (Quality & Debt Lead) is the primary reviewer. Member 2 (Configuration Manager) is the named backup so review does not block on one person.
- Add the `qd-required` label for authentication, permissions, payments, enrollment restrictions, sensitive migrations and deployment/security configuration. Those changes require the Quality & Debt review recorded in `docs/CODE_REVIEW.md`.
- Reviewers acknowledge requests within one business day and provide initial feedback within two business days. Authors respond to blocking feedback within one business day; unresolved reviews escalate to the Configuration Manager after two business days.
- A PR may be approved only when blocking comments are resolved, relevant tests and linters pass, documentation is updated and the required review is recorded.

### Commit message conventions

Use Conventional Commits style. Examples:

- `feat: add course search filter`
- `fix: correct price parsing in course details`
- `docs: clarify setup steps in README`
- `chore: bump deps`

Keep messages short (max 72 characters for subject) and include a body when necessary.

### Code style

All frontend and backend conventions are defined in [Coding Standards](docs/DEVELOPMENT.md). That document is authoritative; `.assistant_rules.json`, older setup notes, and release notes do not override it. Known refactoring work, owners and sequencing are tracked in the [Technical Debt Register](docs/TECHNICAL_DEBT_REGISTER.md). Run `npm run lint`, `npm run typecheck`, and `composer lint` before committing.

### Tests

- Add unit tests for new logic where appropriate. Use `vitest` for the frontend and PHPUnit through `composer test` for the backend.
- Run `npm run test:run` and `composer test` locally.

### Reporting issues

- Use GitHub Issues for bugs and feature requests, starting from the **Bug report** or **Feature request** template in [`.github/ISSUE_TEMPLATE/`](./.github/ISSUE_TEMPLATE/). Provide a clear title, steps to reproduce, expected vs actual behavior, and any logs or screenshots.
- Reviewers are requested automatically from [`.github/CODEOWNERS`](./.github/CODEOWNERS), which maps each directory to its owner in the [role allocation](./docs/ROLE_ALLOCATION.md).

### Security

- If you find a security issue, please report it privately to the maintainers instead of opening a public issue.

Thanks for helping improve the project — we appreciate your contributions!
