# Migration Safety Procedure

**Issue:** #20 (DATA-08) Guarantee migration safety for existing student, course and payment records
**Owner:** Dadzie15 (Member 7, Database)
**Date:** 4 December 2026
**Depends on:** #16 (`docs/database/MIGRATIONS.md`)
**Coordinates with:** #108 (deployment backups and recovery), #114 (test evidence), #25 (CI)

The rule behind this document comes from the payment rule in the implementation plan:

> A schema change must never destroy or corrupt existing student, course, enrolment, payment, submission or grade records. Restricting access is not deleting history.

The tools it uses ship in the same PR:

| Tool | What it does |
|---|---|
| `php artisan db:snapshot <label>` | Read-only. Records the row count of every table, money/balance/score totals, and status breakdowns into `storage/app/db-snapshots/<label>.json` |
| `php artisan db:snapshot-compare <before> <after>` | Fails (exit code 1) if any table, row, total or status count in `<before>` is missing or different in `<after>`. New tables and columns are listed, not failed |
| `php artisan db:seed --class=RehearsalSeeder` | Loads representative data into an **empty** non-production database: 125 users, 8 courses, 219 enrolments (paid, part-paid, unpaid, failed), 190 payments, 328 submissions and 220 grades, plus edge cases. It inserts only the columns that exist, so it also works on older schemas |

---

## 1. Rules

These rules apply to every migration (they add to `MIGRATIONS.md` Part A).

**R1. Classify every migration** in its PR description as one of:

| Class | Meaning | Examples |
|---|---|---|
| **Safe** | Adds something; existing rows are untouched | new table; new nullable column; new index |
| **Data-changing** | Rewrites values in existing rows | backfills; status mapping; unit conversion |
| **Destructive** | Can remove or corrupt existing data, or weakens a protection | drop table/column; narrowing a type or length; making a column NOT NULL; changing a delete rule to `cascade`; truncating; dropping a unique key that guards payments |

**R2. Destructive and data-changing migrations need a recorded approval** before they merge:
* the `qd-required` label;
* approval from Member 7 (and the Quality & Debt Lead for `qd-required`);
* a row in the register (section 7).

**R3. Never drop data without a decision.** No migration drops a column or table that holds student, course, enrolment or payment data unless the register records:
* who decided;
* why;
* where the data went (archived table, export, or confirmed unused).

**R4. Backfill before NOT NULL.** A column becomes NOT NULL in three steps, in separate migrations or releases:
1. Add the column as nullable.
2. Backfill it, then verify that `SELECT COUNT(*) … WHERE col IS NULL` returns 0.
3. Only then change it to NOT NULL.

**R5. Backfills are idempotent and checked.** A backfill only fills empty values (`WHERE col IS NULL`), so running it twice changes nothing. It also stops, with a message, when the data does not reconcile (for example, a ledger total that differs from the current balance). It never guesses.

**R6. Rehearse before production.** Every release that contains migrations is rehearsed (section 4) and passes `db:snapshot-compare` before it reaches production.

---

## 2. Review checklist for a new migration (data-loss risk)

Member 7 runs through this list on every PR that touches `backend/database/migrations/`. The author pastes it into the PR description.

- [ ] Classified as Safe / Data-changing / Destructive (R1).
- [ ] No `dropColumn`, `dropIfExists`, `->change()`, `truncate`, `delete` or `update` on a table holding student, course, enrolment, payment, submission or grade data, or a register entry exists (R3).
- [ ] New NOT NULL columns on existing tables have a default or a prior backfill (R4).
- [ ] Backfills are idempotent and stop on mismatch (R5).
- [ ] Foreign keys follow `DB_DESIGN.md` §11. No new `cascade` from users, courses, enrolments or payments into history.
- [ ] `down()` reverses `up()`. If rolling back would discard data written after the deploy, that is stated in the PR.
- [ ] The rehearsal (section 4) passed, and the output is attached to the PR.

---

## 3. Production migration procedure

Follow these steps for every release that contains migrations. The person deploying records each step in the release notes (#108).

**Before the window**

1. Rehearse this release on a copy of production (section 4). Do not continue until `db:snapshot-compare` passes.
2. Check the pending migrations and the SQL they will run:
   ```
   php artisan migrate:status
   php artisan migrate --pretend
   ```
   Check that the list matches the PR(s) being released and that nothing unexpected drops or alters a table.

**In the window**

3. Put the site in maintenance mode, so no payments or submissions arrive mid-migration: `php artisan down`.
4. **Back up.**
   * With shell access: `mysqldump --single-transaction --routines --triggers --default-character-set=utf8mb4 -u <user> -p <database> > skilltech-<YYYYMMDD-HHMM>.sql`.
   * On shared hosting, use the control panel's backup or phpMyAdmin → Export → SQL instead.
   * Store the file off the server (#108).
5. **Verify the backup.** Restore it into an empty scratch database, then snapshot both and compare:
   ```
   php artisan db:snapshot prod-before        # against production
   php artisan db:snapshot backup-restored    # against the scratch database
   php artisan db:snapshot-compare prod-before backup-restored
   ```
   A backup that has not been restored and compared does not count as a backup.
6. Run the migrations: `php artisan migrate --force`.
7. Take a snapshot and compare it with the one before:
   ```
   php artisan db:snapshot prod-after
   php artisan db:snapshot-compare prod-before prod-after
   ```
   For a release with a registered data-changing or destructive migration, the comparison may list expected differences. Each must match its register entry exactly. Anything else means **stop and roll back** (section 5).
8. Smoke-test as each role: student course list, payment page, instructor course list, admin user list.
9. Bring the site back: `php artisan up`. Keep the backup file for at least 30 days.

---

## 4. Rehearsal procedure

Run this before every release with migrations, on a non-production database. Two kinds of data can be used:

* **(a) A copy of production.** This is preferred. Restore the latest backup into a local or staging database, so the rehearsal also catches real data problems (orphans, odd values).
* **(b) Representative data.** Use this until a production copy is available. It uses `RehearsalSeeder`, loaded on the **oldest** schema, so that every later migration and backfill runs over existing rows.

With representative data:

```
php artisan migrate:fresh --force
php artisan migrate:rollback --step=<N> --force
php artisan db:seed --class=RehearsalSeeder --force
php artisan db:snapshot r1-before-migrate
php artisan migrate --force
php artisan db:snapshot r2-after-migrate
php artisan db:snapshot-compare r1-before-migrate r2-after-migrate
php artisan migrate:rollback --step=<N> --force
php artisan db:snapshot r3-after-rollback
php artisan db:snapshot-compare r1-before-migrate r3-after-rollback
php artisan migrate --force
php artisan db:snapshot r4-after-remigrate
php artisan db:snapshot-compare r2-after-migrate r4-after-remigrate
```

* After `migrate:fresh`, the `migrate:rollback --step=<N>` line takes the schema back to its oldest form (just after the November 2025 migrations). <N> is the number of migrations dated 2026 or later; **18** after #20, **31** after #17 (which also counts the team's `2026_12_01` migrations). `scripts/rehearse-migrations.ps1` counts it automatically.
* With a production copy, skip the first three commands and start at the first snapshot.

**What passing means:** all three comparisons print "All checks passed: no records lost or changed". In other words:
* migrating keeps every record and total;
* rolling back returns to the original records;
* migrating again gives the same result as the first time.

Save the full output as `docs/database/rehearsals/<date>-<environment>.txt` (evidence for #114).

---

## 5. Rollback path

MySQL/MariaDB cannot undo schema changes inside a transaction. A migration that fails halfway leaves the schema half-changed, so a rollback plan is needed **before** migrating.

| Situation | Action |
|---|---|
| A migration fails part-way (step 6) | **Restore the verified backup** (step 5) into the production database, then `php artisan up` on the previous release's code. Do not try `migrate:rollback` on a half-applied migration |
| Migrations succeed, but `db:snapshot-compare` fails (step 7) | Stay in maintenance mode and **restore the backup**. Investigate on a copy |
| Migrations succeed, but the application misbehaves, and **no new data has been written yet** (still in maintenance mode) | `php artisan migrate:rollback --step=<number of migrations in this release> --force`, redeploy the previous code, then compare with `prod-before` |
| The site has been live and taking data since the migration | **Do not roll back the schema.** Rolling back drops new columns and tables, along with whatever was written to them. Fix forward with a new migration, or restore the backup and accept losing the data written since (needs a recorded decision, R3) |

**Tested in rehearsal:** the rollback of all 18 migrations from 2026 onwards succeeded, and `r1-before-migrate` compared equal to `r3-after-rollback` (section 8).

---

## 6. The delete-rules migration (`2026_12_04_000001_restrict_historical_record_deletes`)

The #15 review found that deleting a user or a course silently deleted their enrolments, payments, submissions and grades. This migration was drafted in `migrations-proposed/` and is promoted to `migrations/` by #20, with a new timestamp, as `MIGRATIONS.md` A6 requires.

* **What it does:** it changes 18 foreign-key delete rules. 17 move from `cascade` (or `set null`) to `restrict`, and `messages.course_id` moves from `cascade` to `set null`. **It changes no rows.**
* **Safety built in:**
  * It checks every key's current rule and looks for orphaned rows **before** it changes anything.
  * If any key is unexpected, or any row points at a missing parent, it stops and lists the problems.
  * On SQLite it rebuilds tables with foreign-key checks verified.
* **Behaviour change:** after it runs, deleting a user or course that has history fails with a foreign-key error. This was confirmed in rehearsal: `ERROR 1451 … certificates_student_id_foreign`. The application must deactivate or archive such records instead (#30, #34). Any code that deletes users or courses must be checked before release.
* **Rollback:** `down()` restores the previous rules, and with them the cascade risk. It was tested in rehearsal.

---

## 7. Register of data-changing and destructive migrations

Every migration classed as data-changing or destructive gets a row here **before it merges**. The approval column names the person and the PR.

| Migration | Class | What it changes | Data at risk / safeguard | Approval |
|---|---|---|---|---|
| `2026_11_27_000001_restore_innodb_and_foreign_keys` | Destructive (restores `cascade` delete rules) | On MySQL/MariaDB only: converts MyISAM tables to InnoDB and adds the 26 foreign keys the earlier migrations declare, which MyISAM ignored. No rows. The cascade rules are tightened by `2026_12_04_000001` in the same run | None changed. Stops on orphaned rows before changing anything. `down()` does nothing: the old state is not restored | Member 7 ________, PR #172; Quality & Debt Lead ________ |
| `2026_12_04_000001_restrict_historical_record_deletes` | Destructive (changes delete rules) | 18 FK delete rules; no rows | None changed. Stops on orphans or unexpected rules. Rehearsed (section 8) | Dadzie15 (Member 7), PR #____, date ________; Quality & Debt Lead ________ |
| `2026_12_05_000004_backfill_course_instructors_from_courses` (#17) | Data-changing (insert only) | Adds one current `lead` row in `course_instructors` for each course's existing `instructor_id`, starting on the course's creation date. No existing row changes. Idempotent; stops if any course is left without an assignment | Dadzie15 (Member 7), PR #____ |
| `2026_12_06_000002_backfill_restrictions_from_flags` (#18) | Data-changing (insert only) | Adds an active `restrictions` row for each enrolment with `access_locked = 1` and each user whose status is not ''/pending/active. Flags unchanged. Idempotent; stops if a locked enrolment has no record | Dadzie15 (Member 7), PR #____ |
| `2026_12_06_000003_add_enrollment_to_payments_table` (#18) | Data-changing (fills new column) | Sets `payments.enrollment_id` from `enrollments.payment_id`, then from the unique (student_id, course_id) pair. No amount, status or reference changes | Dadzie15 (Member 7), PR #____ |
| `2026_12_06_000005_backfill_payment_allocations` (#18) | Data-changing (insert only) | For enrolments with a schedule, records which current installments their successful payments paid (oldest payment first, by sequence). Idempotent; `down()` removes only `backfill` rows | Dadzie15 (Member 7), PR #____ |
| `2026_12_06_000006_add_status_to_student_installments_table` (#18) | Data-changing (fills new column) | Sets the new `status` from `superseded_at`, allocations and dates | Dadzie15 (Member 7), PR #____ |
| `2026_12_07_000001_extend_assignments_table` (#19) | Data-changing (fills new columns) | Adds marks, opening time, submission rules and publication state. Every existing assignment set to `published` (`published_at = created_at`, or the migration time when it has none, `submission_type = text_and_file`) so students see exactly what they see today. No existing column changed | Dadzie15 (Member 7), PR #____ |
| `2026_12_07_000003_extend_grades_for_release_and_quizzes` (#19) | Data-changing (loosens a constraint, fills new column) | `grades.submission_id` becomes nullable (a grade now belongs to a submission or a quiz attempt); adds `quiz_attempt_id`, `released_at`, `released_by`. Every existing grade set released (`released_at = updated_at`, falling back to `created_at` or the migration time when a row has no timestamps), so nothing students see changes. `down()` refuses while quiz grades exist | Dadzie15 (Member 7), PR #____ |
| `2026_12_17_000001_enforce_assessment_and_payment_integrity` (#11) | Destructive (changes a delete rule, adds constraints) | `assignments.course_id` SET NULL → RESTRICT; unique `grades.submission_id`; on MySQL/MariaDB 11 CHECK rules (quiz attempts/duration/window, attempt number, grade score range and owner, installment and plan amounts, allocation not zero, payment amount not negative). No rows | None changed. Stops before changing anything if a submission has two grades or any row breaks a CHECK, and names the rule and row count. `down()` restores SET NULL and drops the index and CHECKs | Dadzie15 (Member 7), PR #____ |

**Applied before this policy (recorded retrospectively, no approval on record):**

| Migration | Class | What it changed |
|---|---|---|
| `2026_01_02_000001_add_enrollment_status_to_users_table` | Data-changing | Set `users.status = active` where blank; set `has_active_enrollment` from paid enrolments |
| `2026_01_03_120000_add_published_price_minor_…_to_courses` | Data-changing | Set `published` from `status`; `price_minor = ROUND(price*100)` where null |
| `2026_01_03_120010_add_amount_minor_to_payments` | Data-changing | `amount_minor = ROUND(amount*100)` where null |
| `2026_01_06_000001_add_balance_fields_to_enrollments_table` | Data-changing | Set `total_price` and `balance_due` from the course price, `payment_deadline` from the course start; **reset `access_locked` to 0 on every row** |
| `2026_01_06_120000_set_default_enrollment_fee_to_50` | Data-changing | Set `settings.enrollment_fee = 50` (overwrites any existing value) |
| `#16` history repair (see `MIGRATIONS.md` Part B) | Safe (schema identical) | Edited 10 merged migrations and deleted one stub; recorded under #16 with `qd-required` |

**Rollback is destructive for every migration that adds a table or column.** Rolling back drops the table or column with the data in it. This is why section 5 forbids a schema rollback once a release has been live.

---

## 8. Rehearsal results

| Date | Environment | Data | Result | Evidence |
|---|---|---|---|---|
| 4 Dec 2026 | Cloud test app (Laravel 13, PHP 8.3) on MariaDB 10.11 | `RehearsalSeeder` on the November 2025 schema; 18 migrations run over it | Migrate: all checks passed. Rollback of 18: all checks passed. Migrate again: all checks passed. Backfills reconciled: `price_minor` and `amount_minor` equal ROUND(value×100); 0 enrolments with a wrong balance; 91 students flagged active = 91 with a paid enrolment. Deleting a student with history refused (FK) | `rehearsals/2026-12-04-mariadb-cloud.txt` |
| 4 Dec 2026 | Same, on SQLite | Same | All three comparisons passed | (same run, summarised here) |
| 4 Dec 2026 | Team machine (XAMPP, MariaDB 10.11.19) | `RehearsalSeeder` | REHEARSAL PASSED (#20 set, 18 migrations) | `rehearsals/2026-12-04-xampp.txt` |
| 4 Dec 2026 | Cloud test app on MariaDB 10.11, #17 set (31 migrations from 2026, including the team's `2026_12_01` ones) | `RehearsalSeeder` | All three comparisons passed. Enrolments: 139 paid → active, 42 part-paid → active, 21 pending and 17 failed → pending (team's status backfill); every `cohort_id` empty as designed; 8 of 8 courses got a lead assignment | `rehearsals/2026-12-04-17-mariadb-cloud.txt` |
| 6 Dec 2026 | Cloud test app on MariaDB 10.11, #18 set (37 migrations from 2026) | `RehearsalSeeder`, plus a schedule / restriction scenario | All three comparisons passed; every backfill checked (see evidence) | `rehearsals/2026-12-06-18-mariadb-cloud.txt` |
| 6 Dec 2026 | Team machine (XAMPP, MariaDB 10.11.19), #18 set (37 migrations from 2026) | `RehearsalSeeder` | REHEARSAL PASSED: all three comparisons passed, no records lost or changed | `rehearsals/2026-12-06-xampp.txt` |
| 7 Dec 2026 | Cloud test app on MariaDB 10.11 and SQLite, #19 set (35 migrations from 2026, without #18) | `RehearsalSeeder`, plus a quiz scenario | All three comparisons passed. 17 assignments → `published`; 220 grades → released, none lost; quiz rules, grade revisions and delete protection checked (see evidence) | `rehearsals/2026-12-07-19-mariadb-cloud.txt` |
| 8 Dec 2026 | Local MySQL 8.4, old tables built as MyISAM as on production | `RehearsalSeeder` | Repair and all pending migrations ran, rolled back (33) and ran again; all three comparisons passed. An orphaned row stopped the repair with nothing changed. Final schema matched a fresh install. Not run on MariaDB | (summarised here) |
| ________ | Team machine (XAMPP), #17 set | `RehearsalSeeder` | ________ | `rehearsals/<date>-xampp.txt` |
| ________ | Copy of production (with #108) | Production backup | ________ | ________ |

---

## 9. Acceptance criteria for #20

- [x] A written migration-safety procedure, including backup and verification steps, is committed (sections 1 to 5).
- [x] The complete migration set has been rehearsed against representative data, with record counts verified before and after (sections 4 and 8; a run on the team's machine is to be added).
- [x] A rollback has been executed successfully in rehearsal (section 8).
- [ ] Any migration identified as destructive carries a recorded approval (section 7: Member 7's and the Quality & Debt Lead's approval go on the PR).
