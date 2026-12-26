---
name: Release
about: Plan, approve and record a release (Release Manager only)
title: "[RELEASE] vX.Y.Z"
labels: devops
assignees: ""
---

<!-- Procedure: docs/RELEASE_PROCESS.md. Link evidence in each item; an unticked item blocks the release. -->

## Scope

- Version: `vX.Y.Z` (MAJOR / MINOR / PATCH, because: )
- Previous tag: `v`
- Pull requests included (`git log --first-parent --format='%h %s' vLAST..origin/main`):
  -

## Prepare

- [ ] Freeze announced on: YYYY-MM-DD
- [ ] Release PR `chore(release): vX.Y.Z` merged: #
  - [ ] `package.json` and `package-lock.json` at `X.Y.Z`
  - [ ] `CHANGELOG.md` entry moved out of `[Unreleased]`
  - [ ] `docs/releases/RELEASE_NOTES_vX.Y.Z.md` added (Documentation Lead)
  - [ ] `npm run bundle` run and `backend/public/app` committed; `npm run check:bundle` passes (#101)

## Candidate

- [ ] Candidate tag pushed: `vX.Y.Z-rc.N` on commit ``

## Evidence (required before acceptance)

- [ ] 1. Green CI run on the candidate commit (all four jobs):
- [ ] 2. Release validation (#92) and written **go** recommendation, QA Engineer:
- [ ] 3. Acceptance results (#85), Test Lead, with unmet requirements and dispositions:
- [ ] 4. No blocking or critical defect without an agreed disposition:
- [ ] 5. No critical or high runtime/server dependency finding without a decision (latest `docs/audits/` report):
- [ ] `qd-required` changes in the release had their Quality & Debt review: Member 3

## Acceptance

- [ ] **Team Lead** has commented `Accepted vX.Y.Z-rc.N` (or `Rejected` with reasons) on this issue.

## Release

- [ ] Tag `vX.Y.Z` pushed on the accepted candidate's commit
- [ ] GitHub release published:

## Deploy and verify

- [ ] Production database backed up; stored at:
- [ ] Tagged commit deployed (DEPLOYMENT.md Step 3) by:
- [ ] Production verified (DEPLOYMENT.md Step 6 and the #92 smoke paths), result:
- [ ] Freeze ended; new empty `[Unreleased]` section in `CHANGELOG.md`
