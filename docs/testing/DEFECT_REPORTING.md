# Defect Reporting

Use `.github/ISSUE_TEMPLATE/bug_report.md` for every defect.

## Severity Scale

| Severity | Meaning | Release Implication |
|---|---|---|
| Critical | Money loss, unauthorized access, account restriction corruption or security breach | Release blocked |
| High | Core workflow or major portal feature does not work | Release blocked unless an agreed exception is approved |
| Medium | Workaround exists or a secondary feature fails | Normally deferred or fixed before release |
| Low | Cosmetic or minor usability issue | Not release-blocking |

## Defect Lifecycle

1. Reporter raises the defect with reproduction steps.
2. Test Lead assigns severity and confirms scope.
3. Implementer fixes the defect on a focused branch.
4. QA Engineer reruns the original reproduction steps.
5. QA Engineer reruns related regression cases.
6. QA Engineer closes the defect only after successful independent verification.
7. If verification fails, reopen the defect and attach evidence.
