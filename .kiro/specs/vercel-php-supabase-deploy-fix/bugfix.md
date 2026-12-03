# Bugfix Requirements Document

## Introduction

The wedding checklist app works locally with `php -S`, including the Supabase connection. After deployment to Vercel (https://firdausandhusnawedding.vercel.app/), the PHP backend never connects to Supabase because it never runs. Vercel has no native PHP runtime, so `public/api.php` is served as a static file. A GET to `/api.php?action=state` returns the raw PHP source with `Content-Type: application/x-httpd-php`, and a POST to `/api.php?action=login` returns 405. The front end therefore cannot load, save or authenticate.

Related deployment gaps make a plain runtime fix insufficient. The `.env` file is not deployed, so secrets must come from Vercel Environment Variables. Native PHP file sessions and the session-stored lockout counter are unreliable across serverless instances. The front end calls a relative `api.php` that no function serves.

The fix must keep local development, the existing tests and the existing security behaviors working.

## Bug Analysis

### Current Behavior (Defect)

1.1 WHEN a client requests `GET /api.php?action=state` on the Vercel deployment THEN the system serves the raw source of `public/api.php` as a static file with `Content-Type: application/x-httpd-php` and does not execute PHP.

1.2 WHEN a client sends `POST /api.php?action=login`, `save` or `logout` on the Vercel deployment THEN the system responds with HTTP 405 because the static file host does not accept POST, and no request reaches Supabase.

1.3 WHEN the app is deployed to Vercel THEN the system has no `vercel.json` and no `api/` function directory, so no PHP runtime is configured and no function serves PHP requests.

1.4 WHEN the backend runs on Vercel THEN the system finds no `.env` file, and the required configuration (`SUPABASE_URL`, `SUPABASE_SERVICE_KEY`, `APP_PASSWORD_HASH`, `SUPABASE_TABLE`, session secret) is not documented or required as Vercel Environment Variables.

1.5 WHEN the backend runs as a serverless function with native PHP file sessions (cookie `wc_session`) THEN the system loses session data between instances, so a successful login may not persist across requests.

1.6 WHEN failed login attempts are counted in `$_SESSION` THEN the system loses the counter between instances, so the 5-failure lockout (HTTP 429) is unreliable and can be bypassed by sending requests to different instances or by dropping the cookie.

1.7 WHEN the front end calls the relative path `api.php?action=...` on Vercel THEN the system has no route that maps `/api.php` to a function.

1.8 WHEN the PHP source of `public/api.php` is requested over HTTP THEN the system exposes the backend source code to any visitor.

### Expected Behavior (Correct)

2.1 WHEN a client requests `GET /api.php?action=state` on the Vercel deployment THEN the system SHALL execute the PHP code as a Vercel Function, return JSON with a JSON content type, and never return PHP source.

2.2 WHEN a client sends `POST /api.php?action=login`, `save` or `logout` on the Vercel deployment THEN the system SHALL route the request to the PHP function, execute it, and communicate with Supabase using the configured keys.

2.3 WHEN the app is deployed to Vercel THEN the system SHALL include a `vercel.json` and an `api/` PHP entry point that configure a PHP runtime (`vercel-php@0.9.0`, PHP 8.5) for `api/*.php`. The code SHALL run on both PHP 8.5 and the local PHP 8.6.

2.4 WHEN the backend runs on Vercel THEN the system SHALL read `SUPABASE_URL`, `SUPABASE_SERVICE_KEY`, `APP_PASSWORD_HASH`, `SUPABASE_TABLE` and the session secret (`APP_SESSION_SECRET`) from environment variables. The README and `.env.example` SHALL document these as Vercel Environment Variables.

2.5 WHEN a user logs in successfully THEN the system SHALL issue a stateless signed cookie (HMAC with `APP_SESSION_SECRET`, with an expiry) that any function instance can verify. It SHALL reject tampered, expired or unsigned cookies as unauthenticated.

2.6 WHEN failed logins reach 5 THEN the system SHALL enforce the lockout (HTTP 429) using state that survives across instances (a signed cookie, a Supabase-backed counter, or both), and SHALL document any residual limitation.

2.7 WHEN the front end calls `api.php?action=...` on Vercel THEN the system SHALL route `/api.php` (via `vercel.json` rewrites or an equivalent change to the front end) to the PHP function, and the front end SHALL work without behavior changes for the user.

2.8 WHEN `public/api.php` or any other PHP source path is requested over HTTP on Vercel THEN the system SHALL NOT return raw PHP source. It SHALL return the function's JSON response or a 403/404.

### Unchanged Behavior (Regression Prevention)

3.1 WHEN the app runs locally with `php -S` THEN the system SHALL CONTINUE TO work, including loading `.env` and calling `api.php` from `public/`.

3.2 WHEN the existing tests (`tests/run.php`, `tests/run-tests.ps1`) are run THEN the system SHALL CONTINUE TO pass all 32 checks, with only deliberate updates for the session mechanism.

3.3 WHEN a request is unauthenticated and needs authentication THEN the system SHALL CONTINUE TO return HTTP 401.

3.4 WHEN a POST body is not JSON THEN the system SHALL CONTINUE TO return HTTP 415.

3.5 WHEN a request has invalid input (for example a malformed `changes` payload or a missing password) THEN the system SHALL CONTINUE TO return HTTP 400.

3.6 WHEN a client is locked out after 5 failed logins THEN the system SHALL CONTINUE TO return HTTP 429.

3.7 WHEN any response is sent to the browser THEN the system SHALL CONTINUE TO keep `SUPABASE_SERVICE_KEY`, `APP_PASSWORD_HASH` and `APP_SESSION_SECRET` out of the response.

3.8 WHEN `SUPABASE_SERVICE_KEY` is used THEN the system SHALL CONTINUE TO send the `apikey` header, and the `Authorization: Bearer` header only for legacy `eyJ` keys. It SHALL CONTINUE TO block the publishable key (HTTP 401) and keep the schema's RLS and service_role-only grants.

3.9 WHEN the session cookie is set THEN the system SHALL CONTINUE TO use `HttpOnly` and `SameSite=Strict`, and `Secure` when served over HTTPS.

3.10 WHEN `/src/bootstrap.php` or `.env` is requested over HTTP THEN the system SHALL CONTINUE TO deny access (403/404).

3.11 WHEN `.env.example` is committed THEN the system SHALL CONTINUE TO contain only placeholder values and no real secrets. Replacing the real secrets in the unpushed commit 77e0184 is a related open issue that the fix must not worsen.

## Bug Condition

```pascal
FUNCTION isBugCondition(X)
  INPUT: X of type HttpRequest to the Vercel deployment
  OUTPUT: boolean

  RETURN X.path = "/api.php"
         OR X.path = "/public/api.php"
         OR (X.needsSession AND X.sessionStoredInNativeFileSession)
         OR (X.isFailedLogin AND X.lockoutStoredInSession)
END FUNCTION
```

```pascal
// Property: Fix Checking
FOR ALL X WHERE isBugCondition(X) DO
  result ← handleRequest'(X)
  ASSERT result.executedAsPhpFunction = true
     AND result.body does not contain PHP source
     AND result.contentType = "application/json"
     AND (X.needsSession IMPLIES auth verified via signed stateless cookie)
     AND (lockout enforced independently of instance)
END FOR
```

```pascal
// Property: Preservation Checking
FOR ALL X WHERE NOT isBugCondition(X) DO
  ASSERT handleRequest(X) = handleRequest'(X)
END FOR
```

Counterexample: `GET https://firdausandhusnawedding.vercel.app/api.php?action=state` returns 200 with `application/x-httpd-php` and the raw source of `public/api.php`.
