# Security review

Issue: [#95 — Review authentication, permissions and sensitive operations](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/95)

Review date: 13 December 2026  
Reviewed source: current `origin/main`, commit `122a9bb`  
Method: static review of authentication, RBAC, payment verification, restrictions, role assignment, file access, audit logging, secret/configuration handling and the corresponding project controls.

This is a source review, not a penetration test. The worktree has no backend dependencies, `.env`, production secrets or configured application database. No production/browser configuration was inspected, and the separate role-denial test plan remains assigned to [#84](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/84). No claim is made that every denial path has been exercised against a running service.

## Findings

| ID | Severity | Finding and evidence | Owner / tracking |
| --- | --- | --- | --- |
| SEC-01 | **High** | **Bearer tokens have no configured expiry and are available to page JavaScript.** `backend/config/sanctum.php` sets `expiration` to `null`; `SignInSession::issue()` creates `auth_token` without an expiry; `src/store/authStore.ts` persists it as `localStorage.auth_token`, and `src/services/apiClient.ts` attaches it to requests. If script injection occurs in the app origin, a copied token remains useful until revoked, even after the browser session ends. This increases the impact and persistence of an XSS or compromised dependency. | Tracked on [#95](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/95) pending a dedicated remediation issue or an explicit risk-acceptance decision. Review owner: `Asiedu-Messiah`; remediation owner proposed: `lankyghana` (backend/security implementation). **Open; not accepted.** |
| SEC-02 | **Medium** | **Uploaded course documents are not malware-scanned before other course participants can download them.** `UploadRules` accepts documents, archives and video for course material and explicitly documents that no malware scanning is performed. Upload authorization and private storage are enforced, and download access is rechecked against current course entitlement, but those controls do not detect a malicious document uploaded by an authorized instructor. | Tracked on [#95](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/95) pending a dedicated implementation issue or an explicit risk-acceptance decision. Review owner: `Asiedu-Messiah`; remediation owner proposed: `lankyghana`. **Open; not accepted.** |

No critical finding was confirmed by this static review. SEC-01 is the only high finding, and it has a named proposed implementation owner; it remains open until the owner or a remediation issue is recorded.

## Surface-by-surface review

### Authentication and token lifecycle

- Public registration assigns the student role, creates a pending account and does not issue a token. Login has account/address throttling. `SignInSession::issue()` locks and rereads the account before creating a token, refusing if the role, password or restriction state changed in the meantime.
- Password reset and administrator demotion paths delete existing tokens. These controls reduce some stale-token cases but do not bound the lifetime of a stolen token; see SEC-01.
- Passwords are hashed by Laravel's `Hash` service. Authentication is through Sanctum bearer tokens.

### Permissions and role assignment

- `backend/config/rbac.php` is the declared route/permission source of truth; `docs/RBAC.md` documents the role matrix and `RbacMatrixTest` checks configuration and routes for drift.
- Student resources are owner-scoped; instructor operations are narrowed to currently assigned courses and policies; administrative routes require administrator permission.
- Role changes are admin-only, checked against `role_grants` and rank limits, and applied with audit records. Demoting an administrator deletes their tokens. Static review found no route-level role-grant bypass in the reviewed handlers.
- These are implementation checks only; denial behavior across all protected routes still requires the role-based external test pass in #84.

### Payment verification

- Browser-return verification does not trust the browser's success claim: `PaymentVerification` asks the payment provider through `PaymentSettlement`. Guest return links use a stored hash and one-use timestamp; authenticated callers must own the payment, and the legacy flow requires a matching enrollment intent.
- Paystack webhook signatures are HMAC-SHA512 over the raw body and compared with `hash_equals()`. The webhook path asks the provider to verify the payment again before settlement; amount/currency mismatch responses are explicit.
- Gateway credentials are read server-side. The gateway settings response exposes presence booleans/public-key data rather than returning secret values.

### Restrictions and sensitive operations

- Restriction routes are administrator-protected. `RestrictionAdministration` performs changes in transactions, locks the restriction row when releasing, and records apply/override/release events. Course access is checked again when protected content is requested; a previously issued download URL does not bypass a newly applied restriction.
- The report does not substitute for runtime tests of payment/restriction races or database locking.

### File access

- Course material with a course ID is stored on the private local disk. Material without a course ID is restricted to image types and stored on the public disk. Filenames are generated UUIDs; server-side rules check content type/extension and size.
- Course resource, lesson and submission downloads resolve the viewer and recheck enrollment, instructor assignment, authorship/grading permission and restriction state at download time. Stored paths are not returned as public links.
- The authorization path is present, but no malware scanner or quarantine stage exists for course documents (SEC-02). Upload validation is not malware detection.

### Audit, secrets and runtime configuration

- Administrative changes are logged in the transaction that performs them. `AuditTrail` redacts credential-like context keys and text; the audit model blocks application-level update/delete operations. Database administrators can still alter database rows, so infrastructure-level retention/immutability is not established by this code review.
- No `EnvEditor` implementation or route was found in the reviewed backend source. Project controls document that runtime `.env` editing was removed. Gateway secrets can be configured server-side; `.env` values are ignored by Git and the example contains placeholders.
- Deployment values such as `APP_DEBUG`, HTTPS termination, trusted proxy ranges, secure cookies, file-disk permissions and production key rotation were not inspectable from this worktree. Verify them against the production environment before release.

## Dependency and execution limits

- Dependency currency and repository alerts are tracked by [#106](https://github.com/lankyghana/SkillTech-Learning-Management-System/issues/106). The existing [`SECURITY_CONTROLS.md`](SECURITY_CONTROLS.md) contains an earlier audit snapshot; its package versions must not be treated as a current audit result.
- A fresh `npm audit` did not return during this review, and Composer/PHP CLI tools are not available in the worktree. Current npm and Composer advisory status is therefore **unverified** here. Update #106 with successful current audit output and decide on every current high/critical advisory there.
- No adversarial browser/API tests were run. Capture role-denial, direct-object access, token revocation/expiry and upload/download cases under #84 before treating the review as complete.

## Required decisions

1. Assign or open a dedicated issue for SEC-01's token lifetime/storage remediation, or record explicit risk acceptance with an owner and review date.
2. Assign or open a dedicated issue for SEC-02's malware scanning/quarantine decision, or record explicit risk acceptance with an owner and review date.
3. Record the production configuration review and #84's runtime denial-test evidence before release sign-off.
