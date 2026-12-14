# Technical debt register

Parent: [#96 — Maintain the technical debt register and coordinate refactoring](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/96)

This register seeds the confirmed items from the software-evolution review and links each item to its implementation issue. Priorities, owners and open/closed states below were checked against GitHub on 13 December 2026. Issue descriptions contain the authoritative acceptance criteria. Revalidate a finding against the current main branch before starting work; some issue descriptions were written against an older snapshot.

## Register

| Issue | Debt item and evidence to recheck | Priority | Owner | Tracker state | Sequence / completion gate |
| --- | --- | --- | --- | --- | --- |
| [#16](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/16) | Migration history: duplicate/edited-in-place migrations and replay safety. | High | `Dadzie15` | Closed | Keep the migration policy and fresh-database CI gate in force; do not reopen without new evidence. |
| [#97](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/97) | Root duplicates and temporary lint/type-check outputs; prevent scratch artifacts returning. | Medium | `Queen-lateefah`, `Asiedu-Messiah` | Open | Baseline audit first; remove only tracked files confirmed present. No application behavior change. |
| [#98](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/98) | Two CORS middleware definitions can make behavior depend on registration order. | Medium | `lankyghana` | Open | Check the registered middleware and preserve dev/prod behavior; verify by browser smoke test before merge. |
| [#99](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/99) | Payment controller/method size and testability in a sensitive state-transition path. | High | `lankyghana` | Closed | Completed; retain characterization and payment regression coverage for later payment work. |
| [#100](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/100) | Landing page section/component size and concentrated change history. | Medium | `Dadzie15` | Open | After #93 limits are agreed; preserve behavior and compare mobile, tablet and desktop rendering. |
| [#101](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/101) | Frontend toolchain and committed build-output policy must match the deployment path. | High | `Queen-lateefah` | Open | Coordinate with the architecture decision (#94) and deployment/CI work (#25); do not change build policy in isolation. |
| [#102](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/102) | Declared versus imported frontend packages; clean-install reproducibility. | Medium | `Queen-lateefah` | Open | Re-scan imports and PRD use before removing packages; require clean `npm ci` plus build. |
| [#103](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/103) | Ambiguous Laravel-migration stub headers in admin-metrics and assignment modules. | Medium | `abigailnanama` | Closed | Completed; keep the dashboard and assignment-flow evidence with the issue. |

## Proposed implementation order

This is a proposal for the Configuration Manager to confirm before the next refactoring batch. It follows dependencies and release risk rather than treating every item as independent:

1. Keep the completed migration, payment-controller and stub-header work (#16, #99, #103) protected by their existing regression checks.
2. Complete the low-risk root hygiene and CORS consolidation (#97, #98), verifying current `main` before deleting or changing anything.
3. Resolve frontend package reproducibility (#102) and settle the toolchain/build-output decision (#101) with #94 and #25 before changing deployment behavior.
4. Decompose the landing page (#100) after the coding standard (#93) is accepted and the visual regression evidence (#87) is ready.
5. Revisit open findings from architecture, performance and security reviews (#94, #105, #95) against the implementation and create/assign follow-up work through their existing owners.

**Configuration Manager agreement: pending.** The order is reviewable here but has not been represented as approved. Confirm the order on #96 before treating it as the shared phase schedule.

## Regression gate for refactoring

Every refactoring PR must:

1. Record current behavior and affected API/data/UI contracts before extraction or deletion.
2. Add or identify regression tests for the behavior being moved; sensitive payment, authorization, enrollment and migration paths require focused coverage.
3. Run the relevant frontend/backend tests, lint/type/build checks, and full regression suite required by the Definition of Done.
4. For UI decomposition, attach before/after captures at supported breakpoints. For database/query work, record query plans or counts under stated fixture conditions.
5. Link evidence and any remaining accepted risk on the child issue and PR. Do not merge while a required regression check fails.

The applicable PR review and completion rules remain [`CODE_REVIEW.md`](CODE_REVIEW.md) and [`DEFINITION_OF_DONE.md`](DEFINITION_OF_DONE.md).
