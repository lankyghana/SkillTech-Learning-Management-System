# Pull Request and Merge Workflow

Issue: [#23](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/23) — CM-03 (pull requests), CM-04 (merge management); Team Collaboration Rules 2, 5 and 9  
Owner: Member 2 — Configuration Manager (`Queen-lateefah`)  
Co-review: Member 3 — Quality & Debt Lead (`Asiedu-Messiah`)

This document covers the *mechanism*: how a pull request moves from opened to merged, who reviews it, how it is merged and in what order. What a reviewer checks is defined in [`CODE_REVIEW.md`](./CODE_REVIEW.md), and when work counts as finished in [`DEFINITION_OF_DONE.md`](./DEFINITION_OF_DONE.md). Branch naming and the protection on `main` are in [`CONTRIBUTING.md`](../CONTRIBUTING.md#branching-strategy) and [`BRANCH_PROTECTION.md`](./BRANCH_PROTECTION.md).

## 1. Lifecycle of a pull request

| Step | Who | What happens |
|---|---|---|
| 1. Open | Author | Open the PR against `main` from a correctly named branch. The [PR template](../.github/PULL_REQUEST_TEMPLATE.md) is filled in automatically; complete every section. Open it as a **draft** if it is not ready or depends on an unmerged PR (§4). |
| 2. Self-check | Author | Link the issue (`Closes #n`, or `Refs #n` if the issue stays open), run the checks listed under *Testing*, add `qd-required` where [`CODE_REVIEW.md`](./CODE_REVIEW.md#mandatory-quality--debt-lead-review) requires it. |
| 3. Request review | Author | Mark the PR *Ready for review* and assign the approving reviewer from §2. `CODEOWNERS` adds the area owners automatically. |
| 4. CI | GitHub Actions | `Lint and Type Check`, `Build` and `Backend Lint and Test` must pass. A PR with a failing check is not reviewed for approval. |
| 5. Review | Reviewer | Review against [`CODE_REVIEW.md`](./CODE_REVIEW.md); approve or request changes. |
| 6. Update | Author | Resolve every blocking comment. New commits dismiss the approval, so the reviewer re-approves. |
| 7. Merge | See §3 | Merge with a merge commit once all merge conditions hold. |
| 8. Clean up | Automatic / Author | The head branch is deleted. The author checks the linked issue closed, or updates it if `Refs` was used. |

## 2. Reviewer assignment and rotation

Every PR needs **one approving reviewer** who is not the author. Area owners requested by `CODEOWNERS` are welcome to review, but the approving reviewer is chosen as follows.

| Author | Approving reviewer | If unavailable after 1 business day |
|---|---|---|
| Any member except Members 2 and 3 | Member 3 — Quality & Debt Lead | Member 2 — Configuration Manager |
| Member 3 (Quality & Debt Lead) | Member 2 — Configuration Manager | Member 1 — Team Lead assigns |
| Member 2 (Configuration Manager) | Member 3 — Quality & Debt Lead | Member 1 — Team Lead assigns |

To keep review from blocking on one person, a **subject reviewer** may approve standard (non-`qd-required`) PRs in their own area when the primary and backup reviewers have not acknowledged within one business day:

| Area | Subject reviewer |
|---|---|
| Tests and test evidence (`src/__tests__/`, `backend/tests/`, `docs/testing/`) | Member 4 — Test Lead, or Member 9 — QA Engineer |
| Database and migrations (`backend/database/`, `docs/database/`) not touching authorization tables | Member 7 — Database Lead |
| Documentation-only changes (`docs/`, READMEs) | Member 8 — Documentation Lead |
| Student and instructor portal UI | Member 6 — Modernization Lead 2 |
| Admin portal and backend features | Member 5 — Modernization Lead 1 |

A subject reviewer may not approve their own PR, and may not approve a `qd-required` PR: those always need the Quality & Debt review recorded as described in [`CODE_REVIEW.md`](./CODE_REVIEW.md#review-roles-and-assignment). Turnaround times and escalation are as stated in [`CODE_REVIEW.md` → Turnaround expectations](./CODE_REVIEW.md#turnaround-expectations).

## 3. Merge strategy

**Method: _Create a merge commit_.** This is the method used for every merged PR since the programme started, so the history on `main` shows one `Merge pull request #n` commit per PR with the branch's conventional commits underneath. Squash and rebase merging are not used, so the history stays consistent. The administrator restricts *Settings → General → Pull Requests* to merge commits only.

**Merge conditions.** A PR is merged only when all of these hold. Branch protection enforces the first four.

1. At least one approving review from an eligible reviewer (§2), given after the last push.
2. All required CI checks pass.
3. The branch is up to date with `main`.
4. All review conversations are resolved.
5. The PR template is complete, including the test results, and a `qd-required` PR records its Quality & Debt reviewer.
6. Every PR it depends on (§4) is already merged.

**Who merges.** Once the conditions hold, the **author** merges their own PR; that keeps merges moving without waiting on one person. The **Configuration Manager** coordinates merge order and merges instead of the author when:

- the PR is part of a dependent chain or overlaps another open PR (§4);
- the PR changes CI, deployment, dependencies or the committed build output (`backend/public/app`);
- a release is being prepared and `main` is frozen (see the release procedure, #107).

**Never merge** a PR that is red, unapproved, still a draft, or that someone has asked to hold in a comment.

## 4. Sequencing dependent and overlapping pull requests

**Dependent PRs (B needs A's code).**

1. Open B as a **draft**, based on A's branch, and write `Depends on #A` as the first line of B's description.
2. Merge A first.
3. When A's branch is deleted after merge, GitHub retargets B to `main` automatically. If it does not, change B's base to `main` by hand.
4. Bring `main` into B, re-run the checks, mark B *Ready for review*.

Do not merge B into A's branch: that hides B's changes inside A's review.

**Overlapping PRs (two members change the same files).**

1. Whoever notices the overlap comments on both PRs and mentions the Configuration Manager.
2. The Configuration Manager decides the order using, in turn:
   1. a production fix or `priority: critical` first;
   2. the PR that others depend on first;
   3. the higher `priority:` label first;
   4. otherwise, the PR that was ready for review first.
3. The second PR merges `main` in, resolves conflicts, re-runs the checks and requests re-review of the conflicted areas.

**Committed build output.** `backend/public/app` is rebuilt from `src/`, so two PRs that both rebuild it always conflict. Under ADR-007 (#101), feature PRs change source only and do **not** rebuild the bundle; CI shows a warning that it is out of date, which is expected. The bundle is rebuilt with `npm run bundle` in the release PR, where CI blocks a stale bundle ([`RELEASE_PROCESS.md`](./RELEASE_PROCESS.md), step 3), or by the Configuration Manager in a separate `chore/` PR between releases.

## 5. Evidence

Checked on 25 December 2026 against the GitHub API:

- The five most recently merged PRs (#209–#213) had no approving human review; the only reviews were automated Copilot comments. Approval was not yet enforced by branch protection.
- The PR template was used by about half of the 20 most recently merged PRs.

From the merge of #22's protection onward, approval and checks are enforced by GitHub, so the first two acceptance criteria of #23 can be checked on any merged PR. The Configuration Manager re-checks the last 10 merged PRs at each release (#107) and records the result in the release notes.
