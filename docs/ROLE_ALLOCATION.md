# Nine-Member Role Allocation — Confirmed Record

**Work item:** #26 — confirm and sign off the nine-member role allocation  
**Status:** Approved  
**Approval date:** 30 November 2026  
**Source plan:** `SkillTech_9_Member_Implementation_Role_Allocation.pdf` (Version 1.0, 26 November 2026), §2 Team Structure and Role Allocation, §15 Approval  
**Roster reference:** `New Roles.pdf` — Team Roster and Roles & Responsibilities

This file is the repository record of the §15 approval. The two source PDFs are not stored in this repository, so the approval, amendments and workload decision are recorded here alongside the issue assignments they govern.

## Review basis

The allocation was reviewed against:

- the ingested requirements in [`../knowledge/PRD_ingested.md`](../knowledge/PRD_ingested.md), including the three-portal scope, Laravel-authoritative business rules, payment verification, role-based access and deployment constraints;
- the member/workstream references in the GitHub issues derived from the implementation plan;
- the current GitHub issue assignees, checked on 30 November 2026;
- the architecture decisions in [`ARCHITECTURE_REVIEW.md`](./ARCHITECTURE_REVIEW.md) and the review standard in [`CODE_REVIEW.md`](./CODE_REVIEW.md);
- observed repository activity and issue load as the available evidence of team availability. No unassigned member with confirmed capacity to absorb the two large implementation workstreams was identified.

## Confirmed allocation

| Member | GitHub | Role | Confirmed workstream | Representative issues |
|---|---|---|---|---|
| 1 | `smile-prog-pixel` | Team Lead / Product Owner | Team coordination, requirement approval, definition of done, final acceptance | #26, #27, #85 |
| 2 | `Queen-lateefah` | Configuration Manager | Repository standards, branching, CI, environments, releases, dependencies, backups | #21–25, #101, #102, #106–108 |
| 3 | `Asiedu-Messiah` | Quality & Debt Lead | Coding standards, code review, technical debt, architecture/performance/security review | #4, #12, #93–96, #104, #105; co-review #23, #41, #78 |
| 4 | `Rocksontech1` | Test Lead | Test strategy, test cases, portal/API/RBAC/payment testing, acceptance gate | #79–85 |
| 5 | `lankyghana` | Modernization Lead 1 | Shared platform, authentication, audit, Admin Portal, payments, restrictions, payment gateway seam | #3, #4, #6–9, #11, #13, #28–50, #61–63, #78, #98, #99, #119 |
| 6 | `abigailnanama` | Modernization Lead 2 | Student Portal and Instructor Portal implementation, frontend integration and responsive behaviour | #2, #5, #14, #51–60, #64–77 |
| 7 | `Dadzie15` | Database Lead | Schema design, migrations, data integrity and migration safety | #10, #11, #15–20; co-owner #43, #44 |
| 8 | `Sika-lab` | Documentation Lead | Requirements, API, database, user, architecture and test documentation | #109–115; co-author #3, #111, #114 |
| 9 | `Saaddo026` | QA Engineer | Functional testing, regression, defect reporting, retesting, cross-workflow and release validation | #86–92; co-author #114 |

Supporting assignments are retained where the plan names them: Member 3 reviews security and quality-sensitive work, Member 7 co-owns payment data structures, Member 8 collects documentation, and Members 4 and 9 share the testing record with Member 8 under #114.

## Workload and dependency review

| Member | Open issues assigned | Review decision |
|---|---:|---|
| 1 | 2 | Governance load is intentionally small; approvals are recorded in issues and this document. |
| 2 | 11 | Configuration and release duties are continuous but are not one issue per feature. |
| 3 | 9 | Review and debt duties are continuous; the closed review issues are not counted here. |
| 4 | 8 | Test strategy and payment/acceptance gates cover the whole platform. |
| 5 | 39 | Concentration reviewed and **accepted**; see rationale below. |
| 6 | 37 | Concentration reviewed and **accepted**; see rationale below. |
| 7 | 11 | Database work is concentrated by design so schema decisions stay with one owner. |
| 8 | 7 | Documentation is consolidated across #109–115 rather than duplicated per feature. |
| 9 | 8 | Continuous functional testing and independent retesting are owned here. |

**Decision on Members 5 and 6.** The concentration is accepted. Members 5 and 6 own complementary, dependency-dense delivery pipelines: Member 5 owns the Laravel-authoritative backend, admin, payment and restriction work, while Member 6 owns the student and instructor presentation work. Moving those issues would split authorship across the API boundary and increase coordination cost at the most security-sensitive point in the programme. Supporting review, database, test and documentation responsibilities are already distributed to Members 2, 3, 4, 7, 8 and 9. Repository activity at the review date shows implementation concentrated in the two lead workstreams, so no rebalanced owner with demonstrated availability was identified. The concentration will be revisited under #27 if a named member confirms capacity.

**Dependencies confirmed.**

- #26 governs the assignee of every other issue. #27 defines the shared definition of done.
- #21–23 and #24 govern contribution, review, branching and environments before implementation work is merged.
- #93 and #104 govern quality review; #4, #41, #78 and #95 require security/quality review before sign-off.
- Database decisions (#10, #11, #15–20) gate payment and enrollment work; installment issues #42–48 depend on the schema work owned by Member 7.
- #18, #42–48, #99 and #119 remain server-authoritative payment work under Member 5, with payment testing under Member 4 and retesting under Member 9. No restriction may remove enrollment, payment, submission or grade records.
- The Instructor Portal (#65–78) depends on the assigned-course scope resolver (#66) and the access-boundary check (#78); backend enforcement is reviewed by Members 3 and 5.
- The Student Portal (#51–64) depends on shared authentication (#3), the API contract (#6) and payment data (#43–50). #61 remains with Member 5 because it is a payment-screen deliverable despite being rendered in the Student Portal.
- Documentation (#109–115) records decisions and test evidence; it does not change issue ownership.

## Amendments recorded

1. No member role or primary workstream is changed from the proposed allocation.
2. Issue #119, a new follow-up created from ADR-005, was unassigned at review. It is assigned to `lankyghana` (Member 5) because it extends the existing backend/payment gateway work owned there. This is an assignment alignment for a new issue, not a role change.
3. Existing issue assignees are otherwise unchanged. The workload concentration on Members 5 and 6 is accepted with the rationale above.

## Approval

| Approval item | Record |
|---|---|
| Role | Member 1 — Team Lead / Product Owner |
| Name | `smile-prog-pixel` |
| Date | 30 November 2026 |
| Decision | Approved; allocation confirmed with the recorded assignment alignment for #119 |
| Notes | Member 5 and Member 6 workload concentration reviewed and accepted. No other amendment. |

**Signature:** `smile-prog-pixel`, 30 November 2026.
