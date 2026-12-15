# Wedding Checklist · Husna & Firdaus

Wedding planning checklist for the akad nikah on 29 Mei 2027 (Balairaya TPI Larkin).
It tracks pre-marriage steps, document checklists, vendor bookings with deposits and balances,
and items to buy, with all progress saved to a Supabase database.

## Stack
| Part | Technology |
|---|---|
| Front end | Single HTML page, plain JavaScript, no build step (`public/index.html`) |
| Backend | PHP JSON API (`api/index.php` entry, `src/app.php` handler, `src/bootstrap.php`), runs as a Vercel Function |
| Database | Supabase Postgres, accessed through the PostgREST API with cURL |
| Auth | One shared password, stored as a `password_hash()` in `.env`; signed stateless cookie `wc_auth` |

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
api/
  index.php         Vercel entry point
public/
  index.html        checklist UI (the only static file)
src/
  app.php           API handler: login, logout, state, save
  bootstrap.php     .env loader and Supabase client
supabase/
  schema.sql        tables, RLS and grants
tests/              test suites (run.php, preservation.php, smoke-live.php, unit tests)
  run-tests.ps1     starts a temp server and runs the suite (Windows)
dev-router.php      router for the local PHP built-in server
vercel.json         Vercel routing and output directory
.vercelignore       files excluded from the deploy
hash-password.php   generates APP_PASSWORD_HASH
.env.example        config template
```

## Auth
Login sets a signed, stateless cookie `wc_auth` (HMAC-SHA256 with `APP_SESSION_SECRET`, valid
30 days). Changing the password hash or rotating `APP_SESSION_SECRET` logs everyone out.

After 5 failed logins an IP is locked for 5 minutes. Attempts are stored in the Supabase
`login_attempts` table, keyed by an HMAC of the IP, so the lock holds across serverless instances.

## Setup
1. **Supabase:** create a project, then run `supabase/schema.sql` in the SQL Editor.
   It creates the `checklist_state` and `login_attempts` tables, turns on Row Level Security,
   grants access to `service_role` only and revokes access from `anon` and `authenticated`.
2. **Config:** copy `.env.example` to `.env` and fill in:
   - `SUPABASE_URL`: `https://<project-ref>.supabase.co`
   - `SUPABASE_SERVICE_KEY`: the **secret** key (`sb_secret_...`) from Settings > API Keys.
     The publishable key will not work. A legacy `service_role` key (`eyJ...`) also works.
3. **Password:** run `php hash-password.php "your password"` and paste the printed line into `.env`.
4. **Session secret:** set `APP_SESSION_SECRET` in `.env` (at least 32 bytes):
   ```
   php -r "echo bin2hex(random_bytes(32));"
   ```
5. **Run locally:**
   ```
   php -S localhost:8000 -t public dev-router.php
   ```
   Open http://localhost:8000 and log in.

### Requirements
- PHP 8.1 or later with the `curl`, `openssl` and `mbstring` extensions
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
password and runs the suites in `tests/`. They cover the following:
- Database read, write, upsert and delete
- Login, logout and the brute-force lock
- Input validation and the cross-site request guard
- The secret key never reaching the browser

They write temporary `zztest-*` and `zzapi-*` rows and delete them afterwards.
To also check that the publishable key is blocked, set `SUPABASE_ANON_KEY` in `.env`.

To check a live deployment:
```
php tests/smoke-live.php https://<your-app>.vercel.app
```

## Deploy to Vercel
1. Import the repo in Vercel. Framework Preset: **Other**. Root Directory: the repo root.
   The output directory is set by `vercel.json`, so leave it unchanged.
2. In Project Settings > Environment Variables, set these for Production (and Preview if you use it):
   `SUPABASE_URL`, `SUPABASE_SERVICE_KEY`, `APP_PASSWORD_HASH`, `SUPABASE_TABLE`, `APP_SESSION_SECRET`.
3. Redeploy. Changed variables apply only to new deployments.
4. Verify with `php tests/smoke-live.php https://<your-app>.vercel.app`.

Generate the session secret with:
```
php -r "echo bin2hex(random_bytes(32));"
```

Notes:
- PHP on Vercel runs through `vercel-php`, which is community-maintained (PHP 8.5 on Vercel). It is not an official Vercel runtime.
- Never commit `.env`. It is listed in `.gitignore`. Rotate any secret that was ever committed or shared.

### Known limitations
- The lockout is per IP, so users behind one shared IP share the same counter.
- Cookies cannot be revoked individually. Rotating `APP_SESSION_SECRET` logs everyone out.
- `X-Forwarded-For` is trusted for the client IP only on Vercel.

## Data model
Every checkbox and input is one row in `checklist_state`:

| column | type | example |
|---|---|---|
| `key` | text, primary key | `dl-3`, `v0-a`, `sd` |
| `value` | jsonb | `true`, `"1500"`, `"2027-05-01"` |
| `updated_at` | timestamptz | set on every save |

## v2 Phase 1 (accounts, editing, sync)

v2 replaces the shared password and position-based storage. It adds individual accounts (Owner and Member roles), editing in the UI with stable item IDs, sync between devices every 10 s, and an offline save queue.

### Upgrade an existing project
1. In Supabase SQL Editor, run `supabase/migrations/002_v2_phase1.sql`. It is safe to re-run and never touches `checklist_state` or `login_attempts`.
2. Deploy. No new environment variables are needed. `APP_PASSWORD_HASH` is now only used once, on the first-run setup screen.
3. Open the site. While no accounts exist, a **Persediaan Kali Pertama** screen appears. Enter the old (v1) password and create the two Owner accounts.
4. As an Owner, open the **Pengguna** tab and press **Migrasi data** (you can press **Cuba dulu** first for a dry run). Check every tab, then press **Sahkan migrasi**. The old `checklist_state` rows are kept as a backup.

CLI alternative (local, PHP 8.1+): `php tools/migrate.php --dry-run`, `--apply`, `--status`, `--confirm`.

### Local run
```
php -S localhost:8000 -t public dev-router.php
```

### Tests
```
powershell -ExecutionPolicy Bypass -File tests\run-tests.ps1 -Php C:\path\to\php.exe
```
Tests write only rows prefixed `zz` (users, items, groups, namespaced migrations) and delete them afterwards. They never run the real migration or create real users.

Behind a TLS-inspecting corporate proxy, add the proxy's root certificate to the `cacert.pem` used by `curl.cainfo`, or HTTPS calls to Supabase fail with "unable to get local issuer certificate".

### Manual front-end checklist
| Step | Expected |
|---|---|
| Open the site while logged out | Themed login page with petals, "Log Masuk" button |
| Enter a wrong password | "Kata laluan salah.", username kept, password cleared |
| 5 wrong passwords | Countdown "Cuba lagi dalam N minit N saat", button disabled |
| Log in on two phones, tick a box on one | The other shows it within about 10 s |
| Both edit the same amount at once | One sees "Perubahan bertembung" and chooses a value |
| Turn off Wi-Fi, edit, reload | "Offline: disimpan dalam peranti sahaja"; edits sent when back online |
| Press Edit, delete an item | "Item dipadam · Batal" for 10 s; Batal restores it |
| Log in as a Member | No "Pengguna" tab; "Akaun" tab has change password only |

## v2 Phase 2 (bayaran, resit, keutamaan, majlis, log, eksport)

- **Tempahan:** split by majlis (Nikah, Persandingan, Bertandang, Belum diasingkan), with Bayaran 1–4 per item (Bayaran 1 is the old Deposit), Baki = Jumlah − all payments, and keutamaan Segera / Penting / Biasa set in Edit mode. "Pindah ke…" in Edit moves an item to another majlis.
- **Resit:** JPG/PNG receipts on every Tempahan and Barangan item. Images are re-encoded to JPEG ≤ 1.5 MB in the browser and stored in the private Supabase Storage bucket `receipts`. They are served only through `api.php?action=receipt.get` to logged-in users.
- **Log aktiviti:** in the Pengguna/Akaun tab.
- **Eksport:** "Cetak / Simpan PDF" and "Eksport Excel" (.xlsx, one sheet per tab) in the Ringkasan budget card. The Excel file also serves as a backup.

### Upgrade
1. Run `supabase/migrations/003_v2_phase2.sql` in the Supabase SQL Editor (safe to re-run).
2. The `receipts` bucket is created automatically on first use if missing (private, 3 MB, image/jpeg and image/png).
3. Deploy. No new environment variables.
