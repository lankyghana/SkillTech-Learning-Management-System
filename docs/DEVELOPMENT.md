# Coding Standards

This document is the single authoritative coding standard for the Cohort Enrollment Platform. It supersedes conflicting style notes in `.assistant_rules.json`, `CONTRIBUTING.md`, release notes, and older setup guides. When a repository file disagrees with this document, this document wins.

## 1. Source of Truth

| Area | Canonical choice | Do not use |
| --- | --- | --- |
| Frontend build | Repository-root `package.json`, `vite.config.ts`, `tsconfig.json` | A second npm/Vite setup under `backend/` |
| Backend build | `backend/composer.json`, `backend/artisan` | Frontend asset generation from Laravel views |
| Frontend lint | `.eslintrc.cjs` via `npm run lint` | Ad-hoc formatting tools or untracked lint dumps |
| Backend format | `backend/pint.json` via `composer lint` | Manual style drift |
| CI | `.github/workflows/ci.yml` | Checks that only run locally |

All frontend commands run from the repository root. All backend commands run from `backend/` unless prefixed with `npm --prefix ..`.

## 2. Frontend Conventions

### 2.1 Language and structure

- Use TypeScript for every new `.ts`/`.tsx` file.
- Keep `strict` enabled in `tsconfig.json`; do not weaken it.
- Prefer `interface` for object shapes and `type` for unions, intersections, and mapped types.
- Use `unknown` instead of `any` for values that must be narrowed before use.
- Type API responses and form values explicitly.
- Keep components focused on one responsibility; extract reusable logic into hooks under `src/hooks`.

### 2.2 Naming and exports

| Item | Convention | Example |
| --- | --- | --- |
| Components | `PascalCase.tsx` | `CourseCard.tsx` |
| Component files with multiple components | `PascalCase.tsx` with a single primary export | `CourseForm.tsx` |
| Hooks | `useCamelCase.ts` | `useCurriculum.ts` |
| Utilities and types | `camelCase.ts` | `formatDate.ts`, `payment.ts` |
| Reusable components/hooks/utils | Named export | `export const Button = ...` |
| Route pages and app entry | Default export where lazy loading expects it | `export default StudentDashboard` |

Do not add a second `package.json`, Vite config, or Tailwind config under `backend/`.

### 2.3 Components and hooks

- Use function components and hooks; do not add new class components.
- Keep hooks at the top level only; follow `react-hooks` lint rules.
- Put data-fetching side effects in a custom hook or service call, not in render helpers.
- Keep loading, empty, error, and success states explicit.
- Use accessible markup: meaningful labels, alt text, keyboard-operable controls, and no redundant ARIA roles.

### 2.4 State

- Use local state for form inputs, modals, dropdowns, and other component-only UI state.
- Use Zustand only for state shared across routes, such as authenticated user, enrollment intent, and platform-wide settings.
- Do not duplicate server data into Zustand when a component or hook can own it.
- Do not put derived values in state when they can be computed during render.

### 2.5 Forms and validation

- Use React Hook Form for multi-field forms and Zod schemas when validation rules are shared or reused.
- Validate at the boundary: user input in the UI, and the same business constraints again in Laravel.
- Show field-level errors from the form state instead of ad-hoc alert text.

### 2.6 Styling

- Use the repository-root Tailwind 3 configuration.
- Prefer composition with existing UI components over one-off CSS.
- Use design tokens from `tailwind.config.js`; avoid hard-coded colors when a token exists.
- Use `clsx`/`tailwind-merge` for conditional class composition.

### 2.7 Tests

- Place frontend tests in `src/**/__tests__` or colocated `*.test.tsx` files.
- Test user-visible behavior, not implementation details.
- Mock network boundaries in `src/test` helpers rather than inside every test.
- New or changed behavior must have a test when practical.

## 3. Backend Conventions

### 3.1 Structure

| Concern | Location | Convention |
| --- | --- | --- |
| HTTP entry points | `app/Http/Controllers` | `FooController`, resource methods (`index`, `store`, `show`, `update`, `destroy`) |
| Middleware | `app/Http/Middleware` | One responsibility per middleware |
| Policies | `app/Policies` | `FooPolicy`; authorization stays out of views and blade templates |
| Reusable domain helpers | `app/Support` | `FooSupport`, `FooGateway`, or a narrow service class |
| Mail | `app/Mail` | `FooMail` |
| Database models | `app/Models` | Singular `Model` names |
| API routes | `routes/api.php` | Resource-style paths, plural nouns |

Controllers should translate HTTP to domain work. Move logic out of a controller when it performs multiple writes, coordinates more than one external system, is reused, or makes the method exceed the size limit below.

### 3.2 Validation and authorization

- Use `$request->validate()` for simple endpoint-specific rules.
- Extract a FormRequest when rules are reused, conditional, or combined with authorization.
- Apply authorization through policies and middleware; do not scatter role checks through controllers.
- Never trust client-supplied role, status, price, or ownership fields.

### 3.3 Data and responses

- Use Eloquent with explicit `fillable` fields and relationships; avoid mass-assignment surprises.
- Return consistent JSON shapes from API controllers.
- Keep payment and enrollment state transitions in one place so retries cannot double-charge or double-enroll.
- Wrap external payment gateway failures in a domain-level error rather than leaking raw provider responses.

### 3.4 Testing

- Feature tests cover HTTP behavior and authorization.
- Unit tests cover standalone support classes and calculations.
- Tests use the SQLite in-memory configuration in `backend/phpunit.xml`.
- `backend/phpunit.xml` sets `memory_limit` to 2G. The full suite outgrows the 128M default of a stock `php.ini` (memory builds up across the whole run, so a single test file passes on its own), and no `-d memory_limit=...` flag is needed.
- The two `Concurrency` suites need a real MySQL server and are not part of `composer test`; run them separately before a release that changes payment locking.
- New business rules require a test that fails without the change.

## 4. Size Limits

Limits exclude blank lines and comments.

| Artifact | Limit | Rationale |
| --- | --- | --- |
| Frontend file (`.ts`/`.tsx`) | 500 lines | Keeps files reviewable in one pass and makes ownership clear. |
| Frontend function/component | 300 lines | JSX is verbose; 300 lines is the largest body that remains easy to reason about without splitting view, data, and handlers. |
| Backend controller/method | Controller 200 lines; method 80 lines | Controllers should remain thin orchestration. Larger methods hide business rules and make authorization mistakes easier. |
| Backend class | 300 lines | A class above this size usually owns more than one responsibility. |

Legacy exceptions are technical debt, not precedent:

| File | Exception |
| --- | --- |
| `src/pages/public/LandingPage.tsx` | 1000 lines |
| `src/pages/student/Dashboard.tsx` | 1000 lines/file, 700 lines/function |
| `src/pages/admin/CourseCurriculum.tsx` | 400 lines/function |
| `src/pages/onboarding/SelectCourse.tsx` | 400 lines/function |
| `backend/public/app/**` | Committed production build retained only for the cPanel deployment path in `.cpanel.yml` |

Do not add to these files without reducing their size. Never hand-edit generated assets; regenerate them only in release commits that intentionally update the cPanel build. When a legacy exception is touched, split out a hook, section component, service, or policy as part of the change.

## 5. Enforcement

Frontend commands, from the repository root:

```bash
npm run lint
npm run lint:fix
npm run typecheck
npm run test:run
npm run build
```

Backend commands, from `backend/`:

```bash
composer lint
composer lint:fix
composer test
```

CI runs:

- Frontend ESLint and TypeScript type check.
- Frontend production build.
- Laravel Pint format check.
- Laravel test suite.

| Rule family | Automated enforcement | Review responsibility |
| --- | --- | --- |
| TypeScript correctness | `tsc --noEmit` in CI and the production build | Do not weaken `strict` to bypass an error. |
| Frontend hooks, accessibility and size limits | ESLint (`no-explicit-any`, `react-hooks`, `jsx-a11y`, `max-lines`, `max-lines-per-function`) in CI | Keep any legacy exception documented below and do not increase it. |
| PHP formatting | Laravel Pint in CI using `backend/pint.json` | Keep framework conventions and imports readable. |
| PHP controller/class/method size | Review gate; Pint does not enforce line counts | Check the 200-line controller, 300-line class and 80-line method limits during review. Record an existing exception and its child issue in the technical debt register; do not grow it. |

The frontend and backend tool choices are deliberate: ESLint provides the repository's component/function size checks; Pint supplies the Laravel formatting standard. The PHP size limits remain review-enforced rather than CI-enforced because existing legacy controllers exceed the new limits. Do not describe those PHP limits as an automated check until a baseline-aware checker is added.

If `npm run lint` stops with "Failed to load plugin 'jsx-a11y'", the local `node_modules` is older than `package.json`. `eslint-plugin-jsx-a11y` is declared there and in `package-lock.json`, so run `npm ci` to install what the lockfile lists. Nothing needs to change in the repository.

Frontend tests wait up to 5 seconds for something to appear (`asyncUtilTimeout` in `src/setupTests.ts`), because the files run in parallel and a busy machine can take longer than the 1 second default. A test that passes is not slower for it.

## 6. Definition of Done

Before opening a pull request:

- [ ] Changes follow this document.
- [ ] `npm run lint`, `npm run typecheck`, and `npm run build` pass.
- [ ] `composer lint` and `composer test` pass.
- [ ] New behavior has tests where practical.
- [ ] No secrets, unintended build artifacts, or lint dumps are committed.
- [ ] Legacy size exceptions were not increased.
- [ ] The PR description links to this standard and notes any deliberate deviation.

## 7. Review and Acceptance

This standard requires review and acceptance by the Modernization Leads before it is treated as final.

For issue #93, review must confirm both the documented conventions and the enforcement coverage above. The Modernization Leads' acceptance records below must be completed by those reviewers; a pending row is not an approval.

| Reviewer | Area | Decision | Date |
| --- | --- | --- | --- |
| Modernization Lead — Frontend | Sections 1, 2, 4, 5 | Pending |  |
| Modernization Lead — Backend | Sections 1, 3, 4, 5, 6 | Pending |  |

A PR that changes this standard must keep this table and must not be merged until both decisions are recorded as accepted.
