# Quick Start

Prerequisites: Git, PHP 8.2+ with Composer, Node.js 18+. Full details and troubleshooting: [`ENVIRONMENTS.md`](./ENVIRONMENTS.md).

**Terminal 1: backend** (from `backend/`)

```bash
composer install
php -r "file_exists('.env') || copy('.env.example', '.env');"
php artisan key:generate
php -r "file_exists('database/database.sqlite') || touch('database/database.sqlite');"
php artisan migrate
php artisan db:seed
php artisan serve
```

**Terminal 2: frontend** (from the repository root)

```bash
npm ci
npm run dev
```

Open http://localhost:5173 and sign in as `test@example.com`; the password is printed by `db:seed`.

## Common commands

| Where | Command | Does |
|---|---|---|
| root | `npm run dev` | Frontend dev server on :5173 |
| root | `npm run build` | Production build into `backend/public/app` |
| root | `npm run lint` / `npm run typecheck` | ESLint / TypeScript checks |
| root | `npm run test:run` | Frontend tests (Vitest) |
| `backend/` | `php artisan serve` | API on :8000 |
| `backend/` | `composer test` | Backend tests (PHPUnit) |
| `backend/` | `composer lint` | PHP style check (Pint) |
| `backend/` | `php artisan queue:work` | Process queued jobs |
