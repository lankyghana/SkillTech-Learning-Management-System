# Environments and Local Setup

Issue: [#24](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/24) — CM-05  
Owner: Member 2 — Configuration Manager (`Queen-lateefah`)

This is the **authoritative** guide for setting up the project and for the configuration of each environment. Where an older setup document disagrees with this one, this one is correct. Production release steps are in [`DEPLOYMENT.md`](./DEPLOYMENT.md).

## 1. The three environments

| | Development | Testing | Production |
|---|---|---|---|
| Purpose | Day-to-day work on a contributor's machine | Automated tests, locally and in CI | The live site |
| Runs on | Your machine: `php artisan serve` (:8000) and `npm run dev` (:5173) | Your machine and GitHub Actions (`.github/workflows/ci.yml`) | cPanel shared hosting |
| `APP_ENV` | `local` | `testing` (set by `backend/phpunit.xml`) | `production` |
| Database | SQLite file `backend/database/database.sqlite` | SQLite in memory (`:memory:`), rebuilt for every test | MySQL/MariaDB on the host |
| Configured by | `backend/.env`, copied from `backend/.env.example` | `backend/phpunit.xml` overrides on top of `backend/.env`; Vitest needs no variables | `backend/.env` on the server only; never committed |
| Frontend | Vite dev server, proxies `/api`, `/sanctum`, `/storage` to :8000 | Vitest with jsdom | Built bundle in `backend/public/app`, served by Laravel at `/app/` |
| Mail | `log` (written to `storage/logs`) | `array` (kept in memory) | Real SMTP |
| Payments | Paystack **test** keys, or none | No gateway calls; tests fake them | Paystack **live** keys |

There is no separate staging server at present. If one is added, it uses the production values below with its own database, its own domain and Paystack test keys.

## 2. Local development setup

Follow these steps on a fresh machine. Nothing here depends on a particular user's folders.

### 2.1 Prerequisites

| Tool | Version | Notes |
|---|---|---|
| Git | any recent | |
| PHP | **8.2 or newer** | Extensions: `mbstring`, `pdo_sqlite`, `sqlite3`, `zip`, `intl`, `gd` (the same set CI installs) |
| Composer | 2.x | |
| Node.js | **18 to 24**; CI uses 18, set in `.nvmrc` (#25) | npm comes with it. **Node 25 and newer are not supported yet**: their built-in `localStorage` hides the one the frontend tests rely on, so most test files fail to load. Upgrading is tracked in #106. |

### 2.2 Get the code

```bash
git clone https://github.com/lankyghana/SkillTech-Learning-Management-System.git
cd SkillTech-Learning-Management-System
```

### 2.3 Backend

From `backend/`:

```bash
composer install
php -r "file_exists('.env') || copy('.env.example', '.env');"
php artisan key:generate
php -r "file_exists('database/database.sqlite') || touch('database/database.sqlite');"
php artisan migrate
php artisan db:seed
php artisan serve
```

The `php -r` lines work the same on Windows, macOS and Linux.

`db:seed` creates the administrator named by `DEFAULT_ADMIN_*` in `backend/.env`, if set, and, in development only, a student account `test@example.com`. Its password is `SEED_TEST_USER_PASSWORD`, or a generated one printed in the terminal.

To create the first administrator, set `DEFAULT_ADMIN_EMAIL` and `DEFAULT_ADMIN_PASSWORD` in `backend/.env` (outside local development the password needs at least 12 characters), then run:

```bash
php artisan app:bootstrap-admin
```

Queued work (notification emails, reminders) needs a worker in a second terminal: `php artisan queue:work`.

### 2.4 Frontend

From the repository root, in another terminal:

```bash
npm ci
npm run dev
```

Open http://localhost:5173. No frontend variables are needed: the dev server forwards API calls to Laravel on :8000.

### 2.5 Check it works

1. http://localhost:5173 shows the public site.
2. Sign in as `test@example.com`, or as the administrator you created.
3. `npm run test:run` (root) and `composer test` (`backend/`) both pass. See §3.

### 2.6 Shortcuts

`composer setup` in `backend/` runs `composer install`, copies `.env`, generates the key, runs the migrations, installs the frontend packages and builds the frontend. It does not create the SQLite file or seed, so do those two steps from 2.3 first. `composer dev` starts the API, a queue worker, the log viewer and Vite together. It uses `php artisan pail`, which needs the `pcntl` extension, so it does not work on Windows; there, use the separate commands above.

## 3. Testing environment

The testing environment is the same locally and in CI, so a test that passes on your machine passes in CI.

| Suite | Command | Configuration |
|---|---|---|
| Backend (PHPUnit) | `composer test` in `backend/` | `backend/phpunit.xml` forces `APP_ENV=testing`, in-memory SQLite, `array` cache, mail and session, `sync` queue and `BCRYPT_ROUNDS=4`. It still needs a `backend/.env` with an `APP_KEY`: CI copies `.env.example` and runs `php artisan key:generate`. |
| Frontend (Vitest) | `npm run test:run` at the root | `vitest.config.ts`: jsdom, `src/setupTests.ts`. No variables. |
| Lint and types | `npm run lint`, `npm run typecheck`, `composer lint` | No variables. |

Tests never call Paystack or send mail, so no secrets are needed in the testing environment, locally or in CI.

`backend/tests/Unit/EnvExampleTest.php` fails if this project's configuration reads a variable that `backend/.env.example` does not list, or if code outside `config/` calls `env()`. That keeps the example file complete.

## 4. Variable reference

All runtime configuration lives in **`backend/.env`**. That includes the frontend's `VITE_*` variables, because `vite.config.ts` sets `envDir: './backend'`. The root [`.env.example`](../.env.example) documents the frontend variables but is not read by anything.

The complete list, with comments, is [`backend/.env.example`](../backend/.env.example). The table below covers every variable whose value differs between environments or that must be set. Variables not listed keep the example's value in every environment. Laravel's own optional settings (Redis, SQS, Slack logging and so on) are not used by this project and keep their defaults from `config/*.php`.

**Secret** means the value must never be committed, pasted in an issue or put in a `VITE_*` variable.

### 4.1 Application and security

| Variable | Purpose | Secret | Development | Testing | Production |
|---|---|---|---|---|---|
| `APP_NAME` | Name in emails and the page title | No | `Laravel` or any | as `.env` | `SkillTech` |
| `APP_ENV` | Environment name; turns production safeguards on | No | `local` | `testing` (phpunit.xml) | `production` |
| `APP_KEY` | Encrypts cookies, sessions and stored gateway keys | **Yes** | `php artisan key:generate` | generated in CI | generated once on the server; keep it when redeploying, or stored data becomes unreadable |
| `APP_DEBUG` | Shows stack traces | No | `true` | as `.env` | **`false`** |
| `APP_URL` | The site's own address | No | `http://localhost:8000` | as `.env` | `https://<domain>` |
| `FRONTEND_URL` | Base for links in emails (payment return, activation); defaults to `APP_URL` | No | unset | unset | unset (single origin) or `https://<domain>` |
| `FORCE_HTTPS` | Redirect HTTP to HTTPS; defaults to on in production | No | `false` | as `.env` | unset (on) |
| `TRUSTED_PROXIES` | Proxies allowed to state the client address and scheme | No | empty | empty | only confirmed proxy/CDN addresses |
| `SESSION_SECURE_COOKIE` | Send cookies only over HTTPS; defaults to on in production | No | `false` | as `.env` | unset (on) |
| `CORS_ALLOWED_ORIGINS` | Origins allowed to call the API from a browser | No | `http://localhost:5173,http://127.0.0.1:5173` | as `.env` | `https://<domain>` |
| `SANCTUM_STATEFUL_DOMAINS` | Hosts that get cookie sessions | No | unset (default) | unset | unset, unless the SPA is on another host |
| `LOG_LEVEL` | Minimum log level | No | `debug` | as `.env` | `error` or `warning` |

### 4.2 Database, queue, cache, session

| Variable | Purpose | Secret | Development | Testing | Production |
|---|---|---|---|---|---|
| `DB_CONNECTION` | Database driver | No | `sqlite` | `sqlite` (phpunit.xml) | `mysql` |
| `DB_DATABASE` | SQLite file, or database name | No | `database/database.sqlite` | `:memory:` (phpunit.xml) | host database name |
| `DB_HOST`, `DB_PORT`, `DB_USERNAME` | Database server | No | unset | unset | from cPanel |
| `DB_PASSWORD` | Database password | **Yes** | unset | unset | from cPanel |
| `QUEUE_CONNECTION` | Where queued jobs go | No | `database` | `sync` (phpunit.xml) | `database`, with the cron/worker in [`QUEUE.md`](./QUEUE.md) |
| `CACHE_STORE` | Cache backend | No | `database` | `array` (phpunit.xml) | `database` |
| `SESSION_DRIVER` | Session storage | No | `database` | `array` (phpunit.xml) | `database` |

### 4.3 Mail and notifications

| Variable | Purpose | Secret | Development | Testing | Production |
|---|---|---|---|---|---|
| `MAIL_MAILER` | Mail transport | No | `log` | `array` (phpunit.xml) | `smtp` |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_SCHEME` | SMTP server | No | unused | unused | from the mail provider |
| `MAIL_PASSWORD` | SMTP password | **Yes** | unused | unused | from the mail provider |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Sender | No | example values | as `.env` | a real address on the domain |
| `NOTIFICATIONS_MAIL_ENABLED` | Also email in-app notifications | No | `false` | as `.env` | `true` once mail and the queue work |

### 4.4 Payments and currency

| Variable | Purpose | Secret | Development | Testing | Production |
|---|---|---|---|---|---|
| `PLATFORM_CURRENCY` | Default currency | No | `GHS` | as `.env` | `GHS` (required) |
| `SUPPORTED_CURRENCIES`, `CURRENCY_ALIASES` | Optional currency list and legacy code mapping | No | unset | unset | as needed |
| `PAYMENT_GATEWAY` | Active gateway | No | `paystack` | as `.env` | `paystack` |
| `PAYSTACK_PUBLIC_KEY` | Paystack public key | No (public, but environment-specific) | `pk_test_…` or empty | empty | `pk_live_…` |
| `PAYSTACK_SECRET_KEY` | Paystack secret key; also verifies webhooks | **Yes** | `sk_test_…` or empty | empty | `sk_live_…` |
| `BULKCLIX_BASE_URL`, `BULKCLIX_API_KEY` | Bulkclix gateway; disabled until it is complete (ADR-005) | Key: **Yes** | empty | empty | empty |

Values saved on the admin gateway screen take precedence over these.

### 4.5 Administrators and accounts

| Variable | Purpose | Secret | Development | Testing | Production |
|---|---|---|---|---|---|
| `ADMIN_EMAILS` | Protected administrator addresses (legacy single form: `ADMIN_EMAIL`) | No | optional | unset | **set** |
| `DEFAULT_ADMIN_EMAIL`, `DEFAULT_ADMIN_NAME` | First administrator for `app:bootstrap-admin` / `db:seed` | No | optional | unset | set for the first run, then remove |
| `DEFAULT_ADMIN_PASSWORD` | Its password; at least 12 characters outside local development | **Yes** | optional | unset | set for the first run, then **remove** |
| `SEED_TEST_USER_PASSWORD` | Password of the development test student | **Yes** (low risk) | optional | unset | not used; the seeder skips it |
| `TOKEN_IDLE_MINUTES`, `TOKEN_LIFETIME_MINUTES`, `ADMIN_TOKEN_IDLE_MINUTES`, `ADMIN_TOKEN_LIFETIME_MINUTES`, `ADMIN_INVITATION_MINUTES`, `EMAIL_VERIFICATION_MINUTES` | Session and link lifetimes | No | defaults | defaults | defaults unless policy changes |

### 4.6 Frontend (`VITE_*`, build time)

These are compiled into the JavaScript bundle when `npm run build` or `npm run dev` runs, and are visible to every visitor.

| Variable | Purpose | Secret | Development | Testing | Production |
|---|---|---|---|---|---|
| `VITE_APP_NAME` | Display name | No — never | `"${APP_NAME}"` | unset | `"${APP_NAME}"` |
| `VITE_API_URL` | API base for `src/lib/api.ts`, including `/api` | No — never | unset | unset | unset (single origin) |
| `VITE_API_BASE_URL` | API origin for `src/services/apiClient.ts`, without `/api` | No — never | unset | unset | unset (single origin) |

## 5. CI configuration and secrets

CI runs the testing environment from §3 and needs no secrets. The `Build` job reads one optional repository secret, `VITE_API_URL`, and falls back to `http://localhost:8000/api`. That build only checks that the frontend compiles and is not deployed. Repository secrets are managed under *Settings → Secrets and variables → Actions* by the administrator.

## 6. Rules

1. `.env` files are never committed; `.gitignore` excludes them. Only `.env.example` files are tracked.
2. A change that reads a new variable adds it to `backend/.env.example` with a comment, and to §4 when its value differs by environment. `EnvExampleTest` enforces the first part.
3. Code reads settings through `config()`, never `env()` outside `config/`, so `php artisan config:cache` is safe.
4. Production secrets live only in the server's `backend/.env`. Anyone who rotates one records the date, not the value, in the related issue.
5. Documentation never refers to an individual's file system. Use paths relative to the repository root.
