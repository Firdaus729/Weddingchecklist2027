# Wedding Checklist · Husna & Firdaus

Wedding planning checklist for the akad nikah on 29 Mei 2027 (Balairaya TPI Larkin).
It tracks pre-marriage steps, document checklists, vendor bookings with deposits and balances,
and items to buy, with all progress saved to a Supabase database.

## Stack
| Part | Technology |
|---|---|
| Front end | Single HTML page, plain JavaScript, no build step (`public/index.html`) |
| Backend | PHP 8.6 JSON API (`public/api.php`, `src/bootstrap.php`) |
| Database | Supabase Postgres, accessed through the PostgREST API with cURL |
| Auth | One shared password, stored as a `password_hash()` in `.env`; PHP session cookie |

The browser talks only to PHP. The Supabase secret key stays on the server, and the
public (publishable) key has no access to the table.

## Features
- **Ringkasan:** wedding details, countdown, budget totals, pre-marriage steps for both sides
- **Dokumen:** document checklists for the groom and bride
- **Tempahan:** vendors and required costs with total, deposit and automatic balance
- **Barangan:** items to buy by event, with date done and price totals
- **Panduan SPPIM:** step-by-step guide for the online marriage application
- Overall progress bar
- Autosave half a second after each change, with a save status indicator
- Offline fallback: a copy is kept in the browser's localStorage and synced when the server is reachable
- Login lock for 5 minutes after 5 wrong passwords

## Project structure
```
public/
  index.html        checklist UI
  api.php           API: login, logout, state, save
src/
  bootstrap.php     .env loader and Supabase client
supabase/
  schema.sql        table, RLS and grants
tests/
  run.php           database + API test suite
  run-tests.ps1     starts a temp server and runs the suite (Windows)
hash-password.php   generates APP_PASSWORD_HASH
.env.example        config template
```

## Setup
1. **Supabase:** create a project, then run `supabase/schema.sql` in the SQL Editor.
   It creates the `checklist_state` table, turns on Row Level Security, grants access to
   `service_role` only and revokes access from `anon` and `authenticated`.
2. **Config:** copy `.env.example` to `.env` and fill in:
   - `SUPABASE_URL`: `https://<project-ref>.supabase.co`
   - `SUPABASE_SERVICE_KEY`: the **secret** key (`sb_secret_...`) from Settings > API Keys.
     The publishable key will not work. A legacy `service_role` key (`eyJ...`) also works.
3. **Password:** run `php hash-password.php "your password"` and paste the printed line into `.env`.
4. **Run locally:**
   ```
   php -S localhost:8000 -t public
   ```
   Open http://localhost:8000 and log in.

### Requirements
- PHP 8.1 or later (tested on 8.6.0) with the `curl`, `openssl` and `mbstring` extensions
- On Windows, PHP ships without CA certificates, so HTTPS calls to Supabase fail with
  "unable to get local issuer certificate". Download https://curl.se/ca/cacert.pem and add to `php.ini`:
  ```
  curl.cainfo="C:\path\to\cacert.pem"
  openssl.cafile="C:\path\to\cacert.pem"
  ```

## Tests
```
powershell -ExecutionPolicy Bypass -File tests\run-tests.ps1 -Php C:\path\to\php.exe
```
The script checks PHP syntax, starts a temporary server on port 8099 with a random test
password and runs `tests/run.php`. The suite covers the following:
- Database read, write, upsert and delete
- Login, logout and the brute-force lock
- Input validation and the cross-site request guard
- The secret key never reaching the browser

It writes temporary `zztest-*` and `zzapi-*` rows and deletes them afterwards.
To also check that the publishable key is blocked, add `SUPABASE_ANON_KEY=` to `.env`.

## Deploy
- Point the web server's document root at `public/` so `.env`, `src/` and `tests/` are not reachable.
- Serve over HTTPS. The session cookie gets the `Secure` flag automatically under HTTPS.
- Never commit `.env`. It is listed in `.gitignore`.

## Data model
Every checkbox and input is one row in `checklist_state`:

| column | type | example |
|---|---|---|
| `key` | text, primary key | `dl-3`, `v0-a`, `sd` |
| `value` | jsonb | `true`, `"1500"`, `"2027-05-01"` |
| `updated_at` | timestamptz | set on every save |
