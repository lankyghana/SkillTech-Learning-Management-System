# Release Process

Issue: [#107](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/107) — CM-08  
Release Manager: Member 2 — Configuration Manager (`Queen-lateefah`)  
Pairs with: #115 (release notes), #85 (acceptance testing), #92 (release validation), #108 (backups and rollback)

This document defines how a release is versioned, recorded, approved, deployed and verified. Every release from `v1.2.0` onward follows it. `v1.0.0` and `v1.1.0` were made before it existed; see [`../CHANGELOG.md`](../CHANGELOG.md).

## 1. Versioning

Versions follow [Semantic Versioning](https://semver.org/spec/v2.0.0.html): `MAJOR.MINOR.PATCH`.

| Part | Bump when the release… | Examples in this project |
|---|---|---|
| **MAJOR** | breaks something existing users, data or deployments rely on | an API change that the previously deployed SPA cannot use; removing a portal feature; a migration that needs a manual data step or cannot be rolled forward safely; a change to the deployment model (ADR-003) |
| **MINOR** | adds functionality and keeps working with existing data and deployments | a new portal screen; a new API endpoint; an additive migration |
| **PATCH** | only fixes defects, with no new functionality | a bug fix; a security update of a dependency; a fix-only migration |

- **Source of truth:** the `version` field of the root [`package.json`](../package.json) (with `package-lock.json`). It always equals the latest release, or the release being prepared in a release pull request.
- **Tags:** annotated Git tags named `vMAJOR.MINOR.PATCH`, on a commit on `main`.
- **Release candidates:** `vX.Y.Z-rc.N` tags mark the exact build that acceptance (#85) and release validation (#92) test. The final `vX.Y.Z` tag goes on the **same commit** as the accepted candidate, so what was tested is what ships.
- **When the version changes:** only in a release pull request (§3, step 3). Feature pull requests never change it.

## 2. Roles and approval

| Role | Member | Responsibility in a release |
|---|---|---|
| Release Manager | 2 — Configuration Manager | Runs the procedure, prepares the release PR, tags, publishes, records evidence |
| QA Engineer | 9 (`Saaddo026`) | Release validation on the candidate (#92): regression set, smoke paths, go/no-go recommendation |
| Test Lead | 4 (`Rocksontech1`) | Acceptance testing on the candidate (#85): traceability results, unmet requirements with dispositions |
| Quality & Debt Lead | 3 (`Asiedu-Messiah`) | Reviews the release PR; confirms `qd-required` changes in the release had their review |
| Documentation Lead | 8 (`Sika-lab`) | Release notes from [`releases/RELEASE_NOTES_TEMPLATE.md`](./releases/RELEASE_NOTES_TEMPLATE.md) (#115) |
| **Team Lead** | 1 (`smile-prog-pixel`) | **Accepts or rejects the release.** No final tag without this recorded acceptance. |
| Deployer | whoever holds the cPanel access, currently Member 5 (`lankyghana`) | Deploys the tagged commit following [`DEPLOYMENT.md`](./DEPLOYMENT.md) |

**A release proceeds only when the release issue records all of the following evidence:**

1. A green CI run on the candidate commit, linked. All four jobs pass: `Lint and Type Check`, `Frontend Tests`, `Build`, `Backend Lint and Test`.
2. The QA Engineer's release validation result and a written **go** recommendation (#92), against the candidate tag.
3. The Test Lead's acceptance results against the candidate tag, with every unmet requirement listed with a defect and an agreed disposition (#85).
4. No open blocking or critical defect without an agreed disposition ([`testing/DEFECT_REPORTING.md`](./testing/DEFECT_REPORTING.md)).
5. No critical or high runtime or server dependency finding without a decision in the latest audit ([`DEPENDENCIES.md`](./DEPENDENCIES.md) §3).
6. The **Team Lead's acceptance**, written as a comment on the release issue: `Accepted vX.Y.Z-rc.N` (or `Rejected`, with reasons).

These are the release exit criteria of [`testing/TEST_STRATEGY.md`](./testing/TEST_STRATEGY.md), made into a gate.

## 3. Procedure

Open an issue from the **Release** template (`.github/ISSUE_TEMPLATE/release.md`). It holds the checklist below and is where every piece of evidence is linked.

### Prepare

1. **Scope.** List the PRs merged since the last tag:
   ```bash
   git fetch --tags
   git log --first-parent --format='%h %s' vLAST..origin/main
   ```
   Choose the version with §1. Record both in the release issue.
2. **Freeze.** Announce the freeze in the release issue. Until the release is tagged, only fixes for the release are merged into `main`, and the Release Manager merges them ([`PULL_REQUEST_WORKFLOW.md`](./PULL_REQUEST_WORKFLOW.md) §3).
3. **Release pull request** from `chore/release-vX.Y.Z`:
   ```bash
   npm version X.Y.Z --no-git-tag-version   # updates package.json and package-lock.json
   ```
   - Move the `[Unreleased]` entries in [`../CHANGELOG.md`](../CHANGELOG.md) under `## [X.Y.Z] — YYYY-MM-DD`, and update the comparison links at the bottom.
   - Add `docs/releases/RELEASE_NOTES_vX.Y.Z.md` from the template (Documentation Lead).
   - Rebuild the committed frontend bundle with `npm run bundle` (Node.js version from `.nvmrc`) and commit `backend/public/app`. `npm run check:bundle` must pass; CI blocks a release PR whose bundle does not match the source (ADR-007, #101).
   - Title: `chore(release): vX.Y.Z`. Normal review and CI apply.
4. **Merge** the release PR (Release Manager).

### Candidate

5. **Tag the candidate** on the merge commit and push the tag:
   ```bash
   git switch main && git pull
   git tag -a vX.Y.Z-rc.1 -m "vX.Y.Z release candidate 1"
   git push origin vX.Y.Z-rc.1
   ```
6. **Validate.** The QA Engineer (#92) and Test Lead (#85) test exactly this tag, in the testing environment described in [`ENVIRONMENTS.md`](./ENVIRONMENTS.md), and link their results in the release issue.
7. **Fix and repeat if needed.** A defect that must be fixed is merged through a normal PR during the freeze, and the next candidate `vX.Y.Z-rc.2` is tagged and validated. Earlier candidate tags are kept.

### Approve and release

8. **Acceptance.** The Team Lead records `Accepted vX.Y.Z-rc.N` in the release issue once evidence items 1–5 in §2 are present.
9. **Tag the release on the accepted candidate's commit** and push it:
   ```bash
   git tag -a vX.Y.Z vX.Y.Z-rc.N^{commit} -m "vX.Y.Z"
   git push origin vX.Y.Z
   ```
10. **Publish** a GitHub release for `vX.Y.Z` (*Releases → Draft a new release*), with the text of `docs/releases/RELEASE_NOTES_vX.Y.Z.md` and a link to the release issue.

### Deploy and verify

11. **Back up** the production database and record where the backup is stored (#108).
12. **Deploy the tagged commit** following [`DEPLOYMENT.md`](./DEPLOYMENT.md) Step 3, including migrations and cache rebuilds.
13. **Verify production** within one hour: the post-deployment checks in [`DEPLOYMENT.md`](./DEPLOYMENT.md) Step 6 and the smoke paths from #92 (register, sign in, enrol, pay with test credentials where possible, open content, submit, grade). Record the result in the release issue.
14. **If verification fails**, roll back with [`DEPLOYMENT.md`](./DEPLOYMENT.md), *Rollback Procedure*, record what happened, and treat the fix as a patch release.
15. **Close.** End the freeze, close the release issue, and leave a new empty `[Unreleased]` section in the changelog.

## 4. Patch releases

A patch release (`vX.Y.Z+1`) follows the same procedure with a shorter freeze. The candidate and acceptance steps still apply; for an urgent security fix the Team Lead may accept on the CI evidence and the QA Engineer's smoke paths alone, and records that decision in the release issue.

If `main` already contains unreleased work that is not ready to ship, the fix is made on a branch `release/vX.Y` created from the last tag, released from there, and then merged into `main` as well. Branch protection must cover `release/*` before this is first used (see [`BRANCH_PROTECTION.md`](./BRANCH_PROTECTION.md)).

## 5. Records kept for each release

| Record | Where |
|---|---|
| Version | `package.json` on the tagged commit |
| Tag | `vX.Y.Z` (and its `-rc.N` candidates) |
| Changelog entry | [`../CHANGELOG.md`](../CHANGELOG.md) |
| Release notes | `docs/releases/RELEASE_NOTES_vX.Y.Z.md` and the GitHub release |
| Evidence and acceptance | The release issue: CI run, #92 go/no-go, #85 results, Team Lead acceptance, backup location, production verification |

## 6. Release history

| Version | Date | Followed this procedure | Notes |
|---|---|---|---|
| `v1.0.0` | 2026-11-18 | No (predates it) | Baseline, tagged retrospectively on `19bd7d3` |
| `v1.1.0` | 2026-12-18 | No (predates it) | No CI evidence for the tagged commit; `package.json` not bumped |
| `v1.2.0` | — | Planned as the first release under this procedure | Requires GitHub Actions to be running again |
