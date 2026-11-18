# Lehman's Law of Increasing Complexity - evidence from Git history

**Law (paraphrased):** as an E-type system evolves its complexity increases, unless work is done to maintain or reduce it.

**Operationalisation and its limits.** No complexity analyser (cyclomatic, cognitive, coupling/cohesion tool) was run; the code was never executed or even installed.
Complexity is therefore assessed through **structural proxies measured identically at every version** plus **qualitative architectural evidence read from diffs**.
All proxies are crude (see `evidence/METHODOLOGY.md`): branch-token and import counts are regular-expression counts over raw text,
and "modules" is a directory count, not a design-level module count. Treat the numbers as *indicators of direction*, not as validated measurements.
Data: `metrics/VERSION_METRICS.csv`, `metrics/COMPLEXITY_PROXIES.csv`, `metrics/raw/COMPLEXITY_SERIES.csv`.

## Verdict
**Supported from V1 to V4; flat (not decreasing) from V4 to V6.** Every structural proxy rose while the system grew, and no deliberate complexity-reduction programme is visible - only two
events that removed or moved complexity (the Supabase layer, `ecff53f`; the landing-page consolidation, `b73e14b`). After V4 the system stopped growing, so complexity stopped rising,
and nothing was done to reduce it.

## Proxy measurements

| Proxy | V1 | V2 | V3 | V4 | V5 | V6 | Reading |
|---|---|---|---|---|---|---|---|
| Source modules (dirs with source) | 16 | 30 | 46 | 51 | 53 | 53 | ↑ 3.3× |
| Source files | 55 | 114 | 184 | 245 | 249 | 250 | ↑ 4.5× |
| Direct dependencies (declared) | 25 | 31 | 49 | 50 | 51 | 52 | ↑ 2.1× (jump = second toolchain at V3) |
| Mean file LOC | 50.8 | 84.1 | 58.4 | 78.2 | 77.4 | 78.3 | up, down at V3 (large `database.ts` removed), then flat |
| Files > 300 LOC | 1 | 2 | 1 | 7 | 7 | 8 | ↑ |
| Largest file (LOC) | 455 `schema.sql` | 1,252 `types/database.ts` | 350 `UserManagement.tsx` | 809 `LandingPage.tsx` | 834 `LandingPage.tsx` | 834 `LandingPage.tsx` | ↑ |
| Frontend branch tokens / KLOC | 48.6 | 89.7 | 92.5 | 119.8 | 121.9 | 120.5 | ↑ then flat |
| Backend (PHP) branch tokens / KLOC | n/a | n/a | 40.2 | 138.8 | 143.6 | 143.3 | ↑ 3.5× (V3→V4), then flat |
| Frontend `import` statements per file | 2.71 | 4.12 | 3.97 | 4.47 | 3.95 | 4.06 | ↑ then roughly flat† |
| Backend `use` statements per file | n/a | n/a | 2.79 | 3.68 | 3.79 | 3.81 | ↑ then flat |
| Architectural tiers | 2 (SPA + BaaS) | 2 (+ edge functions) | 3 (SPA + API + DB) | 3 + gateway strategy + middleware chain | = | = | ↑ |
| API route declarations | 0 | 0 | 28 | 59 | 60 | 61 | ↑ |

† The V5/V6 dip is partly an artefact: V5's `App.tsx` is empty, and V6's restored `App.tsx` uses `lazy(() => import(...))`, which the import-per-file regex does not count.

## Evidence that supports the law

1. **Structural growth with no matching pruning.** Modules 16 → 53, files 55 → 250, dependencies 25 → 52 (`VERSION_COMPARISON.md`).
2. **Rising control-flow density.** Backend branch tokens per KLOC 40.2 → 143.3 (V3 → V6) and frontend 48.6 → 120.5 (V1 → V6): later code is more conditional per line, in particular the payment/enrollment logic
   introduced in `3e8cb40`.
3. **God-class / long-method hotspots appear.** `PaymentController.php` is 566 lines at V4 (572 at V6); its `initiate()` method alone spans lines 88-315 (~227 lines). `LandingPage.tsx` is the
   largest file (809 → 834 LOC) after seven section components were merged into it (`b73e14b`); files above 300 LOC go from 1 to 8.
4. **Cross-cutting rules multiply.** Six access-control middleware classes (role, active enrollment, course started, balance cleared, plus session variants) and a gateway strategy
   (contract + manager + 2 gateways + settings class) were added in V4; configuration is mutable at run-time through an admin UI that edits `.env` (`EnvEditor`).
5. **Coexisting technologies.** Two front-end toolchains after V3 (root: Vite 5 / Tailwind 3; `backend/package.json`: Vite 7 / Tailwind 4 plus `laravel-vite-plugin`), and a committed compiled copy of the SPA (77 files at HEAD) that must be kept in step with the source.
6. **Accumulated redundancy and leftovers** (none was ever cleaned up through V6):
   * stale root `CourseController.php` (108 lines) beside the real 305-line controller (`ecff53f`);
   * two CORS middleware classes (`Cors.php`, `HandleCors.php`);
   * `course_modules` created by two migrations; `add_custom_fields_to_users_table` twice (one empty);
   * tracked lint dumps `tmp-eslint-output.json`, `tmp-sm-eslint.json`;
   * 3 declared-but-unreferenced runtime dependencies (`date-fns`, `jspdf`, `recharts`) and 1 imported-but-undeclared (`dompurify`);
   * "needs to be rewritten for Laravel API" stub headers still present in 2 files at V6;
   * a defect window where `App.tsx` was empty for 45 days (`a7cd864` → `1674d35`).
7. **Interface surface and coupling at the front/back boundary.** At V3 ten API endpoint families called by the frontend had no backend route, an inconsistency that took until V4 to close (`3e8cb40`).

## Evidence that contradicts the law, or shows complexity-reducing work

| # | Evidence | Commit | Effect |
|---|---|---|---|
| 1 | Removal of the BaaS data layer | `ecff53f` | 11 source files deleted incl. `src/types/database.ts` (1,252 LOC) and `src/services/supabase.ts`; frontend LOC −12.4%; Supabase references 28 → 0 files; 50 RLS policies, 13 triggers (11 in `schema.sql`, 2 in migrations) and 9 SQL functions retired. (But a whole new backend tier was added in the same commit: net files +70, modules +16.) |
| 2 | Consolidation of landing components | `b73e14b` | 7 files deleted, `LandingPage.tsx` +271: fewer files, but one 809-LOC file - complexity *moved*, not removed. |
| 3 | Strategy pattern for payment gateways | `3e8cb40` | Adding Bulkclix next to Paystack was done behind `PaymentGatewayContract`; a form of structural containment. |
| 4 | Lazy-loaded routes and manual chunking | `a7cd864` (build), `1674d35` (source) | Reduces load-time coupling; not a reduction in source complexity. |
| 5 | Settings read cache | `1674d35` | Replaces per-key queries with one cached map. |
| 6 | **Plateau after V4** | V4 → V6 | Modules 51 → 53, mean file LOC 78.2 → 78.3, backend branch tokens 138.8 → 143.3, files > 300 LOC 7 → 8: complexity stops climbing because growth stops (+2.2% LOC), not because of refactoring. |
| 7 | "refactor"-labelled commits are trivial | `0d94592`, `296fdca`, `f48bd94`, `9ea27c1`, `96c261e`, `af6276c`, `60779a8` | 7 commits, each a 1-3-line edit. No dedicated refactoring effort is visible in history. |
| 8 | Some proxies fall between versions | V2 → V3 mean file LOC 84.1 → 58.4; V4 → V5 imports/file 4.47 → 3.95 | Explained above by deletion of `database.ts` and the empty `App.tsx`/lazy-import artefact; not evidence of simplification. |

## Confounders and unavailable evidence
* The measure cannot distinguish *essential* complexity (more business rules: balances, gateways, roles) from *accidental* complexity (duplicates, stale files).
* The repository begins at an imported 55-file baseline; the earlier evolution of V1's complexity is unavailable, so "increase" is measured from V1 only.
* Test coverage, defect density, change-coupling and developer-comprehension data are unavailable; the app was never run.
* A 2 → 3 tier change (V3) is an architectural *discontinuity*; V2 → V3 proxies mix technologies and are not like-for-like.
* One developer account and an 8-month window.

## Assessment
For the period in which the system was actively evolving (V1 → V4) the proxies rise in step with size and the hotspots (`PaymentController`, `LandingPage`) show the typical
signature the law predicts, while the only deliberate simplification was the technology swap at V3 - and even that was accompanied by more modules than before. After V4
complexity is flat because change is almost absent. Lehman's qualifier ("unless work is done to maintain or reduce it") is **not satisfied** by any visible maintenance effort, so the law is
supported, with the caveat that the proxies are crude and the project is small and short-lived.
