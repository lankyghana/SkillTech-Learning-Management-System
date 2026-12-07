# Security Controls

This document records the controls implemented for issue #12 and the decisions taken while hardening the platform.

## Access control

- Laravel Sanctum authenticates API requests; protected routes use `auth:sanctum`.
- Role checks remain centralized in named middleware and policies; the role matrix is in [`RBAC.md`](./RBAC.md).
- Enrollment content access is enforced by `EnsureEnrollmentContentAccess`, backed by `EnrollmentAccessService`.

## Rate limiting

- Global API traffic is limited to 60 requests per minute per authenticated user or IP.
- Sign-in is limited by `LoginThrottle`: in each 15 minute window, 5 failed attempts per account and address, 20 per account and 50 per address. Successful sign-ins are not counted. The values are in `backend/config/security.php`.
- Registration uses the `auth` limiter: 5 requests per minute per email and IP.
- Password reset requests use `reset-requests`, using an emailed link uses `account-links`, and private file downloads use `downloads`.
- Payment initiation and verification use the `payments` limiter: 10 requests per minute per signed-in user, otherwise per IP.
- Paystack webhooks use the `webhooks` limiter: 30 requests per minute per IP.
- Limiters are registered in `backend/app/Providers/AppServiceProvider.php` and applied in `backend/routes/api.php`.
- With the database cache on MySQL, requests that arrive together can have a cache statement ended as a deadlock: the insert that creates a counter (every API route), or the query that takes the sign-in counter lock. `App\Support\RetryOnDeadlock` runs that statement again, up to 3 attempts. The request is still counted and still has to take the lock, so no limit is loosened. If all attempts fail, the request fails as before.

## Transport security

- `config/security.php` exposes `force_https`, driven by `FORCE_HTTPS` and defaulting to enabled in production.
- `EnsureHttps` redirects HTTP requests to HTTPS when `force_https` is enabled.
- `URL::forceScheme('https')` keeps generated URLs secure when HTTPS is enforced.
- Proxy headers are trusted only from the addresses or CIDR ranges in `TRUSTED_PROXIES`, read by `config/trustedproxy.php`. Entries that could trust any caller (`*`, `REMOTE_ADDR`, ranges wider than /8 for IPv4 or /16 for IPv6) are ignored.
- Where a proxy or load balancer ends TLS in front of the application, `TRUSTED_PROXIES` must list it before HTTPS is forced. Otherwise every request looks like plain HTTP and is redirected again and again. Rate limits would also count all visitors as the proxy's one address.
- Production should set `SESSION_SECURE_COOKIE=true`; the placeholder is in `backend/.env.example`.

## CORS

- Browser origins are explicit in `CORS_ALLOWED_ORIGINS`; wildcard origins are not used with credentials.
- `HandleCors` reads methods, headers, exposed headers and max age from `config/cors.php`.
- Preflight requests return the configured methods and headers without executing application code.
- The unused wildcard `Cors` middleware was removed.

## Secrets and configuration

- The runtime `.env` editor was removed. Environment values are not writable through the API.
- Payment gateway settings are stored in the `settings` table through transactional `Setting::setValues()` writes.
- `GatewaySettings` reads saved values first and falls back to server-side environment/config values.
- Gateway responses expose only `*_set` booleans plus the public key; secret keys are never returned.
- Paystack keys are checked for their expected format, and changed keys must be both test keys or both live keys. They are not verified with Paystack. Failed writes do not partially apply.
- No secret value is embedded in the current client bundle. A historical public test key committed via `VITE_PAYSTACK_PUBLIC_KEY` was removed in `90d0877`.
- `backend/.env` is ignored and untracked; `backend/.env.example` contains placeholders only.

## Payment and personal data

- `Payment` hides `paystack_response`, `verify_token_hash` and `payment_url` from serialization.
- Payment records remain owner-scoped in student APIs and admin-scoped in administrative APIs.
- Webhook signatures are compared with `hash_equals()` instead of ordinary string comparison.
- Payment redirects accept only `http:`/`https:` URLs from the API.
- Internal redirects reject protocol-relative paths and backslashes through `isSafeInternalPath()`.

## Frontend input handling

- Instructor assignment instructions are rendered as escaped text instead of raw HTML.
- `DOMPurify` is no longer used for instruction rendering; this avoids depending on a vulnerable sanitizer version for that path.
- `isValidUrl()` accepts only `http:` and `https:` URLs.

## Dependency currency

The following known issues were found during the issue #12 audit and must be tracked under #106 or explicitly accepted in writing:

- npm audit: 10 vulnerabilities (1 critical, 6 high, 2 moderate, 1 low), including `react-router-dom 7.9.1` / `react-router 7.9.1` (`GHSA-9jgg-88mc-972h` and a second high-severity advisory reported by npm audit), `cookie 1.0.2` (`GHSA-pxg6-pf52-xh8x`), `jspdf 2.5.2` (`GHSA-8m7j-6j4x-88mh`), `dompurify 2.5.8` (`GHSA-v8jm-5vwx-cfxm`, `GHSA-v2wj-7wpq-c8vv`) and `vite 5.4.20` (`GHSA-93q8-gq69-wqmw`).
- Composer audit was unavailable locally; Packagist metadata was checked instead: `laravel/framework 12.29.0` (`CVE-2025-67507`, high) and `guzzlehttp/psr7 2.7.1` (`CVE-2025-277`, `CVE-2025-138`, moderate).

## Verification

- Run backend tests with `& "C:\xampp\php\php.exe" artisan test` from `backend`.
- Run frontend checks with `npm run lint`, `npx tsc --noEmit` and `npm run test:run`.
- Run the backend style check with `composer lint` from `backend`.
- The earlier lint error, lint warnings and two frontend test failures recorded here were fixed with the coding standards work (#93).
