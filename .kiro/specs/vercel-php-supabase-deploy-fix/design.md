# Vercel PHP Supabase Deploy Fix Bugfix Design

## Overview

The app works locally with `php -S`, but on Vercel the PHP backend never runs. Vercel has no native PHP runtime, so `public/api.php` is served as a static file. Live evidence: `GET /api.php?action=state` returns byte-identical source with `Content-Type: application/x-httpd-php`, and `POST /api.php?action=login` returns 405. Supabase is never reached, and the backend source is public.

The fix has four parts:

1. Run PHP on Vercel through the community runtime `vercel-php@0.9.0` (PHP 8.5), configured in `vercel.json` for `api/*.php`.
2. Move the handler into `src/app.php` and share it between the Vercel entry `api/index.php` and a local dev router. `public/` then holds only `index.html`, so no PHP is in the static output.
3. Replace file sessions with a stateless HMAC-signed cookie, and replace the session-based lockout with a Supabase-backed counter keyed by hashed client IP.
4. Read all configuration from environment variables (with `.env` as a local fallback), and document the Vercel setup.

### Design decisions and alternatives

| Decision | Chosen | Alternatives | Reason |
|---|---|---|---|
| Runtime | `vercel-php@0.9.0` via `"functions": {"api/*.php": {"runtime": "vercel-php@0.9.0"}}` | Docker container on Vercel (PHP 8.6, more setup, untested); another PHP host (Render/Railway) | Smallest change, stays on Vercel, keeps the static front end. Risk: the runtime is community-maintained and not by Vercel. A Docker or other host remains the fallback if it breaks. |
| Handler layout | Logic in `src/app.php`, called by `api/index.php` and a local router script | Duplicate the handler; keep `public/api.php` as a shim | One code path. Vercel function files can require files outside `api/` because all root files are uploaded (per the vercel-php README). |
| Local `/api.php` | `php -S -t public dev-router.php` maps `/api.php` to the handler | Keep a shim in `public/api.php` and exclude it from output | A router keeps `public/` free of PHP, so nothing PHP can be served statically. This is simpler and more reliable than exclusion rules. |
| Auth state | Stateless signed cookie | Native file sessions; Supabase-stored sessions | Serverless instances share no disk. A signed cookie needs no storage and no extra DB call per request. |
| Lockout state | Supabase `login_attempts` table keyed by HMAC of IP | Cookie counter only; in-memory | A cookie counter is bypassed by dropping the cookie. In-memory state is per instance. Supabase is already a dependency. |
| Counter failure on login | Fail closed (503) | Fail open and log | Fail open lets an attacker disable the lockout by breaking the counter call. Only login is affected. |

## Glossary

- **Bug_Condition (C)**: A request to the Vercel deployment that depends on PHP execution (`/api.php`, `/public/api.php`), on native sessions, or on a session-stored lockout counter.
- **Property (P)**: The request runs as a PHP function, returns JSON (never source), authenticates with a signed cookie, and enforces a lockout that survives across instances and cookie clearing.
- **Preservation**: Local `php -S` behavior, status codes (401, 415, 400, 429), secret non-disclosure, Supabase header rules, cookie flags, and denial of `/src/bootstrap.php` and `.env`.
- **vercel-php**: Community runtime that runs PHP as a Vercel Function.
- **handle_request()**: New function in `src/app.php` containing the former `public/api.php` logic.
- **wc_auth**: New stateless auth cookie, `base64url(payload) . "." . base64url(HMAC-SHA256(payload, APP_SESSION_SECRET))`.
- **login_attempts**: New Supabase table holding per-IP failure counts and lock expiry.
- **Client IP**: First hop of `X-Forwarded-For` on Vercel, `REMOTE_ADDR` locally.

## Bug Details

### Bug Condition

The bug manifests when a request targets the PHP backend on Vercel. No PHP runtime or route exists (no `vercel.json`, no `api/`), so the file is served as static content or rejected with 405. Even if PHP ran, file-based sessions and the session-stored lockout counter would not persist across serverless instances.

**Formal Specification:**
```
FUNCTION isBugCondition(input)
  INPUT: input of type HttpRequest to the Vercel deployment
  OUTPUT: boolean

  RETURN input.path IN ["/api.php", "/public/api.php"]
         OR (input.needsSession AND input.sessionStoredInNativeFileSession)
         OR (input.isFailedLogin AND input.lockoutStoredInSession)
END FUNCTION
```

### Examples

- `GET /api.php?action=state` returns 200 `application/x-httpd-php` with the raw PHP source. Expected: 401 JSON when unauthenticated, or 200 JSON state when authenticated.
- `POST /api.php?action=login` returns 405. Expected: 200 `{"ok":true}` with a `wc_auth` cookie, or 401 for a wrong password.
- Login succeeds on instance A, then `GET state` lands on instance B and finds no session. Expected: B verifies the signed cookie and returns state.
- Five wrong passwords, then the client drops its cookie jar and tries again. Expected: still 429, because the counter is keyed by IP in Supabase.
- Edge: `GET /public/api.php` and `/api/index.php` must never show source. Expected: JSON, 403 or 404.
- Edge: `SUPABASE_URL` missing. Expected: 500 `Server not configured` that lists the variable names only.

## Expected Behavior

### Preservation Requirements

**Unchanged Behaviors:**
- Local `php -S` development works, including `.env` loading and `api.php` calls from the front end.
- Unauthenticated protected requests return 401. Non-JSON POST returns 415. Invalid input returns 400. Lockout returns 429.
- `SUPABASE_SERVICE_KEY`, `APP_PASSWORD_HASH` and `APP_SESSION_SECRET` never appear in responses. Missing-config errors list names only.
- `apikey` header always, `Authorization: Bearer` only for `eyJ` keys. The publishable key stays blocked, and RLS plus service_role-only grants stay.
- Auth cookie stays `HttpOnly`, `SameSite=Strict`, `Path=/`, and `Secure` over HTTPS.
- `/src/bootstrap.php` and `.env` are not served.
- The 500 ms delay on failed login stays.
- `.env.example` holds placeholders only.

**Scope:**
All requests that do not depend on PHP execution, native sessions or the session lockout are unaffected. This includes:
- `GET /` serving `public/index.html`.
- Front-end code, which keeps calling `api.php?action=...`.
- The Supabase `checklist_state` table and its queries.

## Hypothesized Root Cause

Confirmed by live evidence (byte-identical source, `application/x-httpd-php`, POST 405):

1. **No PHP runtime configured**: There is no `vercel.json` and no `api/` directory, so Vercel treats `public/api.php` as a static asset. This is the primary cause and explains 1.1, 1.2, 1.3 and 1.8.
2. **No route for `/api.php`**: Nothing rewrites `/api.php` to a function (1.7).
3. **No env source on Vercel**: `.env` is not deployed. `load_env` reads only `getenv` for four keys and has no session secret (1.4). On Vercel, `getenv`, `$_ENV` and `$_SERVER` may not all be populated.
4. **Instance-local state**: `session_start()` writes to local disk and the lockout counter lives in `$_SESSION`. Neither is shared between serverless instances, and the counter is bypassed by dropping the cookie (1.5, 1.6).

## Correctness Properties

Property 1: Bug Condition - PHP backend executes with stateless auth and shared lockout

_For any_ request where the bug condition holds (isBugCondition returns true), the fixed system SHALL execute the PHP handler as a Vercel Function, return a JSON response with `Content-Type: application/json` and no PHP source, verify authentication through the HMAC-signed `wc_auth` cookie (rejecting tampered, expired, unsigned, or fingerprint-mismatched cookies with 401), and enforce the 5-failure, 300-second lockout (429) from the Supabase-backed per-IP counter regardless of cookie state or instance.

**Validates: Requirements 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8**

Property 2: Preservation - Non-buggy request behavior

_For any_ request where the bug condition does NOT hold (isBugCondition returns false), the fixed system SHALL produce the same result as the original, preserving local `php -S` operation, status codes 401, 415, 400 and 429, secret non-disclosure, Supabase header rules, cookie flags, and denial of `/src/bootstrap.php` and `.env`.

**Validates: Requirements 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7, 3.8, 3.9, 3.10, 3.11**

## Fix Implementation

### Changes Required

**File**: `vercel.json` (new)
- `outputDirectory: "public"` for the static `index.html`.
- `functions: {"api/*.php": {"runtime": "vercel-php@0.9.0"}}`.
- `rewrites: [{"source": "/api.php", "destination": "/api/index.php"}]`.

**File**: `.vercelignore` (new)
- Exclude `tests/`, `.env`, `*.md`, `.git`. `src/` and `api/` must remain included.

**File**: `api/index.php` (new)
- Thin Vercel entry. Requires `../src/bootstrap.php` and `../src/app.php`, then calls `handle_request()`.

**File**: `src/app.php` (new, logic moved from `public/api.php`)
- `handle_request()` with the existing action routing, validation and response helper.
- Remove `session_start()` and all `$_SESSION` use.
- **Config check**: if any of `SUPABASE_URL`, `SUPABASE_SERVICE_KEY`, `APP_PASSWORD_HASH`, `APP_SESSION_SECRET` is missing, return 500 `{"ok":false,"error":"Server not configured","missing":[names]}`. Names only, never values. Require `APP_SESSION_SECRET` to be at least 32 bytes.
- **Auth cookie `wc_auth`**: payload JSON `{exp, iat, v}`, where `v` is a short hash fingerprint of `APP_PASSWORD_HASH`. Cookie value is `base64url(payload) . "." . base64url(HMAC-SHA256(payload, APP_SESSION_SECRET))`. Verify with `hash_equals`, then check `exp` and `v`. Lifetime 30 days. Flags: `HttpOnly`, `SameSite=Strict`, `Path=/`, `Secure` when HTTPS (`X-Forwarded-Proto: https` or `$_SERVER['HTTPS']`). Logout sends an expired cookie. Rotating `APP_SESSION_SECRET` or changing `APP_PASSWORD_HASH` invalidates all sessions.
- **Lockout**: key is `HMAC-SHA256(client_ip, APP_SESSION_SECRET)`, so raw IPs are never stored. Before password check, read the row. If `lock_until` is in the future, return 429. On failure, increment `fails`. At 5, set `lock_until = now + 300` and reset `fails`. On success, delete the row. Failure keeps the 500 ms delay. If any counter call fails, return 503 on login (fail closed). Other actions are unaffected.
- **Client IP**: first entry of `X-Forwarded-For` on Vercel, otherwise `REMOTE_ADDR`.
- Do not use deprecated APIs. Do not call `curl_close`. Valid on PHP 8.5 and 8.6.

**File**: `src/bootstrap.php`
- `load_env` reads each key from `getenv`, then `$_ENV`, then `$_SERVER`, overriding `.env` values. Add `APP_SESSION_SECRET` and `SUPABASE_ANON_KEY` to the list.
- `Supabase` gains a generic method for `login_attempts` (select, upsert, delete) that reuses the existing header rules, and drops `curl_close`.

**File**: `dev-router.php` (new, local only)
- Router script for `php -S localhost:8000 -t public dev-router.php`. Maps `/api.php` to `handle_request()`, returns `false` for existing static files, and denies `/src/*` and dotfiles.

**File**: `public/api.php` (delete)
- Removes the only PHP file from the static output.

**File**: `supabase/schema.sql`
- Add `login_attempts(ip_hash text primary key, fails int not null default 0, lock_until timestamptz, updated_at timestamptz not null default now())`, with RLS enabled, no policies for anon or authenticated, and grants to `service_role` only.

**File**: `tests/run.php`, `tests/run-tests.ps1`
- Start `php -S` with `dev-router.php`. Use the `wc_auth` cookie name. Add new cases (see Testing Strategy).

**File**: `tests/smoke-live.php` (new)
- `php tests/smoke-live.php <base_url>`. Needs no password. Checks:
  - `/` returns 200 HTML.
  - `/api.php?action=state` returns 401 JSON.
  - `POST` login with form encoding returns 415.
  - `/api/index.php` shows no source.
  - `/src/bootstrap.php` and `/.env` show no source.
  - No response body contains `<?php`.

**File**: `README.md`, `.env.example`
- Vercel section: Framework preset "Other", root directory, set env vars in Project Settings, redeploy. Generate the secret with `php -r "echo bin2hex(random_bytes(32));"`. Note that vercel-php is community-maintained.
- `.env.example` gets placeholders for `APP_SESSION_SECRET` and `SUPABASE_ANON_KEY` (optional, tests only).

**Residual limitations (to document):** Lockout is per IP, so users behind a shared IP share a lock. A stateless cookie cannot be revoked individually before expiry, only globally by rotating the secret. `X-Forwarded-For` is trusted only on Vercel, where the platform sets it.

## Testing Strategy

### Validation Approach

First surface counterexamples on the unfixed deployment and code, then verify the fix and preservation locally and against the live deploy.

### Exploratory Bug Condition Checking

**Goal**: Show the bug before the fix and confirm the root cause. If the evidence disagrees, re-hypothesize.

**Test Plan**: Run `tests/smoke-live.php` against the current deployment. Run the new cookie and lockout tests against the current session-based code.

**Test Cases**:
1. **Source exposure**: `GET /api.php?action=state` body contains `<?php` (fails on unfixed code).
2. **POST routing**: `POST /api.php?action=login` returns 405, not 401 or 200 (fails on unfixed code).
3. **Cookie-jar lockout**: Five failures, then a new jar still gets 429 (fails on unfixed code, since the counter is in the session).
4. **Missing runtime config**: no `vercel.json` or `api/` present (fails on unfixed code).

**Expected Counterexamples**:
- Raw source with `application/x-httpd-php`, and 405 on POST.
- Lockout bypassed by a fresh jar.
- Possible causes: no runtime, no rewrite, instance-local session state.

### Fix Checking

**Goal**: For all inputs where the bug condition holds, the fixed system produces the expected behavior.

**Pseudocode:**
```
FUNCTION expectedBehavior(result)
  RETURN result.executedAsPhpFunction = true
         AND NOT contains(result.body, "<?php")
         AND result.contentType STARTS WITH "application/json"
         AND (result.needsSession IMPLIES signedCookieVerified)
         AND lockoutEnforcedAcrossInstances
END FUNCTION

FOR ALL input WHERE isBugCondition(input) DO
  result := handleRequest_fixed(input)
  ASSERT expectedBehavior(result)
END FOR
```

### Preservation Checking

**Goal**: For all inputs where the bug condition does NOT hold, the fixed system matches the original.

**Pseudocode:**
```
FOR ALL input WHERE NOT isBugCondition(input) DO
  ASSERT originalFunction(input) = fixedFunction(input)
END FOR
```

**Testing Approach**: Property-based style generation is recommended for preservation, because it covers many request shapes and catches edge cases that hand-written cases miss.

**Test Plan**: Observe the 32 existing checks on unfixed code, then keep them passing after the fix. The only deliberate changes are the cookie name and the session-to-cookie mechanism.

**Test Cases**:
1. **Status codes**: 401 unauthenticated, 415 non-JSON POST, 400 invalid input, 429 locked.
2. **Secret non-disclosure**: responses never contain the service key, hash or session secret.
3. **Supabase headers**: `apikey` always, Bearer only for `eyJ`, and the publishable key is blocked (401).
4. **Static and denied paths**: `/` returns HTML, and `/src/bootstrap.php` and `/.env` are denied.

### Unit Tests

- Cookie sign/verify: valid, tampered payload, tampered signature, expired, unsigned, malformed, wrong password fingerprint.
- `load_env` precedence across `getenv`, `$_ENV`, `$_SERVER` and `.env`.
- Missing-config error lists names only and no values.
- Client IP extraction from `X-Forwarded-For` and `REMOTE_ADDR`.
- Lockout counter logic: increment, lock at 5, reset on success, fail closed (503) when the counter call errors.

### Property-Based Tests

- Random byte mutations of a valid cookie are always rejected with 401.
- Random `exp` values in the past are always rejected, and future values accepted.
- Random non-JSON content types on POST always return 415.
- Random valid and invalid `changes` payloads keep their original 200 and 400 outcomes.

### Integration Tests

- `tests/run.php` against `php -S` with `dev-router.php` and the real Supabase: login sets `wc_auth`, state and save work, logout clears the cookie.
- Tampered cookie returns 401. Expired cookie returns 401.
- Lockout persists across a cleared cookie jar (a new jar still gets 429). The test deletes its `login_attempts` row afterward.
- Changing `APP_PASSWORD_HASH` invalidates an existing cookie.
- `tests/smoke-live.php <base_url>` against the Vercel deployment after redeploy.
