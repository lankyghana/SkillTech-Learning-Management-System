# Production Administrator Audit Procedure

**For:** the operator authorized to inspect and change production accounts
**Date:** 2026-11-28
**Status:** Not yet performed. Nothing has been run against production.
**Related:** [Phase 2.5 report](PHASE_2_5_CRITICAL_RELEASE_FIXES.md), [Phase 2.6 report](PHASE_2_6_FINAL_SECURITY_REMEDIATION.md), [Phase 2.7 report](PHASE_2_7_AUTHENTICATION_AND_ADMIN_SECURITY.md) (both update steps 3 to 6)

## Why this is urgent

In the committed code (commit `d7ac41c`), any address listed in `ADMIN_EMAILS` or `ADMIN_EMAIL` becomes an administrator when someone **registers** it or signs in with it. No email ownership is checked. If production runs this code, this is possible now.

The fixed code stops new grants. **It does not remove administrator rights already stored in the database.**

It also works the other way: a listed account whose stored role is **not** `admin` has administrator access under the old code and **loses it** when the fixed code is deployed. Run this audit before deployment.

## Rules

- Name the operator and a second person who checks each decision.
- Steps 1 to 3 only read. Change nothing until step 4 is approved in writing.
- No account is demoted automatically or in bulk.
- Keep at least one verified administrator at all times.
- Never copy passwords, tokens or keys into the record.
- Take a database backup before step 4.

## Step 1: Record which code is running

If `backend/app/Http/Controllers/Api/AuthController.php` on the server contains `syncEnvAdmin`, the vulnerable code is running. In that case:

- An address in `ADMIN_EMAILS` is an administrator **whatever its stored role says**.
- Deactivating an account does not stop it signing in.

## Step 2: List the accounts

First, read the `ADMIN_EMAILS` and `ADMIN_EMAIL` values on the server. Then run these read-only queries. They were tested against the current schema on SQLite, not on production.

```sql
-- A. Every stored administrator, with session activity
SELECT u.id, u.email, u.status, u.created_at, u.updated_at,
       COUNT(t.id) AS tokens, MAX(t.last_used_at) AS last_token_use
FROM users u LEFT JOIN personal_access_tokens t ON t.tokenable_id = u.id
WHERE u.role = 'admin'
GROUP BY u.id, u.email, u.status, u.created_at, u.updated_at
ORDER BY u.created_at;

-- B. Accounts holding a listed address (replace with the listed addresses, in lower case)
SELECT id, email, role, status, created_at, updated_at FROM users
WHERE LOWER(email) IN ('first@example.com', 'second@example.com');

-- C. Administrators that once went through public student onboarding
SELECT u.id, u.email, u.created_at, i.state, i.created_at AS intent_created_at
FROM users u JOIN enrollment_intents i ON i.user_id = u.id
WHERE u.role = 'admin';

-- D. Seeded test account (its password is "password")
SELECT id, email, role, status, created_at FROM users WHERE email = 'test@example.com';

-- E. All privileged accounts, most recently changed first
SELECT id, email, role, status, created_at, updated_at FROM users
WHERE role IN ('admin', 'instructor') ORDER BY updated_at DESC;
```

Notes:

- A listed address with **no account** (query B) is open to anyone while the old code runs. Remove it from the list, or create the account for its rightful owner with the command in step 5.
- A row in query C is not proof of misuse. It needs an explanation.
- Under the old code, also treat every account from query B as an administrator.

## Step 3: Verify each account with its owner

Confirm identity by a channel that does not depend on the platform (in person or a known phone number). Confirm that the person is meant to be an administrator, that they created or received the account, and that the last activity was theirs.

| User ID | Verified owner | Authorized by | Decision (keep, grant, remove, investigate) | Checked by | Date |
|---|---|---|---|---|---|
| | | | | | |

**Before deployment, confirm that:**

- [ ] At least one verified person holds an account whose stored role is `admin`.
- [ ] Every legitimate account from query B with another role is marked "grant", and is given the role with the command in step 5 (written approval required). Otherwise that person loses access on deployment.
- [ ] `ADMIN_EMAILS` lists the verified administrators who need protection, and nobody else. After the Phase 2.6 code is deployed, a listed administrator cannot be deleted, deactivated, demoted or given another address in the application.

## Step 4: Act on unauthorized accounts (written approval required)

1. Confirm that a verified administrator remains.
2. **First** remove the address from `ADMIN_EMAILS` and `ADMIN_EMAIL`, then run `php artisan config:clear`.
3. For each approved account, run `php artisan tinker` and enter, with the account's ID:

```php
$u = App\Models\User::findOrFail(ID);
$u->role = 'student';
$u->status = 'suspended';
$u->password = Illuminate\Support\Str::random(48);
$u->save();
$u->tokens()->delete();
```

This removes the role, ends every session and replaces the password, so it also locks the account out under the old code. It deletes no records.

Changes made in `tinker` are not recorded automatically. Keep them in the written record. Once the Phase 2.7 code and its migrations are deployed, also add them to the audit history:

```php
App\Support\AuditTrail::record('admin.demoted', null, $u, ['via' => 'tinker'], 'console');
```

4. Apply the same to the test account from query D if it exists.

**Legitimate owner, but the password may be known to others:** set a new password with the command in step 5, **and** delete the sessions with `App\Models\User::findOrFail(ID)->tokens()->delete();`. Before Phase 2.6, the command does not end sessions for an account that is already an administrator.

## Step 5: Grant or replace an administrator (only if approved)

```
php artisan app:bootstrap-admin --email=<address> --name="<full name>" --password=<new password> --force
```

- Under the old code this command keeps the account's existing sessions. Delete them afterwards with the `tokens()->delete()` line in step 4.
- Always pass `--name`; without it an existing account is renamed.
- The command sets the account to `active`.
- Clear the shell history, and have the owner change the password if the application allows it.
- Do not use `php artisan db:seed` while the old code is deployed: it creates a test account with the password `password`.
- With the Phase 2.6 code and `APP_ENV` not set to `local` or `testing`, the password needs at least 12 characters and must not contain "password" or "changeme". The command then ends the account's sessions whenever a password is given.
- With the Phase 2.7 code, **run its two migrations first**: the command fails without the audit table. It refuses to promote an account with the password that account already has, records the change, and also removes unused password reset and invitation links.
- After Phase 2.7 is deployed, an account whose address is **not** listed can instead be invited in user management. The role is granted only when the owner opens the emailed link and sets a new password. A listed address can still only be promoted with this command.

## Step 6: If any unauthorized administrator existed

Treat it as a security incident and review what that account could change:

```sql
SELECT "key", updated_at FROM settings
WHERE "key" IN ('payment_active_gateway', 'paystack_public_key', 'paystack_secret_key');

SELECT id, student_id, course_id, issued_at FROM certificates ORDER BY issued_at DESC;
```

On MySQL or MariaDB, write `` `key` `` in place of `"key"`.

- [ ] Confirm that payment keys are the project's own, then rotate the Paystack secret key.
- [ ] Reconcile Paystack settlements against platform payments.
- [ ] Review new or promoted administrator and instructor accounts (query E).
- [ ] Review certificates, enrollments, grades and course changes in the period.
- [ ] Review server logs for administrator requests from unknown addresses.
- [ ] Decide whether affected users must be told.

## Step 7: Close the audit

Run queries A, B and E again, attach the results to the record, and have the second person sign it. Repeat the audit after the new code is deployed.

After the Phase 2.7 code is deployed, also review these. The history starts at deployment and says nothing about earlier changes.

```sql
-- F. Invitations, newest first
SELECT id, user_id, email, invited_by, expires_at, accepted_at, revoked_at
FROM admin_invitations ORDER BY id DESC;

-- G. Administrator security events, newest first
SELECT created_at, event, actor_email, subject_email, source, ip_address, context
FROM security_audit_logs ORDER BY id DESC;
```
