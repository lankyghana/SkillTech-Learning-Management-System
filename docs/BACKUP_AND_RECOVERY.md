# Backup and Recovery

Issue: [#108](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/108) — CM-09  
Owner: Member 2 — Configuration Manager (`Queen-lateefah`)  
Server tasks: whoever holds cPanel access, currently Member 5 (`lankyghana`)  
Coordinates with: #20 and [`database/MIGRATION_SAFETY.md`](./database/MIGRATION_SAFETY.md) (pre-migration backups), #25 (deployment path), #107 (release procedure)

## 1. What is backed up

| Data | Why it matters | How |
|---|---|---|
| **Production database** (MySQL/MariaDB) | Accounts, enrolments, payments, grades, submissions metadata, audit log | `mysqldump`, compressed, by [`backend/scripts/backup.sh`](../backend/scripts/backup.sh) |
| **Uploaded files**: `backend/storage/app` (`private/` and `public/`) | Course materials, assignment submissions, avatars. A database restored without them points at files that no longer exist. | `tar` archive by the same script |
| Application code and the built frontend | Needed to roll back a release | Already in Git: every release is a tag (§6) |
| Server configuration: `backend/.env` | Secrets, including `APP_KEY`, without which stored encrypted values cannot be read | **Not** in the automated backup, so secrets never sit next to the data. The administrator keeps a separate offline copy and updates it whenever a value changes. **Where it is kept is still to be decided** (§3). |

## 2. Schedule and retention

| Backup | When | Kept for |
|---|---|---|
| Daily | Every day at 02:00 server time, from a cPanel cron job | **14 days** |
| Weekly | The Sunday daily backup, copied to `weekly/` | **8 weeks** |
| Pre-release | Before every deployment (release procedure, step 11) and before every migration ([`MIGRATION_SAFETY.md`](./database/MIGRATION_SAFETY.md) step 4): `BACKUP_KIND=manual bash backend/scripts/backup.sh` | **30 days**, in `manual/`; the script removes them after that |
| Off-site copy | Weekly, the latest weekly backup is downloaded from the server (see §3) | **8 weeks** |

So the most data a server-level failure can lose is the day since the last 02:00 backup. Losing the whole hosting account can cost up to a week, back to the last off-site copy.

The schedule runs from cron, not from Laravel's scheduler: the host disables PHP's `proc_open` ([`QUEUE.md`](./QUEUE.md)), so PHP cannot start `mysqldump`, but a cron job runs shell commands directly.

## 3. Storage location and access

| Location | Contents | Access |
|---|---|---|
| `$HOME/skilltech-backups/` on the hosting account, **outside `public_html`**, so it is never served over the web | `daily/`, `weekly/`, `manual/`, `backup.log` | The cPanel account holder only; files are created with permissions `600` (`umask 077`) |
| Off-site copy: **location to be decided** by the Team Lead and the administrator, and recorded here | Weekly `db-*.sql.gz`, `files-*.tar.gz` and `checksums-*.sha256` | Must be restricted to named members (proposed: 1, 2 and 5), outside the hosting account |
| Offline copy of `backend/.env`: **location to be decided** | The production secrets | The administrator and one named backup person |
| `$HOME/.my.cnf` on the hosting account | Database user and password for the scripts | cPanel account holder; permissions `600` |
| `$HOME/.skilltech-backup.conf` on the hosting account | `DB_NAME=…`, optional overrides | cPanel account holder |

Until the off-site location is chosen, every backup lives on the same hosting account as the site, so losing the account loses the backups too. Choosing it is the first open item in §9.

Backups contain personal and financial data. Do not attach them to issues or chat messages, and do not copy them to personal devices.

## 4. One-time setup on the server

Done once by the person with cPanel access. Record the date in #108.

1. Copy the code to the server as usual; `backend/scripts/backup.sh` and `restore.sh` come with it.
2. In **cPanel → Terminal** (or File Manager), create the credentials file and configuration:
   ```bash
   cat > ~/.my.cnf <<'EOF'
   [client]
   user=<the application's database user>
   password=<its password>
   host=localhost
   EOF
   chmod 600 ~/.my.cnf
   echo 'DB_NAME=<production database name>' > ~/.skilltech-backup.conf
   chmod 600 ~/.skilltech-backup.conf
   ```
3. Run it once by hand and check the output ends with `OK`:
   ```bash
   bash ~/<app>/backend/scripts/backup.sh
   ls -l ~/skilltech-backups/daily
   ```
4. In **cPanel → Cron Jobs**, add, next to the existing `schedule:run` entry:
   ```
   0 2 * * * /bin/bash "$HOME/<app>/backend/scripts/backup.sh" >> "$HOME/skilltech-backups/backup.log" 2>&1
   ```
   Set the cron e-mail address so a failing run is reported; the script exits non-zero on any failure.
5. Next morning, check `backup.log` for the `OK` line.

If the host has no shell access at all, use cPanel's own **Backup** → *Download a MySQL Database Backup* and *Home Directory Backup* on the same schedule, and record that decision in #108.

## 5. Restore procedure

**Rehearsal (normal use).** Restores into a scratch database and proves the backup is usable:

1. In cPanel → MySQL Databases, create an empty database, e.g. `<account>_restore_test`, and grant the application user access.
2. Restore:
   ```bash
   bash backend/scripts/restore.sh --db ~/skilltech-backups/daily/db-<name>-<stamp>.sql.gz --into <account>_restore_test
   ```
   The script verifies the checksum, the archive and that the dump finished, and refuses a target that already has tables.
3. Compare with the source using the team's snapshot commands ([`MIGRATION_SAFETY.md`](./database/MIGRATION_SAFETY.md) step 5): take `php artisan db:snapshot` against production and against the scratch database (switch `DB_DATABASE`, or run from a second checkout), then `php artisan db:snapshot-compare <a> <b>`. It must report no differences in the records the backup was taken from.
4. Record the result (§8), then drop the scratch database.

**Real recovery (incident).** Restoring over production replaces everything written since the backup.

1. Record the decision in an issue: what failed, which backup, what data will be lost. The Team Lead, or Member 5 when the Team Lead cannot be reached, approves.
2. `php artisan down`.
3. Take a fresh backup of the current state (`backup.sh`, into `manual/`), even if it is damaged, so nothing is lost for good.
4. Restore:
   ```bash
   bash backend/scripts/restore.sh --db <backup> --into <production db> --replace --this-is-production \
        --files <files-....tar.gz> --app-dir ~/<app>/backend
   ```
   The current `storage/app` is moved aside as `storage/app.before-restore-<stamp>`, not deleted.
5. `php artisan config:clear`, `php artisan cache:clear`, then `php artisan up`.
6. Verify with [`DEPLOYMENT.md`](./DEPLOYMENT.md) Step 6 and record the outcome in the issue.

## 6. Application rollback

The only production path is cPanel serving the Laravel application and the committed SPA bundle (#25, [`DEPLOYMENT.md`](./DEPLOYMENT.md#deployment-path-decision-record)). Rolling back means deploying the previous release tag the same way a release is deployed.

1. **Decide** whether the failed release ran migrations (its release notes list them).
   - No migrations: roll back the code only (steps 2–5).
   - Migrations ran, and **no** data has been written since: restore the pre-release backup (§5, real recovery), then steps 2–5.
   - Migrations ran **and** the site has taken data since: do not roll back the schema. Fix forward with a patch release, or restore and accept the loss with a recorded decision ([`MIGRATION_SAFETY.md`](./database/MIGRATION_SAFETY.md), rollback table).
2. `php artisan down`.
3. Put the previous tag's code on the server: `git checkout v<previous>` in a clone and copy it up the same way the release was copied, including `backend/public/app`, which the tag contains.
4. In `backend`: `composer install --no-dev --optimize-autoloader`, then rebuild the caches as in [`DEPLOYMENT.md`](./DEPLOYMENT.md) 3.2, and publish the frontend (`.cpanel.yml`).
5. `php artisan up`, verify with Step 6, and record the rollback in the release issue (#107).

## 7. Monitoring

- `backup.log` gets one `OK` or `FAILED` line per run. A missing line means cron did not run.
- The Configuration Manager checks the log and the newest file dates **weekly**, with the dependency review ([`DEPENDENCIES.md`](./DEPENDENCIES.md) §3.3), and downloads the off-site copy at the same time.
- A **restore rehearsal** (§5) is done **monthly** and after any change to the scripts, the database server or the hosting plan.

## 8. Rehearsal record

### 8.1 Local rehearsal — 25 December 2026

| Item | Value |
|---|---|
| Purpose | Prove `backup.sh` and `restore.sh` before they are installed on the server |
| Where | A Windows development machine; Git Bash; throwaway MariaDB 11.4.14 server on port 3307; PHP 8.4 |
| Database user | A non-root user with rights only on the two rehearsal databases and **without** the global `PROCESS` privilege, as a cPanel database user is |
| Schema | All migrations on `main` at `1e77d26` |
| Data | `RehearsalSeeder` and `DemoDataSeeder`: 52 tables, 1,871 rows, including part-paid and failed enrolments and pesewa amounts |
| Files | A sample `storage/app` with a binary file, a file whose name has a space and a non-ASCII letter, and nested folders |

| Check | Result |
|---|---|
| `backup.sh` with credentials from a defaults file | **Pass**: database 84 KB, files 248 KB, checksums written; the password does not appear in the dump or the log |
| Restore into an empty scratch database (`restore.sh`) | **Pass**: checksums verified, 52 tables restored |
| `php artisan db:snapshot-compare` source vs restored | **Pass**: "All checks passed: no records lost or changed". Payments 299 rows, `sum(amount)` 179,456.19 both sides; enrolments 278 rows, `sum(amount_paid)` 141,258.87 and `sum(balance_due)` 23,500.00 both sides; grades, certificates, submissions and users by role identical |
| Independent row count of every table | **Pass**: identical, 52 tables, 1,871 rows |
| Uploaded files restored | **Pass**: `diff -r` finds every file identical, byte for byte |
| Refuses the production database without `--this-is-production` | **Pass** |
| Refuses a database name containing SQL | **Pass** |
| Refuses a backup with one byte changed | **Pass**: "checksum mismatch" |
| Refuses a target that already has tables, without `--replace` | **Pass** |
| Wrong database password | **Pass**: exit 1, `FAILED` logged, no partial file left |
| Retention | **Pass**: a 20-day-old daily, a 31-day-old manual and a 60-day-old weekly backup were deleted; a 10-day-old daily was kept |
| `BACKUP_KIND=manual` | **Pass**: written to `manual/` |

### 8.2 Production rehearsal — not yet done

Required by #108 and to be recorded here by the person with cPanel access:

| Item | Record |
|---|---|
| Date, by | |
| Server MySQL/MariaDB version; `mysqldump` path | |
| One-time setup (§4) completed; first cron `OK` line in `backup.log` | |
| Restore of a production backup into `<account>_restore_test`, and `db:snapshot-compare` result | |
| Restore time (minutes), backup sizes | |
| Application rollback rehearsed (§6): previous tag deployed to a staging copy or during a planned window, result | |
| Off-site copy downloaded and its checksum verified | |

## 9. Open items

1. **Choose the off-site location** and where the offline `backend/.env` copy is kept (Team Lead and administrator). Until then the backups share the hosting account with the site.
2. **Install on the server** (§4) and complete the production rehearsal (§8.2).
3. **Rehearse the application rollback** (§6). It needs the deployment step that copies code to the server, which [`DEPLOYMENT.md`](./DEPLOYMENT.md) still does not record (Step 3.2, item 2).
4. Confirm the host allows cron jobs to run `mysqldump`. If not, use cPanel's Backup page as in §4 and record that.
