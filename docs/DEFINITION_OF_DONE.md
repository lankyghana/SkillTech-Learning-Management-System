# Definition of Done

**Work item:** #27 — define the acceptance criteria and definition of done for every feature  
**Status:** Accepted — applies to every issue and pull request in this programme  
**Date:** 30 November 2026  
**Owner / approver:** Member 1 — Team Lead / Product Owner (`smile-prog-pixel`)  
**Related:** [Code Review Standard](./CODE_REVIEW.md) (#104), pull-request sequencing (#23), acceptance testing (#85), [Coding Standards](./DEVELOPMENT.md) (#93), requirements specification maintenance (#109)

This is the single definition of done. An issue is not complete and a pull request is not mergeable until every applicable gate below is satisfied and evidenced. Where a gate is not applicable, the issue or PR must say so with a reason; silence is not evidence.

## 1. Ownership

- Every issue has one primary owner recorded as its GitHub assignee.
- Supporting members are named in the issue body or PR description when the allocation assigns them a review, test, database, documentation or implementation role.
- An issue with no assignee must be labelled or commented `unassigned pending decision` and triaged by Member 1. Implementation must not start until a primary owner is named.
- The author of a change must not be its only reviewer. Review assignment follows [`CODE_REVIEW.md`](./CODE_REVIEW.md): Member 3 is primary, Member 2 is backup, and `qd-required` changes use the recorded Quality & Debt review path.

## 2. Acceptance criteria

- The issue's acceptance criteria are copied from, or traceable to, the approved requirements and role allocation.
- Every acceptance criterion is marked `pass` or `fail` individually in the closure evidence. A criterion is not marked `pass` by inference from a different test.
- Any criterion that cannot be met is recorded with a defect reference and an agreed disposition approved by Member 1 before closure.
- Requirement changes follow the approval route in section 5; acceptance criteria are never changed silently to make an issue pass.

## 3. Implementation and review

- The change is limited to the issue scope and uses the architecture decisions in [`ARCHITECTURE_REVIEW.md`](./ARCHITECTURE_REVIEW.md).
- Business rules, authorization, amounts and restriction decisions remain server-side in Laravel; the frontend only presents server responses.
- No debug code, temporary flags, secrets, private keys, customer data, generated build output or unrelated artefacts are committed.
- The PR template is complete and links the issue, describes the change and explains why it was made.
- All blocking review comments are resolved. Re-review is required after substantive changes to already-approved code.
- A `qd-required` change has the Quality & Debt review recorded in the PR by Member 3, or by Member 2 acting as Quality & Debt reviewer, before merge.

## 4. Test status

Test status is one of: `Not run`, `Passed`, `Failed`, or `Not applicable`. Each status is recorded with the command or procedure, date and result.

- `Not run` is not sufficient for closure when a relevant suite exists.
- `Failed` requires a defect record and re-test; the issue remains open.
- `Not applicable` requires a reason, such as a documentation-only change with no executable logic.
- Relevant frontend, backend, migration, role/permission, payment and API tests pass locally and in CI before merge.
- New logic has unit or feature tests, including negative and unauthorized cases where relevant.
- Authentication, permissions, payments, enrollment restrictions, sensitive migrations and deployment/security changes follow the mandatory review and test rules in [`CODE_REVIEW.md`](./CODE_REVIEW.md).
- Acceptance testing (#85), functional testing (#86) and defect verification (#90) are evidence of completion; they are not optional because a developer ran a local command.

## 5. Requirement-change approval route

A requirement change is any change to an agreed functional requirement, acceptance criterion, role boundary, payment rule or restriction rule. It is approved before implementation and before the requirements document is updated.

1. **Propose.** The requester opens a new issue or comments on the affected issue with the `requirement-change` label, the source requirement identifier, the proposed wording and the reason for the change.
2. **Impact assessment.** The issue owner records the affected issues, acceptance criteria, API contract, data model, tests, documentation, security/payment implications and whether a new issue is needed.
3. **Review.** Member 3 reviews quality, debt and security implications. Member 4 reviews test impact. Member 8 reviews the requirements/documentation update. Member 7 reviews database impact and Member 2 reviews deployment/configuration impact where those areas are affected. Reviews are recorded on the issue.
4. **Approval.** Member 1 — Team Lead / Product Owner (`smile-prog-pixel`) is the named approver. The approval records the decision, date and final requirement wording. A change is not approved by implementation, by a PR approval alone, or by silence.
5. **Record.** After approval, the owner updates the issue acceptance criteria, the requirements specification under #109, the traceability/test record under #80 and #114, and any affected issue assignees under #26. Rejected or withdrawn changes are recorded with the reason and closed.
6. **Communicate.** The owner notifies affected workstream owners and links the decision from every dependent issue. Work already implemented against the superseded requirement is re-opened or amended as needed.

## 6. Documentation and deployment

- User-facing, API-visible, security, environment or deployment changes update the relevant documents: `README.md`, `docs/API.md`, `docs/RBAC.md`, `docs/DEPLOYMENT.md`, `docs/PAYMENT_SETUP.md` or the technical debt register as applicable.
- New environment variables are documented as names and purposes only; values and secrets are never committed.
- Migration changes include a rollback or recovery path and an explicit statement of whether the migration was applied locally, in staging or in production.
- The PR states which documents changed and why. A documentation follow-up is not evidence that this gate is complete; it must be linked and accepted before closure.

## 7. Closure evidence

Before an issue is closed, the owner posts a `DoD evidence` comment containing:

```md
## DoD evidence

- Issue: #<number>
- Linked PR / commit: <link or hash>
- Primary owner: <GitHub login>
- Acceptance criteria:
  - [x] <criterion> — Passed — <evidence>
  - [ ] <criterion> — Failed / Not applicable — <evidence or reason>
- Test status:
  - Frontend: <Not run|Passed|Failed|Not applicable> — <commands and result>
  - Backend: <Not run|Passed|Failed|Not applicable> — <commands and result>
  - Manual / browser verification: <result or not applicable>
- Review: <reviewer login, approval link, qd-required status>
- Documentation updated: <links or not applicable with reason>
- Deployment/configuration notes: <notes or not applicable>
- Requirement change: <approval link or none>
- Blocking comments resolved: <yes/no>
```

The issue checklist is then ticked only where the linked evidence supports it. The issue is closed by the owner or by Member 2 after confirming the evidence. If any applicable gate is unresolved, the issue stays open with the blocker named and the next owner recorded.

## 8. Open-issue ownership audit

Audited on 30 November 2026 against GitHub open issues:

- **113 open issues; 0 unassigned.**
- Every open issue has at least one GitHub assignee, so the `unassigned pending decision` route is not currently in use.
- Co-assigned issues appear under each named owner below; counts are assignment counts, not unique issue counts.

| Owner | Assignment count | Open issues |
|---|---:|---|
| `lankyghana` | 39 | #2–4, #6–9, #11, #13, #28–50, #61–63, #78, #98, #99, #119 |
| `abigailnanama` | 37 | #2, #5–8, #13, #14, #37, #49, #50, #51–60, #63–77, #100, #103 |
| `Queen-lateefah` | 11 | #21–25, #97, #101, #102, #106–108 |
| `Dadzie15` | 11 | #10, #11, #15–20, #43, #44, #111 |
| `Asiedu-Messiah` | 9 | #4, #12, #41, #78, #93, #95–97, #105 |
| `Rocksontech1` | 8 | #79–85, #114 |
| `Saaddo026` | 8 | #86–92, #114 |
| `Sika-lab` | 7 | #109–115 |
| `smile-prog-pixel` | 2 | #26, #27 |

New issues must be assigned when they are created. If an owner becomes unavailable, Member 1 records the reassignment on the issue and updates the affected dependent issues rather than leaving the issue unowned.
