# Security Policy — FlightPHP Skeleton

Security-related expectations for this application. **AI tools and humans** should treat this as authoritative for secrets, headers, input handling, and reporting. Root [AGENTS.md](AGENTS.md) points here so security stays deliberate and separate from general coding style.

---

## Reporting a vulnerability

If you believe you found a security issue in **this skeleton template** (not a site built from it by someone else):

1. Prefer a **private** report to the maintainers (e.g. GitHub Security Advisory on the skeleton repository, or the contact listed in the package metadata / org security policy).
2. Do **not** open a public issue with exploit details until a fix is available or maintainers confirm disclosure is OK.
3. Include: affected version/commit, reproduction steps, impact, and any suggested fix.

For apps **you** deploy from this skeleton, you own runtime security (hosting, TLS, backups, dependency updates).

---

## Secrets and configuration

| Do | Do not |
|----|--------|
| Put secrets in **`.env`** (gitignored) or the real environment | Commit passwords, API keys, session encryption keys, or private tokens |
| Keep `config.php` defaults empty for passwords | Use `runway config:set` to write real production secrets into a file you commit |
| Use `App\Utils\Config` after bootstrap merge | Read `$_ENV` / `getenv` inside controllers, middleware, models, or Twig |
| Put `$_ENV[...]` expressions only in the env loader / merge map | Put `$_ENV` expressions inside `config.php` (Runway rewrites them to literals and can bake secrets into the file) |

`.env` and `app/config/config.php` are gitignored for local copies; **`config_sample.php` and `.env.example` must never contain real credentials**.

---

## Web root and public files

- Only **`public/`** should be the web server document root.
- Do not place secrets, `.env`, SQLite DB files, or `app/` under a publicly served path.
- Default SQLite file lives at project root (`database.sqlite`) — ensure the server cannot serve the project root as static files.

---

## HTTP security headers

This skeleton ships `App\Middleware\SecurityHeadersMiddleware` with:

- `Content-Security-Policy` (nonce for scripts; see CSP below)
- `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`
- `Strict-Transport-Security` (meaningful only over HTTPS)
- `Permissions-Policy`

When adding pages with third-party scripts, styles, or iframes, **update CSP deliberately** — do not set `script-src *` or disable the middleware “to make it work” without a tighter alternative.

### CSP nonce

- Bootstrap generates `csp_nonce` per request and stores it on the Engine.
- Twig gets `csp_nonce` as a global; use it on inline `<script>` / `<style>` if you add any.
- Prefer external assets under `public/` with `'self'` over large inline blocks.

---

## Input, output, and XSS

- Read input via **`$app->request()`** (query, data, cookies) — not `$_GET` / `$_POST` / `$_COOKIE` in app code.
- **Twig auto-escapes** by default — do not use `|raw` / unescaped output unless the content is trusted and you understand the risk.
- Bootstrap sets **`flight.views.restrict_to_path` to `true`** so Flight's native `View` cannot include templates outside `flight.views.path`. Twig's `FilesystemLoader` already roots at `app/views/`. Do not turn this off without a documented reason.
- Bootstrap also sets **`flight.allow_method_override` to `false`**. Only re-enable it if you need HTML forms to spoof `PUT`/`DELETE` via `_method`.
- For JSON APIs, do not reflect unsanitized input into HTML elsewhere without escaping.
- Validate and authorize **server-side**; never trust client-only checks.

---

## Database and SQL

- Use **prepared statements** / SimplePdo helpers with bound parameters.
- ActiveRecord condition helpers (`eq`, `like`, etc.) — do not interpolate untrusted strings into raw `where()` SQL.
- Migrations are developer-controlled SQL; do not run user-supplied SQL as migrations.

---

## Sessions and authentication

- The dashboard reloads the active account and email-verification state before any business-data query. Recent orders use `orders.view`; aggregate indicators and charts separately require `dashboard.indicators` and `dashboard.charts` (manager/admin). Unverified accounts receive no business data even if their role is admin. Recent results are limited to ten rows and chart periods to 366 days. Charts use SVG attributes and shared styles, without relaxing CSP or using inline styles.

- Audit logging records failed credential checks, entity archival, permanent deletion, line removal and role changes through application services. Entries accept only identifiers, a fixed action/entity vocabulary, timestamps and allowlisted roles; no request payload, credentials, token or submitted email is stored. An associated user on a failed login identifies the attempted active account, not an authenticated actor. The read-only `/admin/journal` requires an active verified admin and `audit.view`; role assignment additionally uses `roles.assign`, POST and CSRF. Services reload the actor and serialize admin role changes before preserving the last active admin. Mutation and audit insert share one transaction and roll back together. Direct database maintenance bypasses this application journal.
- Order status history records creation and each accepted transition in the same transaction as order and stock writes. Rejected/repeated transitions do not create history. Order details show chronological history under the existing order-view permission. History retains numeric author ids without a user foreign key so account purges cannot erase attribution; deleted authors are labeled as deleted. Audit rows likewise retain numeric identifiers after deletion. Authorized order purges explicitly delete child history, preserving the separate audit trail; archival retains it.

- Email verification uses random 32-byte tokens, stored as SHA-256 digests, valid for one hour. GET displays a confirmation form; only a CSRF-protected POST consumes the token. A conditional update rechecks the account, expiration, original address and pending address while confirming and clearing the token. Confirmation never authenticates the recipient. Business permission guards reload verification state on every request; unverified accounts retain only authentication and profile actions. The migration explicitly grandfathers preexisting accounts as verified.
- Email changes require the current password and keep the original address until confirmation of the pending address. Database uniqueness is rechecked at confirmation, and old password-reset tokens are cleared when confirming. Password changes and resets cancel pending email changes and verification tokens. Development sends simulated notification to the old address and confirmation to the new one. `LocalEmail` writes only in development, outside the public directory; production needs an actual mail transport. Link origins come from trusted `APP_URL` configuration, not the request Host header.
- Link requests are limited to three per normalized email and purpose in a rolling 15-minute database window. Reset requests count before account lookup, including unknown and archived addresses; invalid CSRF or email formats do not consume quota. A single conditional SQLite INSERT counts and records atomically across sessions. Refused requests return 429 with Retry-After, and do not issue a replacement token. Verification registration/resend/profile-change share a separate quota.

- Prefer **`flightphp/session`** (already wired) over raw `$_SESSION`.
- Login and logout clear session data and regenerate the session id, deleting the old session. Authentication stores only the user id; protected routes recheck that the account is active. Use HTTPS in production and set cookie flags appropriately for your deploy.
- Authorization uses the fixed `App\Utils\Permissions` matrix. Unknown roles and permissions are denied. Public registration always creates `user` accounts. Permission guards reload active accounts and their current role from the database; protected client POSTs also require the session CSRF token. Order line edits and status transitions check ownership server-side. Cancellation requires `orders.cancel` (manager/admin). Status transitions use CSRF-protected POSTs and transactional, conditional stock updates; only drafts can be edited and delivered/cancelled orders are final.
- Do not store passwords in plain text; use `password_hash` / `password_verify` (or a maintained auth library).
- Password reset pages reject malformed, unknown, expired or archived-account tokens. Reset POSTs require the session CSRF token and the same password validation as registration. A conditional ActiveRecord update rechecks account state, token and expiration while changing the password and clearing both reset fields in one statement, preventing reuse by concurrent requests. Successful resets rotate the session id and CSRF token and redirect to login without authenticating a new account.
- Reset-link requests show their confirmation directly on the request page, with the same message for known, unknown and archived accounts. This confirmation is not stored as a login-page notification.
- Profile updates and password changes require an active session, their profile permission and the session CSRF token. The account id always comes from the session, updates use fixed field lists, and any submitted `role` field is rejected. Email uniqueness includes archived accounts. Password changes require the current password, validate and confirm the new password, regenerate the session id and rotate the CSRF token.
- Login and logout use a random session-bound CSRF token, rotated on authentication changes. Login uses `password_verify` and generic credential errors.
- Registration uses a random session-bound CSRF token, checked with `hash_equals` before validation or database writes and invalidated after successful registration. New state-changing forms must add equivalent CSRF protection; it is not applied globally.
- Archive routes require an active authenticated account, CSRF for POSTs and `archives.view` (manager/admin). Each entity also checks its own delete/manage permission in `ArchiveManager`, reloading the actor inside the transaction. Users are admin-only; self-removal and removal of the last active admin are denied. Permanent deletion additionally requires `archives.purge` (admin only), an already archived record and explicit confirmation. References, including archived ones, block parent deletion. Only draft/cancelled orders may be purged, with their lines removed atomically; delivered orders are retained. SQLite runtime connections enable foreign keys. See [schema.md](schema.md#suppressions-et-données-liées) for the full rules.

---

## Dependencies and debug mode

- Keep Composer dependencies updated; review advisories for `flightphp/*`, Twig, Tracy, etc.
- **`app.debug` / Tracy** must be **off in production** (`APP_DEBUG=false` / non-development env). Debug bars and stack traces leak internals.
- Do not enable Tracy “show bar” on public production hosts.
- User-facing requests always use Tracy production error output, disable the debug bar and PHP error display, and log exceptions. Flight renders a generic 500 page with a plain-text fallback if rendering fails. Debug mode still controls Twig cache; technical diagnostics are available in `app/log`, never in page content. Return links accept only allowlisted local list paths and filters. Browser draft storage excludes passwords and CSRF tokens. Ordinary drafts are cleared on submission; order-creation drafts are scoped to the current account and cleared only on confirmed success. Order creation additionally stores a non-authentication request key and a frozen retry payload in sessionStorage. Logout clears drafts and pending attempts. A transactional database reservation keyed by actor and request key prevents duplicate orders; a payload digest rejects conflicting retries. Current authorization and CSRF remain required. Purging an order retains a reservation with a null order id, preventing recreation by an old retry. These reservations are not expired automatically.

---

## What AI tools must not do

- Invent “temporary” hardcoded admin passwords or API keys in source.
- Disable security middleware or CSP without replacing with an equal or stronger control.
- Log full session cookies, passwords, or card data.
- Add file-upload endpoints without type/size checks and storage outside the web root (or with safe serving).
- Assume Flight facades or Laravel-style auth exist — verify in vendor/docs.

---

## Related docs

- Flight security: https://docs.flightphp.com/en/v3/learn/security  
- Project conventions: [AGENTS.md](AGENTS.md)  
- Human setup: [README.md](README.md)
