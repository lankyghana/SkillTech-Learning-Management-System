# Migration Policy and History Record

**Issues:** #16 (DATA-03) migration management and duplicate migrations, coordinated with #20
**Owner:** Dadzie15 (Member 7, Database)
**Date:** 30 November 2026

This document has two parts.

* **Part A** is the policy every migration must follow from now on.
* **Part B** records what #16 changed in the existing migration history, why, and how it was verified.

---

## Part A: Migration policy

### A1. Never edit a merged migration

Once a migration is merged to `main`, its file is **frozen**. That includes its name and its `up()` and `down()` bodies.

* Corrections are made with a **new** migration that has a new timestamp.
* Laravel records each migration by file name. An edited file never runs again on a database that has already run it. The databases then drift apart without warning: a fresh install gets one schema, production has another.
* The only exceptions are the ones in A7, and they need Member 7's approval.

### A2. Naming

* Create files with `php artisan make:migration`. Never hand-type a timestamp.
* Use the form `YYYY_MM_DD_HHMMSS_<verb>_<object>_table.php`, where the verb is one of:
  * `create_<table>_table`: creates exactly one table.
  * `add_<columns>_to_<table>_table`: adds columns or indexes.
  * `change_<column>_in_<table>_table` / `drop_<column>_from_<table>_table`.
  * `backfill_<what>_in_<table>_table`: a data-only change (see A3).
* **Every timestamp is unique.** Laravel sorts migrations by file name, so two files with the same timestamp run in alphabetical order, not in the order they were written. Part B, item B2 shows the failure this causes.
* **One table is created by exactly one migration.** Before you add a `create_` migration, search for the table: `git grep "Schema::create('<table>'"`.
* Do not wrap new work in `Schema::hasTable()` or `hasColumn()` guards to "cope with" databases in an unknown state. Guards hide drift instead of fixing it. If a database differs from the migration history, report it to Member 7.

### A3. Content rules

* One concern per migration: one table, or one feature's columns on one table.
* Keep schema changes and data changes (backfills) in **separate** migrations.
* Do not use Eloquent models inside migrations. Use `DB::table()`. A model can change later and break an old migration.
* Every `down()` exactly reverses its own `up()`:
  * Drop the indexes and foreign keys that `up()` created **before** dropping their columns. MySQL/MariaDB keep a shortened index after its column is dropped, and SQLite refuses to drop an indexed column at all.
  * Drop only what this migration created.
* Every foreign key states its delete rule explicitly, following `docs/database/DB_DESIGN.md` §11.
* Indexed or unique strings are at most 191 characters (`Schema::defaultStringLength(191)`).
* Status values are `string` columns, not database `enum`s (DB_DESIGN.md §1).

### A4. Review gate (Member 7)

Team Collaboration Rule 4: Member 7 reviews every database change before it is merged.

1. Any PR that adds or changes a file under `backend/database/migrations/` requests review from **Dadzie15**.
2. Add the **`qd-required`** label when the migration changes or backfills existing rows, changes a delete rule, drops anything, or edits an existing migration (A7). The Quality & Debt Lead then reviews it as well.
3. The PR description states:
   * what changes;
   * whether existing rows are touched;
   * the output of the checks in A5;
   * for `qd-required` PRs, how the change was tested against existing data (#20).
4. New tables and columns also update `docs/database/DB_DESIGN.md` in the same PR.

### A5. Checks before opening the PR

Run these against an **empty MySQL/MariaDB database** (production runs on MySQL; SQLite is not enough):

```bash
php artisan migrate:fresh     # every migration runs from empty
php artisan migrate:rollback  # every down() runs
php artisan migrate           # everything runs again after rollback
php artisan migrate:status    # nothing pending, nothing failed
```

For a single new migration, also run `php artisan migrate:rollback --step=1` and then `php artisan migrate`.

CI runs the same checks under #25.

### A6. Migrations proposed but not approved

A migration that needs Member 7's approval before it runs (for example `restrict_historical_record_deletes`) goes in `backend/database/migrations-proposed/`. Laravel does not read that folder. Once it is approved, the file is moved into `migrations/` **with a new timestamp** in the same PR that approves it.

### A7. Exceptions: when an existing migration may be changed

An existing migration may be changed only to repair history, with Member 7's approval, the `qd-required` label and an entry in Part B. Only two kinds of change are allowed:

1. **A change that leaves the final schema identical.** This is proved by comparing the schema before and after (B5). Such a change can fix a fresh install without affecting any database that has already run the file.
2. **A change to `down()` only.** It cannot affect any database that has already run `up()`.

Renaming a merged migration is **not** allowed. Laravel would see a new name and run it again on every existing database.

---

## Part B: Record of the #16 history repair

### B1. Findings (from #15 and reproduced for #16)

The checks were run on MariaDB 10.11 with `defaultStringLength(191)`.

| # | Finding | Effect |
|---|---|---|
| F1 | `2025_11_21_040211_add_custom_fields_to_users_table` is an empty `make:migration` stub. `040217` is the real migration. | Confusing; no schema effect |
| F2 | `2025_11_21_040218_create_course_modules_table` has the same timestamp as `…040218_create_courses_table` and sorts first (`course_` < `courses`). It declares a foreign key to `courses`, which does not exist yet. | **`php artisan migrate` from empty fails on MySQL/MariaDB:** `errno: 150 "Foreign key constraint is incorrectly formed"` |
| F3 | `2026_01_03_120020_create_course_modules_table` creates `course_modules` again when it is missing; otherwise it adds an index. On every real database the table already exists, so it only adds the index. | Two migrations can create the same table |
| F4 | `2026_01_06_000001_add_balance_fields_to_enrollments_table::down()` drops columns but not the indexes on them. | Rolling back and re-running it fails: `Duplicate key name 'enrollments_student_id_course_id_balance_due_index'` |
| F5 | Six other `down()` methods drop indexed columns without dropping the index first. | Rollback fails on SQLite: `error in index courses_slug_unique after drop column` |

### B2. What changed

| File | Change | Kind (A7) |
|---|---|---|
| `2025_11_21_040211_add_custom_fields_to_users_table.php` | **Deleted** | It never changed the schema. Existing databases keep a harmless row for it in the `migrations` table, and Laravel ignores rows that have no file |
| `2025_11_21_040218_create_course_modules_table.php` | Removed the foreign key to `courses` (the table, columns and `course_id` index are unchanged) | 1: final schema identical |
| `2025_11_21_040218_create_courses_table.php` | `up()` adds the `course_modules.course_id → courses.id` foreign key (same name `course_modules_course_id_foreign`, same `cascade` rule) right after creating `courses`. `down()` drops that key before dropping `courses` | 1: final schema identical |
| `2026_01_03_120020_create_course_modules_table.php` | Removed the unreachable "create the table" branch. It now only adds `course_modules_course_order_index`, which is what it has always done on every real database. A comment explains the name | 1: final schema identical |
| `2026_01_06_000001_add_balance_fields_to_enrollments_table.php` | `down()` drops its two indexes before its columns | 2: `down()` only |
| `2026_01_02_000002_add_reference_gateway_to_payments_table.php` | `down()` drops `payments_reference_unique` first, if present | 2: `down()` only |
| `2026_01_03_120000_add_published_price_minor_duration_and_image_paths_to_courses.php` | `down()` drops `courses_published_index` and `courses_price_minor_index` first, if present | 2 |
| `2026_01_03_120010_add_amount_minor_to_payments.php` | `down()` drops `payments_amount_minor_index` first, if present | 2 |
| `2026_01_06_000002_add_payment_type_to_payments_table.php` | `down()` drops `payments_payment_type_index` first, if present | 2 |
| `2026_01_07_000001_add_verify_token_to_payments_table.php` | `down()` drops both token indexes first, if present | 2 |
| `2026_01_14_000001_add_slug_to_courses_table.php` | `down()` drops `courses_slug_unique` first, if present | 2 |

No file was renamed. No migration was added. No existing row is touched.

### B3. Why this approach

These were the alternatives considered:

* **Rename the 2025 `course_modules` file so that it sorts after `courses`.** Rejected. Every existing database would see a "new" migration and try to create `course_modules` again. Guarding it with `hasTable` would make a later rollback on production drop the live table.
* **Add a new migration that creates `course_modules` after `courses`.** Rejected. It still leaves the 2025 file running first. On existing databases, rolling back the new migration would drop the live table.
* **Turn off foreign-key checks during migrate.** Rejected. That hides the ordering problem instead of fixing it, and it does not help rollback.

Moving the one foreign key into the `courses` migration fixes both directions: `courses` is created before the key is added, and the key is dropped before `courses` is dropped. Because both files have already run on every existing database, those databases are unaffected.

### B4. Effect on existing databases (coordination with #20)

* `php artisan migrate` on an existing database reports **"Nothing to migrate"**. No file is new, and changed files are not run again.
* The schema of an existing database is **identical** to that of a fresh install (B5).
* The only difference is the leftover `migrations` row for the deleted `040211` stub. It is harmless and may be left in place. To remove it deliberately: `DELETE FROM migrations WHERE migration = '2025_11_21_040211_add_custom_fields_to_users_table';`

### B5. Verification

These checks were run with PHP 8.3 and Laravel 13 against MariaDB 10.11 and SQLite, on 30 November 2026. They also need re-running on the team's own setup (A5) and in CI (#25).

| Check | Before #16 | After #16 |
|---|---|---|
| `migrate` from an empty MariaDB database | **Fails** at `040218_create_course_modules_table` (errno 150) | Passes, 37 migrations |
| Schema compared with a database built the way existing ones were (`mysqldump --no-data`, diffed) | n/a | **Identical** |
| `migrate:rollback` of everything, then `migrate` (MariaDB) | Could not start | Passes |
| From fresh, `migrate:rollback --step=N` then `migrate`, for every N from 1 to 37 (MariaDB) | Fails whenever the rollback includes `2026_01_06_000001` but not the `enrollments` table itself, for example N = 8 (F4) | Passes for all 37 |
| The same for every N (SQLite) | Fails (F5) | Passes for all 37 |
| `migrate` on a simulated existing database (built from the old files) | n/a | "Nothing to migrate", 0 pending |

### B6. Remaining work, not in #16

* `restrict_historical_record_deletes` is still in `migrations-proposed/`. Approving it belongs to #20 (A6).
* Redundant indexes (#15 §5.4) are left as they are. Dropping them is a schema change, which needs its own new migration and the `qd-required` label.
* The data-only migration `2026_01_06_120000_set_default_enrollment_fee_to_50` uses the `Setting` model, which breaks rule A3. It is frozen under A1 and works today. If it ever breaks, replace it with a new migration or a seeder.
