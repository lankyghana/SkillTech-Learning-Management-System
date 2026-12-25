# Laravel Migration Copy Instructions — superseded

> **This document is no longer accurate and has been replaced by [`ENVIRONMENTS.md`](./ENVIRONMENTS.md)** (issue #24).

This explained how to copy the migration drafts in `docs/laravel-migrations/` into a separate Laravel project during the November 2025 move from Supabase to Laravel. It described a Laravel project in a separate folder on one developer's machine. The backend now lives in this repository under `backend/`, with its migrations in `backend/database/migrations/`, so none of its steps or paths apply.

- Local setup, testing and production configuration: [`ENVIRONMENTS.md`](./ENVIRONMENTS.md)
- Production releases: [`DEPLOYMENT.md`](./DEPLOYMENT.md)
- Database schema: [`database/`](./database/)

The original text is kept in Git history for reference: `git log -p -- docs/MIGRATION_INSTRUCTIONS.md`.
