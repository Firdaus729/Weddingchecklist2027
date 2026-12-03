# Implementation Plan

## Overview

Fix the Vercel deployment so the PHP backend runs as a Vercel Function with stateless auth and a Supabase-backed lockout. Order: exploration test, preservation tests, fix, docs and secrets, checkpoint, manual deploy steps.

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1", "2"] },
    { "id": 1, "tasks": ["3.1", "3.2", "3.3", "3.4"] },
    { "id": 2, "tasks": ["3.5", "4"] },
    { "id": 3, "tasks": ["3.6", "3.7"] },
    { "id": 4, "tasks": ["5"] },
    { "id": 5, "tasks": ["6"] }
  ]
}
```

## Tasks

Local test environment: use PHP 8.6.0 at `%TEMP%\php86\php.exe` with `PHPRC=%TEMP%\php86` (curl, openssl, CA bundle configured). The system `php` is 7.4 and too old. `tests/run-tests.ps1` takes a `-Php` parameter, for example `.\tests\run-tests.ps1 -Php "$env:TEMP\php86\php.exe"`. Any test that writes to Supabase (`checklist_state`, `login_attempts`) must delete its rows in a `finally`/cleanup step, including when the test fails.

- [x] 1. Write bug condition exploration test
  - **Property 1: Bug Condition** - PHP backend executes with stateless auth and shared lockout
  - **CRITICAL**: This test MUST FAIL on unfixed code - failure confirms the bug exists
  - **DO NOT attempt to fix the test or the code when it fails**
  - **NOTE**: This test encodes the expected behavior - it will validate the fix when it passes after implementation
  - **GOAL**: Surface counterexamples that demonstrate the bug exists
  - **Scoped PBT Approach**: Scope the property to the concrete failing cases: path `/api.php` or `/public/api.php`, and failed logins counted in `$_SESSION`
  - Create `tests/smoke-live.php` (`php tests/smoke-live.php <base_url>`, no password needed) asserting for bug-condition requests: no body contains `<?php`; `GET /api.php?action=state` returns 401 JSON with `Content-Type` starting `application/json`; `POST /api.php?action=login` with form encoding returns 415 (not 405); `GET /public/api.php` and `/api/index.php` never show source
  - Add a local exploration test in `tests/run.php`: after 5 failed logins, a fresh cookie jar still gets 429, and the cookie is `wc_auth` (signed stateless cookie)
  - Add a config check: `vercel.json` and `api/index.php` exist and configure `vercel-php@0.9.0` for `api/*.php`
  - Run `php tests/smoke-live.php https://firdausandhusnawedding.vercel.app` and the local test on UNFIXED code, using PHP 8.6 from `%TEMP%\php86\php.exe`
  - **EXPECTED OUTCOME**: Tests FAIL (this is correct - it proves the bug exists)
  - Document counterexamples (for example: `GET /api.php?action=state` returns 200 `application/x-httpd-php` with raw source; `POST login` returns 405; a fresh cookie jar bypasses the lockout)
  - Local lockout test must delete any `login_attempts` rows it creates
  - Mark task complete when test is written, run, and failure is documented
  - _Requirements: 1.1, 1.2, 1.3, 1.5, 1.6, 1.7, 1.8_

- [x] 2. Write preservation property tests (BEFORE implementing fix)
  - **Property 2: Preservation** - Non-buggy request behavior
  - **IMPORTANT**: Follow observation-first methodology
  - Observe on UNFIXED code with PHP 8.6 and `php -S`: the 32 existing checks in `tests/run.php` pass; 401 unauthenticated, 415 non-JSON POST, 400 invalid input, 429 after 5 failures within a session; responses never contain the service key or password hash; `apikey` header always, Bearer only for `eyJ` keys; publishable key gives 401; cookie flags `HttpOnly` and `SameSite=Strict`; `/src/bootstrap.php` and `/.env` denied; `GET /` returns HTML
  - Write property-based tests (randomized generators) for: random non-JSON content types on POST always return 415; random valid and invalid `changes` payloads keep their 200/400 outcomes; responses never contain secret values
  - Keep the cookie name and session mechanism in assertions configurable so the deliberate update (`wc_auth`) is the only change after the fix
  - Run tests on UNFIXED code
  - **EXPECTED OUTCOME**: Tests PASS (this confirms baseline behavior to preserve)
  - Tests that write to Supabase must restore or delete their rows
  - Mark task complete when tests are written, run, and passing on unfixed code
  - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7, 3.8, 3.9, 3.10_

- [x] 3. Fix for PHP backend not running on Vercel (no runtime, instance-local sessions and lockout)

  - [x] 3.1 Add Vercel configuration and PHP entry point
    - Create `vercel.json` with `outputDirectory: "public"`, `functions: {"api/*.php": {"runtime": "vercel-php@0.9.0"}}`, and rewrite `/api.php` to `/api/index.php`
    - Create `.vercelignore` excluding `tests/`, `.env`, `*.md`, `.git`; keep `src/` and `api/`
    - Create `api/index.php` that requires `../src/bootstrap.php` and `../src/app.php`, then calls `handle_request()`
    - _Bug_Condition: isBugCondition(input) where input.path IN ["/api.php", "/public/api.php"]_
    - _Expected_Behavior: expectedBehavior(result) - executedAsPhpFunction, JSON content type, no PHP source_
    - _Preservation: front end keeps calling `api.php?action=...`; `GET /` still serves `public/index.html`_
    - _Requirements: 2.1, 2.2, 2.3, 2.7, 2.8, 3.10_

  - [x] 3.2 Move handler to `src/app.php` with stateless signed auth cookie
    - Move logic from `public/api.php` into `handle_request()`; remove `session_start()` and all `$_SESSION` use
    - Config check: missing `SUPABASE_URL`, `SUPABASE_SERVICE_KEY`, `APP_PASSWORD_HASH` or `APP_SESSION_SECRET` returns 500 `Server not configured` with variable names only; require `APP_SESSION_SECRET` of at least 32 bytes
    - Implement `wc_auth` cookie: payload `{exp, iat, v}` (`v` = short fingerprint of `APP_PASSWORD_HASH`), `base64url(payload) . "." . base64url(HMAC-SHA256)`, verify with `hash_equals`, check `exp` and `v`, 30-day lifetime
    - Flags `HttpOnly`, `SameSite=Strict`, `Path=/`, `Secure` when HTTPS (`X-Forwarded-Proto: https` or `$_SERVER['HTTPS']`); logout sends an expired cookie
    - Keep 401, 415, 400 behaviors and the 500 ms delay on failed login; never output secrets
    - Avoid deprecated APIs so the code runs on PHP 8.5 and 8.6
    - _Bug_Condition: isBugCondition(input) where input.needsSession AND input.sessionStoredInNativeFileSession_
    - _Expected_Behavior: expectedBehavior(result) - auth verified via signed stateless cookie; tampered, expired, unsigned cookies return 401_
    - _Preservation: Preservation Requirements from design (status codes, cookie flags, secret non-disclosure)_
    - _Requirements: 2.4, 2.5, 3.3, 3.4, 3.5, 3.7, 3.9_

  - [x] 3.3 Add Supabase-backed lockout and update bootstrap
    - In `src/bootstrap.php`: `load_env` reads each key from `getenv`, then `$_ENV`, then `$_SERVER`, overriding `.env`; add `APP_SESSION_SECRET` and `SUPABASE_ANON_KEY`; add select/upsert/delete for `login_attempts` reusing existing header rules (`apikey` always, Bearer only for `eyJ`); remove `curl_close`
    - In `src/app.php`: key = `HMAC-SHA256(client_ip, APP_SESSION_SECRET)`; check row before password; 429 while `lock_until` is in the future; increment on failure; at 5 failures set `lock_until = now + 300` and reset `fails`; delete row on success; fail closed with 503 on login if a counter call fails
    - Client IP: first entry of `X-Forwarded-For` on Vercel, otherwise `REMOTE_ADDR`
    - Add `login_attempts` table to `supabase/schema.sql` with RLS enabled, no anon/authenticated policies, grants to `service_role` only
    - _Bug_Condition: isBugCondition(input) where input.isFailedLogin AND input.lockoutStoredInSession_
    - _Expected_Behavior: expectedBehavior(result) - lockout enforced across instances and cleared cookie jars_
    - _Preservation: 429 on lockout, publishable key blocked (401), RLS and service_role-only grants_
    - _Requirements: 2.4, 2.6, 3.6, 3.8_

  - [x] 3.4 Add local dev router and remove static PHP
    - Create `dev-router.php` for `php -S localhost:8000 -t public dev-router.php`: map `/api.php` to `handle_request()`, return `false` for existing static files, deny `/src/*` and dotfiles
    - Delete `public/api.php` so `public/` holds no PHP
    - Update `tests/run-tests.ps1` to start `php -S` with `dev-router.php` and keep the `-Php` parameter; update `tests/run.php` for the `wc_auth` cookie name
    - _Bug_Condition: isBugCondition(input) where input.path = "/public/api.php"_
    - _Expected_Behavior: expectedBehavior(result) - never return PHP source_
    - _Preservation: local `php -S` development with `.env` loading keeps working_
    - _Requirements: 2.8, 3.1, 3.2, 3.10_

  - [x] 3.5 Add unit, property and integration tests for the new mechanism
    - Cookie sign/verify: valid, tampered payload, tampered signature, expired, unsigned, malformed, wrong password fingerprint
    - Property tests: random byte mutations of a valid cookie always return 401; random past `exp` rejected, future accepted
    - `load_env` precedence across `getenv`, `$_ENV`, `$_SERVER`, `.env`; missing-config error lists names only; client IP extraction
    - Lockout: increment, lock at 5, reset on success, 503 when counter call errors, new cookie jar still gets 429; changing `APP_PASSWORD_HASH` invalidates an existing cookie
    - All tests that write to Supabase (`checklist_state`, `login_attempts`) delete or restore their rows in cleanup, even on failure
    - Run with `.\tests\run-tests.ps1 -Php "$env:TEMP\php86\php.exe"`
    - _Requirements: 2.5, 2.6, 3.2, 3.6, 3.7_

  - [x] 3.6 Verify bug condition exploration test now passes
    - **Property 1: Expected Behavior** - PHP backend executes with stateless auth and shared lockout
    - **IMPORTANT**: Re-run the SAME test from task 1 - do NOT write a new test
    - The local portion (cookie-jar lockout, `wc_auth`, config files) runs now with PHP 8.6; the live `smoke-live.php` run against Vercel happens in task 6 after the user deploys
    - **EXPECTED OUTCOME**: Local test PASSES (confirms bug is fixed locally)
    - _Requirements: 2.1, 2.2, 2.3, 2.5, 2.6, 2.7, 2.8_

  - [x] 3.7 Verify preservation tests still pass
    - **Property 2: Preservation** - Non-buggy request behavior
    - **IMPORTANT**: Re-run the SAME tests from task 2 - do NOT write new tests
    - Run preservation property tests and all 32 existing checks with PHP 8.6
    - **EXPECTED OUTCOME**: Tests PASS (confirms no regressions; only the cookie name and session mechanism changed deliberately)
    - Confirm no test rows remain in Supabase

- [x] 4. Update docs and replace real secrets in `.env.example`
  - Replace every real value in `.env.example` with placeholders only; add placeholders for `APP_SESSION_SECRET` and `SUPABASE_ANON_KEY` (optional, tests only)
  - Update `README.md` with a Vercel section: Framework preset "Other", set `SUPABASE_URL`, `SUPABASE_SERVICE_KEY`, `APP_PASSWORD_HASH`, `SUPABASE_TABLE`, `APP_SESSION_SECRET` in Project Settings, redeploy; secret generation with `php -r "echo bin2hex(random_bytes(32));"`; note that vercel-php is community-maintained; document residual limitations (per-IP lockout shared behind one IP, cookies revocable only globally by rotating the secret, `X-Forwarded-For` trusted on Vercel only)
  - Local commit `77e0184` (unpushed) contains the real secrets. ASK THE USER FOR CONFIRMATION before amending or rewriting it, because that rewrites their commit. If confirmed, amend only that commit with the placeholder `.env.example`; if not, leave history untouched and only fix the working tree. NEVER push.
  - Recommend the user rotate any secret that was exposed (Supabase service key, `APP_PASSWORD_HASH` password) since they appeared in a local commit and the working tree
  - _Requirements: 2.4, 3.11_

- [x] 5. Checkpoint - Ensure all local tests pass
  - Run `.\tests\run-tests.ps1 -Php "$env:TEMP\php86\php.exe"` and confirm all checks pass
  - Confirm `public/` contains no PHP, `.env.example` has only placeholders, and no test rows remain in Supabase
  - Ensure all tests pass, ask the user if questions arise.

- [~] 6. Manual steps for the user: database, environment, deploy, live verification
  - These steps require the user's accounts and cannot be done by the agent
  - Run the new `login_attempts` SQL from `supabase/schema.sql` in the Supabase SQL Editor
  - In Vercel Project Settings, set Environment Variables: `SUPABASE_URL`, `SUPABASE_SERVICE_KEY`, `APP_PASSWORD_HASH`, `SUPABASE_TABLE`, `APP_SESSION_SECRET` (at least 32 bytes, from `php -r "echo bin2hex(random_bytes(32));"`)
  - Review the local commits, then push and redeploy (the agent never pushes)
  - Run `php tests/smoke-live.php https://firdausandhusnawedding.vercel.app` with PHP 8.6 (`%TEMP%\php86\php.exe`) and confirm all checks pass (re-run of task 1 test against the live site)
  - Open the site, log in, save a change, reload to confirm it persists, and log out
  - If the `vercel-php` runtime fails, the fallback is a Docker-based function or another PHP host (see design decisions)
  - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.6, 2.7, 2.8_

## Notes

- Never push. Amend commit 77e0184 only with explicit user confirmation.
- Tests that modify Supabase must clean up their rows.
- Live verification (task 6) depends on the user running SQL, setting env vars and deploying.
