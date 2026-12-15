# Authentication

How sign-in works today. Roles and permissions are in [RBAC.md](./RBAC.md); request and response details are in [API.md](./API.md).

## Registration and sign-in

- `POST /api/register` always creates a `student` with status `pending`. No token is issued: the account becomes active after course selection and a verified payment.
- `POST /api/login` takes `email`, `password` and `login_as`. A `login_as` that differs from the account's role is refused (`403 ROLE_MISMATCH`). Repeated failures are limited (`429 TOO_MANY_ATTEMPTS`).
- A student who has not completed enrolment gets `next_step: select-course` and no token.
- A restricted **account** (for example deactivated) cannot sign in (`403 ACCOUNT_RESTRICTED`). A student whose **course** access is paused for payment or by an administrator can still sign in.
- A session is created with the account row locked, after reading it again. A sign-in that overlaps a deactivation, deletion, password reset or role change therefore cannot leave a session behind. It answers `403 ACCOUNT_RESTRICTED`, or `409 ACCOUNT_CHANGED` when the account changed in another way and signing in again is the remedy.
- `POST /api/logout` revokes the token used for the request. Sessions also expire: after 7 days idle or 30 days in all, and for administrators after 2 hours idle or 12 hours in all (`config/security.php`).

### Deactivated account or paused course access

| | Course access paused | Account deactivated |
| --- | --- | --- |
| Sign in | Yes | No |
| Existing sessions | Kept | Revoked |
| Own account and payment pages | Yes | No |
| Course content | No (`403 ACCESS_RESTRICTED` or `OUTSTANDING_BALANCE`) | No |

Email verification changes none of this: verified and unverified accounts are treated the same (`AccountAccessRulesTest`).

## Password reset

`POST /api/password/reset-request` and `POST /api/password/reset`. The emailed link works once and expires; completing it ends existing sessions. Email verification is not required to reset a password.

## Email verification (#3)

### What it does

Confirms that an account's owner can read its address, and records the time in `users.email_verified_at`. It changes no role, status, enrolment or permission.

- Registration requests a verification email after the response is sent, so a mail failure cannot fail the registration. A failed send is logged without the message content.
- The link is `FRONTEND_URL/verify-email#token=…&email=…`. Values after `#` are not sent to any server. The page asks the person to press a button, so a mail scanner opening the link does not use it up.
- Tokens are stored hashed in `email_verification_tokens`, work once, are replaced by a newer one and expire after 24 hours (`EMAIL_VERIFICATION_MINUTES`).
- A link can be requested again, signed in or signed out. Limits: 3 per 15 minutes per account or address, and 20 an hour per network address. A signed-out request gets the same answer whether or not the account exists.
- Changing an account's email clears its verification and withdraws unused links. Deactivating or deleting an account withdraws them too.
- A restricted account cannot request or use a link.

### What requires a verified address

**Nothing.** No page, API operation or payment depends on it, because:

- every account that existed before this feature is unverified, administrators included, and would lose access;
- a new student pays before ever having a session;
- delivery may not be configured on the production server;
- password reset must keep working for someone who has lost access.

Requiring it for any operation is a product decision. Before that, existing accounts need a way through (verification campaign or a one-off backfill), and mail delivery must be confirmed in production.

**Security implication:** an account can be registered with an address its creator does not control. It gains nothing beyond what registration already gives, but the platform will send that address account and payment email.

### What it needs to work

1. The `2026_12_08_000001_create_email_verification_tokens_table` migration. It is proposed for review and has not been run in production.
2. A delivering mail transport (not `log` or `array`), a sender address, and an `https` `FRONTEND_URL`.
3. A rebuilt frontend: the served bundle in `backend/public/app` does not contain the new page yet.

Until the first two are in place, requests answer `503 EMAIL_VERIFICATION_UNAVAILABLE`, registration reports `unavailable`, and everything else works as before.

### Not done

- No screen for instructors or administrators prompts them to verify; they can use `/verify-email` while signed in.
- Administrators cannot see or set verification status in the portal.
- Delivery has not been tried against a real mail provider.

## Tests

`AuthLifecycleTest` (the full cycle for each role), `AuthTest`, `AuthRoleMismatchTest`, `EmailVerificationTest`, `PasswordResetTest`, `LoginThrottleTest`, `SessionSecurityTest`, `AccountAccessRulesTest`, `SignInSafeguardsTest`, `RetryingRateLimiterTest`, and `src/__tests__/pages/auth/`. On MySQL: `tests/Concurrency/SignInConcurrencyTest` and `LoginThrottleConcurrencyTest`.
