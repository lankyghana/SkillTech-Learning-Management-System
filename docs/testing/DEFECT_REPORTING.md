# Defect Reporting

Report every defect with the [bug report form](../../.github/ISSUE_TEMPLATE/bug_report.yml), offered under **New issue** on GitHub. Report one defect per issue.

**Exception: security issues.** Do not open a public issue for unauthorized access, exposed data, payment bypasses or any other security weakness. Report it privately to the maintainers, as described in [CONTRIBUTING.md](../../CONTRIBUTING.md#security). The severity scale and verification steps below still apply.

## Report Format

| Field | Required | What to record |
|---|---|---|
| Environment | Yes | Local, CI, staging or production |
| Build or commit | Yes | The exact version tested |
| Browser and device, or API client | Yes | Name and version |
| Preconditions | Yes | Account role, data and settings needed, or "None" |
| Steps to reproduce | Yes | Numbered steps that someone else can follow |
| Actual result | Yes | What happened, with the exact error message |
| Expected result | Yes | What should have happened |
| Proposed severity | Yes | One level from the scale below |
| Evidence | Where available | Screenshots, logs or request and response details |

Never include passwords, tokens or real customer data.

## Severity Scale

The reporter proposes a severity. The Test Lead confirms or changes it. If two levels fit, use the higher one until the Test Lead decides.

| Severity | Meaning | Release Implication |
|---|---|---|
| Critical | Money loss, unauthorized access, account restriction corruption or security breach | Release blocked |
| High | Core workflow or major portal feature does not work | Release blocked unless an agreed exception is approved |
| Medium | Workaround exists or a secondary feature fails | Normally deferred or fixed before release |
| Low | Cosmetic or minor usability issue | Not release-blocking |

The Team Lead approves any exception for a High defect. The approval and its reason are recorded on the issue.

## Defect Lifecycle

1. **Raised.** The reporter raises the defect with reproduction steps.
2. **Triaged.** The Test Lead confirms scope and severity, then accepts the defect or records one of the other outcomes below.
3. **In progress.** The implementer fixes the defect on a focused branch. The pull request uses `Refs #<number>`, not `Closes #<number>`, so that merging does not close the defect before it is verified.
4. **Ready for retest.** The implementer comments with the commit or build that contains the fix.
5. **Retested.** The QA Engineer reruns the original reproduction steps and related regression cases on that build.
6. **Verified closed.** The QA Engineer closes the defect only after successful independent verification, with a comment that records the build, date and result.
7. **Reopened.** If verification fails or the defect returns, the QA Engineer reopens it, or keeps it open, and attaches evidence. It goes back to step 3.

### Other Outcomes

| Outcome | When it applies | What to record |
|---|---|---|
| Needs information | The defect cannot be reproduced from the report | The missing details, requested from the reporter; the issue stays open |
| Duplicate | Another issue covers the same defect | A link to the original issue, then close |
| Not a defect | The behaviour matches the requirements | The requirement that supports it, then close |
| Deferred | A Medium or Low defect will not be fixed in this release | The reason and target release; the issue stays open |
