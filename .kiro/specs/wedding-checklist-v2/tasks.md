# Implementation Plan: Wedding Checklist v2 (Phase 1)

## Overview

Implementation is ordered so each step leaves the app working and testable: database migration first, then the PHP data layer, auth rewrite, item/group/settings actions, sync, migration action, user management, the front end split, the new screens, tests and docs. The stack stays PHP (Vercel `vercel-php`, local PHP 8.6) with Supabase PostgREST; the front end is plain JavaScript with no build step. `checklist_state` and `login_attempts` are never dropped or modified.

## Environment Notes for Executing Agents

- System `php` is 7.4 and MUST NOT be used. Use `$env:TEMP\php86\php.exe` with `PHPRC=%TEMP%\php86`.
- The shared `execute_pwsh` terminal is unreliable. Redirect command output to a file (for example under `$env:TEMP`) and read that file.
- Never print `.env` values (service key, `APP_SESSION_SECRET`, password hash) in output, logs or files.
- Tests that write to Supabase use `zz`-prefixed rows and usernames and always clean up. Never run the migration against real `checklist_state` rows; use a synthetic seed and synthetic legacy fixture.
- The agent never pushes to git.
- Test command: `tests/run-tests.ps1 -Php "$env:TEMP\php86\php.exe"` (with `PHPRC=%TEMP%\php86`).

## Tasks

- [x] 1. Database migration file and schema reference
  - [x] 1.1 Create `supabase/migrations/002_v2_phase1.sql` with tables, sequence, triggers, RLS and grants
    - Idempotent (`IF NOT EXISTS`, `CREATE OR REPLACE`); never drops `checklist_state` or `login_attempts`
    - No extensions (no `citext`/`pgcrypto`): IDs use `gen_random_uuid()`; case-insensitive usernames use a unique index on `lower(username)`
    - Sequence `sync_seq` with `grant usage, select ... to service_role`; tables `users`, `groups`, `items`, `settings`, `activity_log`, `migration_unmapped`, `meta`
    - `trg_sync_seq` trigger on `groups`, `items`, `settings` (before insert or update; `drop trigger if exists` first for idempotence)
    - Enable RLS on every new table; grant to `service_role` only; revoke from `anon`, `authenticated`
    - _Requirements: 1.1, 1.4, 5.1, 5.2, 8.8, 9.5, 14.1, 14.2_

  - [x] 1.2 Add the plpgsql RPC functions to the same migration file
    - `fn_save_item`, `fn_migrate_v1` (with legacy-key helper functions and dry-run rollback path), `fn_reorder`, `fn_soft_delete`, `fn_restore`, `fn_save_settings`, `fn_create_user`, `fn_user_action` (last-Owner protection rechecked atomically), `fn_change_password`, `fn_security_report`
    - Each is `SECURITY DEFINER` with `SET search_path = public, pg_temp`; `EXECUTE` revoked from `public`, `anon`, `authenticated` and granted to `service_role`
    - Activity log writes inside the same function; 5-minute coalescing for saves; no password or hash in log details
    - `fn_migrate_v1` never writes to or deletes from `checklist_state`; guarded by `meta.migrated_at`
    - _Requirements: 1.3, 1.5, 1.6, 1.7, 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8, 3.7, 3.8, 5.10, 8.1, 8.2, 8.5, 8.6, 8.7, 9.10, 9.11, 9.12, 9.13, 9.14, 14.1, 14.2_

  - [x] 1.3 Update `supabase/schema.sql` as the full reference
    - Existing two tables plus all new tables, triggers, grants and functions, so a fresh project can run `schema.sql` alone
    - Add a header comment pointing to `migrations/002_v2_phase1.sql` for existing projects
    - _Requirements: 15.6, 15.7, 14.1, 14.2_

- [x] 2. USER ACTION REQUIRED: apply `002_v2_phase1.sql` in Supabase
  - The agent MUST STOP here and ask the user to paste the full contents of `supabase/migrations/002_v2_phase1.sql` into the Supabase SQL Editor and run it. Use the `user_input` tool.
  - Integration tests cannot pass until this is applied. Do not continue to task 3 until the user confirms it ran without errors.
  - After the user confirms, the agent continues. If the user reports an SQL error, fix the migration file and ask the user to re-run it (the file is idempotent).
  - _Requirements: 15.6, 15.7, 16.1_

- [x] 3. PHP data layer
  - [x] 3.1 Create `src/db.php` Supabase helper
    - Functions for PostgREST GET/POST/PATCH and `/rest/v1/rpc/<fn>` calls using `sb_secret_` service key from env
    - RPC argument keys must match the `p_*` parameter names exactly; encode JSON object arguments as objects (`(object)[]`, not `[]`); do not call `curl_close()` (deprecated in PHP 8.5)
    - Map PostgREST error statuses to the App's own JSON error shape; never forward raw PostgREST bodies
    - Keep existing fail-closed behavior and timeouts used in v1
    - _Requirements: 14.3, 14.7, 14.9, 15.1, 15.5_

  - [x] 3.2 Create repository functions, seed data and legacy-key helper
    - `src/repo.php`: users, groups, items, settings, sync reads (with `limit+1` "more" detection), activity helpers
    - `src/seed_data.php`: DOCL, DOCP, STEPS, WAJIB, VEND, BARANG arrays extracted from the current `public/index.html`, serialized to JSON for `fn_migrate_v1`
    - Pure PHP helper mirroring the v1 legacy-key grammar (`pre-L-i`, `dl-i`, `w{i}-c/-a/-d`, `b{g}-{i}-p`, `sd`, `st` ...) so it is unit-testable
    - Wire `src/app.php` to `require` the new files without changing behavior yet
    - _Requirements: 1.2, 2.1, 2.2, 9.5_

  - [x]* 3.3 Write unit tests for the legacy-key helper and seed data shape
    - Add to `tests/unit.php` using the existing seeded-PRNG convention
    - **Property 5: Legacy key round-trip** (pure grammar part)
    - **Validates: Requirements 2.2, 2.5**

- [x] 4. Auth rewrite (individual accounts)
  - [x] 4.1 Rewrite cookie, login, logout and me in `src/app.php`
    - Cookie payload `{uid, role, iat, exp, pwc}` signed with HMAC-SHA256 and `APP_SESSION_SECRET`; 30 days; HttpOnly, SameSite=Strict, Secure on HTTPS
    - On each request load the user from the database; reject missing/inactive users and cookies with `pwc` older than `pw_changed_at` with 401; role checks use the database row
    - Login by username and password; unknown user runs `password_verify` against a dummy hash and returns the identical 401 body and 500 ms delay
    - Keep per-IP lockout (5 failures, 300 s, 429 with `Retry-After`, no username lookup while locked, HMAC-keyed `login_attempts`, 503 fail closed)
    - _Requirements: 5.1, 5.2, 5.13, 5.14, 5.15, 5.16, 6.1, 6.2, 6.3, 6.4, 6.5, 6.6, 6.7, 6.8, 6.9, 6.10_

  - [x] 4.2 Add first-run `bootstrap` action
    - While `users` is empty, accept `APP_PASSWORD_HASH` once to create the two Owner accounts (Husna, Firdaus) in one request
    - Once any user exists, reject `bootstrap` and the legacy password with 401/409
    - Expose a "no users yet" flag on the unauthenticated `me` response only in that state
    - _Requirements: 5.3, 5.17_

  - [x] 4.3 Add Origin check, Content-Type and header rules
    - State-changing requests with a mismatching `Origin` header return 403 before any database access
    - Non-JSON POST returns 415; malformed JSON or failed validation returns 400
    - All responses (including errors) carry `Content-Type`, `X-Content-Type-Options: nosniff` and `Cache-Control: no-store`
    - _Requirements: 14.4, 14.5, 14.6, 14.9, 14.10, 14.11, 15.9_

  - [x] 4.4 Update existing tests broken by the auth rewrite
    - Adjust `tests/unit.php` (cookie payload with `pwc`) and `tests/preservation.php` v1 shared-password checks; add a comment on each changed check naming the replacing requirement (for example "replaced by Requirement 5")
    - Keep all other existing checks unchanged
    - _Requirements: 16.3_

- [x] 5. Checkpoint - Ensure all tests pass
  - Run `tests/run-tests.ps1 -Php "$env:TEMP\php86\php.exe"` with `PHPRC=%TEMP%\php86`, writing output to a file and reading it. All checks must pass. Ask the user if questions arise.

- [x] 6. Item, group and settings API
  - [x] 6.1 Implement `item.add/rename/delete/restore/reorder/save` and `group.add/rename/delete/restore/reorder`
    - Trim and validate labels (1 to 120 characters, 400 otherwise); optional flag for Dokumen items
    - Soft delete and restore through RPC (group delete cascades to its items and returns `item_count`)
    - Reorder via `fn_reorder` (only `position` values change); unknown ID returns 404 with no change
    - `item.save` sends `revision` and `fields` to `fn_save_item`; 409 body has `applied`, `revision`, and per rejected field the stored value, revision and user name
    - _Requirements: 1.1, 1.3, 1.4, 1.5, 1.6, 1.7, 3.3, 3.4, 3.7, 3.8, 3.9, 3.12, 8.1, 8.3, 9.10, 9.11, 9.12, 9.13, 9.14_

  - [x] 6.2 Implement `settings.save` and the `state` action
    - `settings.save`: validate Akad_Date and reception date as real `YYYY-MM-DD` dates, venue and theme at most 200 characters; 400 naming the field and no change on failure; return stored values
    - `state`: return non-deleted groups, items (with `updated_by_name`, `updated_at`), settings and current `sync_position`
    - _Requirements: 4.4, 4.5, 4.6, 4.7, 8.1, 8.3_

- [x] 7. Sync action
  - [x] 7.1 Implement `sync` (`?since=<seq>&limit=500`)
    - Return only groups, items and settings with `sync_seq > since`, oldest first, capped at 500 with `more: true` and the new `position`
    - Include soft-deleted rows as `deletions: [{id, type}]`
    - Empty change set returns the unchanged position
    - _Requirements: 9.5, 9.6, 9.7, 9.20_

- [x] 8. Migration action and CLI
  - [x] 8.1 Implement Owner-only `migrate` and `migrate.confirm` actions
    - Build the legacy payload from `checklist_state` and the seed from `src/seed_data.php`, call `fn_migrate_v1`; return counts and the unmapped key list
    - Reject non-Owner callers with 403; `migrate.confirm` sets `meta.migration_confirmed`; never delete `checklist_state`
    - On failure return an error stating the migration failed and no changes were applied
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8, 2.10_

  - [x] 8.2 Create `tools/migrate.php` CLI
    - Runs only when `php_sapi_name() === 'cli'`; uses the same shared function and RPC as the action; prints counts and unmapped keys without printing secrets
    - _Requirements: 2.6, 2.10_

- [x] 9. User management and password change
  - [x] 9.1 Implement `users.list/create/reset_password/deactivate/delete`
    - Owner-only (role read from the database row); Member gets 403 with no change
    - Validate username (3 to 30 of letters, digits, dot, dash, underscore), display name (1 to 50), password (8 to 128); duplicate username (case-insensitive) returns 409; last-Owner protection returns 409
    - Responses never include a password or hash; activity log entries contain no secrets
    - _Requirements: 5.4, 5.5, 5.6, 5.9, 5.10, 5.11, 5.12, 8.2_

  - [x] 9.2 Implement `password.change`
    - Require correct current password (403 otherwise, no change) and new password of 8 to 128 characters; replace hash and reissue `wc_auth` cookie with the new `pwc`
    - _Requirements: 5.7, 5.8, 5.16_

- [x] 10. Checkpoint - Ensure all tests pass
  - Run `tests/run-tests.ps1 -Php "$env:TEMP\php86\php.exe"` with `PHPRC=%TEMP%\php86` (output to a file). All checks must pass. Ask the user if questions arise.

- [ ] 11. Front end split, store and editing
  - [x] 11.1 Split `public/index.html` into `index.html`, `app.js` and `app.css`; add store and render
    - Move styles to `app.css` and logic to `app.js` with no build step; update `.vercelignore` only if needed so the new files are served
    - Store keyed by ID (`ITEMS`, `GROUPS`, `SETTINGS`, `SYNC_POS`); render reads only from the store; load from `state`
    - Escape all user-supplied text; progress, budget totals and Baki (`max(0, Jumlah - Deposit)`) computed from non-deleted items
    - Editable event info (Akad_Date, reception date, venue, theme) with header, countdown and SPPIM tip recalculation; attribution line `dikemas kini oleh <nama>, <masa>` in Asia/Kuala_Lumpur `DD/MM/YYYY HH:mm`
    - Keep Malay UI, mobile-first layout and theme behavior
    - _Requirements: 1.2, 3.10, 3.14, 4.1, 4.2, 4.3, 4.4, 4.5, 8.4, 14.8, 15.2, 15.3, 15.4, 15.10, 15.11, 15.12_

  - [x] 11.2 Add per-section Edit mode, confirm dialog and undo
    - "Edit" toggle per section revealing add, rename, delete, move-up and move-down controls for items and groups; optional-flag control for Dokumen
    - Promise-based confirm dialog: item with data, and group delete showing the item count; no request sent on cancel
    - 10-second undo toast calling `item.restore`; on request failure show an error and revert the list
    - Show the API's label error message and keep the previous label
    - _Requirements: 3.1, 3.2, 3.5, 3.6, 3.8, 3.9, 3.11, 3.12, 3.13, 15.10, 15.11_

  - [ ] 11.3 Add autosave, offline queue and conflict dialog
    - 500 ms debounced per-field autosave with Save_Indicator ("Menyimpan…", "Disimpan ✓") sending the last known Revision
    - `localStorage` queue `wc2_queue_<uid>` flushed in order on `online` event or 15 s timer; a 400 drops only that change and shows a Malay message naming the item; clear the previous user's cached data and queue on user change
    - Conflict dialog on 409: show the other user's name and value and the user's own; "Guna nilai dia" replaces locally with no resend; "Guna nilai saya" resends with the Revision from the 409
    - _Requirements: 9.9, 9.15, 9.16, 9.17, 10.1, 10.2, 10.3, 10.4, 10.5, 10.6, 10.7, 10.8, 10.9, 10.10, 15.10, 15.11_

  - [~] 11.4 Add sync polling
    - One in-flight `sync` at a time, 10 s (±1 s) after the previous completes, paused while the tab is hidden, one poll within 1 s of becoming visible; immediate next poll when `more` is true
    - Apply changes and deletions in place without resetting scroll or active Section; keep focused field value and cursor and store the received Revision; recompute totals within 1 s
    - On network failure or 8 s timeout keep the Save_Indicator and retry at the next interval; on 401 stop polling and show login
    - _Requirements: 9.1, 9.2, 9.3, 9.4, 9.7, 9.8, 9.18, 9.19, 9.20_

- [ ] 12. Login, setup, Pengguna and change-password screens
  - [~] 12.1 Build the themed login page
    - `#login` in `index.html` using existing CSS variables and fonts, 7 `<i>` petals reusing `fall`, ornament `✿ ❀ ✿`, couple names "Husna & Firdaus", button "Log Masuk"
    - `autocomplete="username"` and `autocomplete="current-password"`, show/hide toggle with `aria-pressed`, no horizontal scroll from 320px to 1440px, petals static under `prefers-reduced-motion`
    - Messages: "Kata laluan salah." (keep username, clear password); 429 shows the remaining time in minutes and seconds and disables submit until 0; network failure or 10 s timeout shows a connection-failed message and re-enables submit; logout clears in-memory data and the password field
    - _Requirements: 7.1, 7.2, 7.3, 7.4, 7.5, 7.6, 7.7, 7.8, 7.9, 7.10, 7.11, 15.10, 15.11_

  - [~] 12.2 Build the first-run setup screen
    - Shown instead of the login form when the API reports no users; collects the legacy password and the two Owner accounts; calls `bootstrap`; then signs in
    - _Requirements: 5.3, 5.17_

  - [~] 12.3 Build the Pengguna and change-password screens
    - Pengguna (Owners only; nav entry rendered only for `owner`): list, create, reset password, deactivate, delete; show API errors in Malay
    - Change-password screen for every role calling `password.change`
    - Owner-only "Migrasi data" control calling `migrate` with a result summary and a separate confirm step
    - _Requirements: 5.4, 5.5, 5.6, 5.7, 5.18, 2.10, 15.10, 15.11_

- [ ] 13. Automated tests
  - [~] 13.1 Extend `tests/unit.php`
    - Cookie sign/verify with `pwc` and tamper variants, `client_ip`, Baki formula, KL-time formatter, offline-queue and sync-merge reducers, escaping helper
    - _Requirements: 5.13, 6.5, 3.14, 8.4, 9.8, 10.8, 14.8, 14.12, 16.1, 16.9_

  - [~] 13.2 Extend `tests/integration.php` (core, required)
    - Through the API only, with `zz`-prefixed usernames/labels and cleanup in all outcomes: Item_ID stability across add/delete/reorder, soft delete and restore, label validation, settings validation, role enforcement, last-Owner protection, password reset and deactivation invalidating cookies, lockout, conflict 409 responses, sync positions and tombstones, activity log entries (one per changed item, 5-minute coalescing)
    - Migration with a synthetic seed and synthetic legacy fixture only: round-trip, idempotence, unmapped keys, rollback on failure, and `checklist_state` untouched
    - _Requirements: 1.1, 1.7, 2.2, 2.4, 2.5, 2.8, 3.7, 3.9, 4.4, 5.5, 5.6, 5.9, 5.10, 6.1, 8.5, 8.6, 9.5, 9.13, 9.14, 9.20, 14.12, 16.1, 16.4, 16.5, 16.6, 16.7, 16.9, 16.10, 16.11_

  - [~] 13.3 Extend `tests/preservation.php`
    - Keep the existing checks; add a check calling `fn_security_report` asserting RLS on and no non-`service_role` grants for every table
    - Add checks for response headers, Origin 403, 415 and secret non-disclosure in responses and `public/` files
    - _Requirements: 14.1, 14.2, 14.3, 14.4, 14.9, 14.10, 14.12, 15.6, 15.7, 15.12, 16.8_

  - [ ]* 13.4 Write property-based tests in `tests/properties.php`
    - Seeded PRNG harness (`UNIT_SEED`/`UNIT_N`), at least 100 iterations each, tagged `Feature: wedding-checklist-v2, Property N: <title>`
    - **Property 1: Item_ID uniqueness and permanence**; **Property 2: Item_Data survives structural change**; **Property 3: Reorder touches only positions**; **Validates: Requirements 1.1, 1.4, 1.5, 1.6, 1.8**
    - **Property 5: Legacy key round-trip**; **Property 6: Migration is idempotent**; **Property 8: Migration failure is all-or-nothing**; **Validates: Requirements 2.4, 2.8, 2.9**
    - **Property 31: Revision-based save semantics match the conflict model**; **Property 30: Sync returns exactly the changes after the given position**; **Validates: Requirements 9.5, 9.10, 9.11, 9.12, 9.13, 9.14**
    - **Property 23: At least one active Owner is always preserved**; **Property 36: Every data-changing action writes exactly one attributable log entry**; **Validates: Requirements 5.10, 8.1**
    - **Property 45: Escaped rendering of user-supplied text**; **Validates: Requirements 14.8**

  - [~] 13.5 Extend `tests/smoke-live.php`
    - Served-HTML checks for the login page (7 petals, `✿ ❀ ✿`, autocomplete attributes), that `app.js` and `app.css` are served, and a login flow guard that uses the Owner accounts only when credentials are supplied via environment variables (never printed)
    - _Requirements: 7.1, 7.3, 7.11, 15.2, 15.3, 15.4, 16.2, 16.12_

  - [~] 13.6 Update `tests/run.php` and `tests/run-tests.ps1`
    - Register the new test files; keep the `-Php` parameter and `PHPRC` handling; ensure tests that write to Supabase clean up `zz` rows
    - _Requirements: 16.1, 16.2, 16.9, 16.11_

- [~] 14. Checkpoint - Ensure all tests pass
  - Run `tests/run-tests.ps1 -Php "$env:TEMP\php86\php.exe"` with `PHPRC=%TEMP%\php86` (output to a file). All checks must pass. Ask the user if questions arise.

- [ ] 15. Documentation and manual steps
  - [~] 15.1 Update `README.md`
    - Document the new file layout, the SQL migration step, required env vars (no values), the first-run setup, the Owner `migrate` action and `tools/migrate.php`, the test command with `PHPRC`, and the redeploy steps
    - _Requirements: 15.1, 15.2, 15.3, 15.8, 16.12, 2.10_

- [~] 16. USER ACTION REQUIRED: deploy, first-run setup, migration and live smoke test
  - The agent never pushes to git. The user performs these steps; the agent only guides and may run the final smoke test when asked.
  - Push the branch and redeploy on Vercel.
  - Open https://firdausandhusnawedding.vercel.app and complete the first-run setup to create the Husna and Firdaus Owner accounts.
  - Sign in as an Owner, run the "Migrasi data" (`migrate`) action, review the counts and unmapped keys, then confirm the migration.
  - Run `tests/smoke-live.php` against https://firdausandhusnawedding.vercel.app using `$env:TEMP\php86\php.exe` (never PHP 7.4) and confirm all checks pass.
  - _Requirements: 2.6, 2.7, 2.10, 5.3, 15.1, 16.1_

## Notes

- Tasks marked with `*` are optional and can be skipped for a faster MVP
- Core integration and preservation tests are required
- Each task references specific requirements for traceability
- Checkpoints run the full suite and require every check to pass
- Phase 2 items (payments, attachments, timeline, Activity_Log view) are out of scope

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.1"] },
    { "id": 1, "tasks": ["1.2"] },
    { "id": 2, "tasks": ["1.3"] },
    { "id": 3, "tasks": ["3.1"] },
    { "id": 4, "tasks": ["3.2"] },
    { "id": 5, "tasks": ["3.3", "4.1"] },
    { "id": 6, "tasks": ["4.2"] },
    { "id": 7, "tasks": ["4.3"] },
    { "id": 8, "tasks": ["4.4"] },
    { "id": 9, "tasks": ["6.1"] },
    { "id": 10, "tasks": ["6.2"] },
    { "id": 11, "tasks": ["7.1"] },
    { "id": 12, "tasks": ["8.1", "8.2"] },
    { "id": 13, "tasks": ["9.1"] },
    { "id": 14, "tasks": ["9.2"] },
    { "id": 15, "tasks": ["11.1"] },
    { "id": 16, "tasks": ["11.2"] },
    { "id": 17, "tasks": ["11.3"] },
    { "id": 18, "tasks": ["11.4"] },
    { "id": 19, "tasks": ["12.1"] },
    { "id": 20, "tasks": ["12.2"] },
    { "id": 21, "tasks": ["12.3"] },
    { "id": 22, "tasks": ["13.1", "13.2", "13.3", "13.5", "13.6"] },
    { "id": 23, "tasks": ["13.4"] },
    { "id": 24, "tasks": ["15.1"] }
  ]
}
```
