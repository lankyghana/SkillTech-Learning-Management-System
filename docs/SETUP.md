# Setup Guide

The setup guide has moved to **[`ENVIRONMENTS.md`](./ENVIRONMENTS.md)** (issue #24), which is the single authoritative setup path for the monorepo.

| You want to | Go to |
|---|---|
| Set up the frontend and backend on your machine | [`ENVIRONMENTS.md` §2 Local development setup](./ENVIRONMENTS.md#2-local-development-setup) |
| Run the tests | [`ENVIRONMENTS.md` §3 Testing environment](./ENVIRONMENTS.md#3-testing-environment) |
| Know what a variable does and its value per environment | [`ENVIRONMENTS.md` §4 Variable reference](./ENVIRONMENTS.md#4-variable-reference) |
| Create the first administrator | [`ENVIRONMENTS.md` §2.3 Backend](./ENVIRONMENTS.md#23-backend) |
| Release to production | [`DEPLOYMENT.md`](./DEPLOYMENT.md) |
| Configure Paystack | [`PAYMENT_SETUP.md`](./PAYMENT_SETUP.md) |

## Troubleshooting

**The SPA loads but every API call fails.** The Laravel server is not running on port 8000. Start it with `php artisan serve` in `backend/`. In development the Vite dev server forwards `/api` and `/sanctum` to it.

**A `VITE_*` setting has no effect.** Vite reads `backend/.env`, not a `.env` in the repository root (`vite.config.ts` sets `envDir: './backend'`). Restart `npm run dev` after changing it.

**Cannot open the admin area.** The account is not an administrator. Create the first one with `php artisan app:bootstrap-admin`; later administrators are invited from user management.

**Emails do not arrive in development.** That is expected: `MAIL_MAILER=log` writes them to `backend/storage/logs/laravel.log`.

**Errors on the server.** Check `backend/storage/logs` and the browser console, then open an issue with the **Bug report** template.
