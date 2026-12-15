# Design Document

## Overview

Wedding Checklist v2 Phase 1 replaces position-keyed `checklist_state` rows with
stable-ID tables (`users`, `groups`, `items`, `settings`, `activity_log`,
`migration_unmapped`, `meta`), adds individual accounts with roles, keeps the
existing PHP/Vercel/Supabase stack unchanged, and adds polling-based sync with
revision-based conflict handling. `checklist_state` and `login_attempts` are
never dropped.

All atomic multi-row operations (migration, reorder, soft delete/restore, save
with conflict detection + activity log, user management with last-Owner
protection) are implemented as `plpgsql` functions in Postgres, called through
PostgREST's `/rest/v1/rpc/<fn>` endpoint. This is required because the API
reaches the database only through PostgREST (HTTP), which has no transaction
or multi-statement concept — a single RPC call is the only way to get
atomicity (Requirement 2 AC8, Requirement 1 AC5-7, Requirement 9 AC10-14).

## Architecture

```
Browser (public/index.html + app.js + app.css, no build step)
   │  fetch, credentials: same-origin, JSON
   ▼
api/index.php  →  src/bootstrap.php, src/app.php, src/db.php (new, PostgREST/RPC helper),
                  src/repo.php (new, data access), src/seed_data.php (new, seed lists)
tools/migrate.php (new, CLI)
   │  PostgREST REST + RPC calls, apikey: sb_secret_... (service_role)
   ▼
Supabase Postgres
   - plain tables: users, groups, items, settings, activity_log,
     migration_unmapped, meta, checklist_state (untouched), login_attempts (untouched)
   - plpgsql functions (SECURITY DEFINER, search_path pinned):
     fn_migrate_v1, fn_reorder, fn_soft_delete, fn_restore, fn_save_item,
     fn_save_settings, fn_create_user, fn_user_action, fn_change_password,
     fn_security_report
```

**Stack decision.** PHP 8.5 on Vercel (`vercel-php@0.9.0`) and PHP 8.6 locally
stay as-is; no Composer, no build step, matching Requirement 15. `public/index.html`
is split into `public/index.html` (markup), `public/app.js` (logic) and
`public/app.css` (styles) — the workflow permits this, and it keeps the ~23 KB
single file from growing past what one human can review while adding six new
screens (setup, user management, change password, conflict dialog, group/item
editors, login). No bundler is introduced; `<script src="app.js">` and
`<link rel="stylesheet" href="app.css">` are plain static files, served the
same way `index.html` is today.

**RPC vs. plain REST.** Single-row reads (`sync`, `me`) and single-field
writes with no cross-row invariant stay as plain PostgREST calls from PHP
(fewer moving parts, easier to unit-test the query-builder). Anything that
must either fully apply or fully fail across more than one row — migration,
reorder (shifts N siblings), delete/restore of a group (cascades to its
items), save (revision check + per-field merge + activity log in one place),
user actions (must recheck "last active Owner" atomically to avoid a
race between two concurrent demotions) — is a single RPC call.

**Privilege model.** `EXECUTE` on every function is revoked from
`PUBLIC`/`anon`/`authenticated` and granted only to `service_role`, matching
the existing table-grant pattern in `schema.sql`. Each function sets
`search_path = public, pg_temp` at creation time (`SET search_path`) so a
caller cannot shadow a table/function via a hostile schema — this is the
standard defense against search-path hijacking in `SECURITY DEFINER`
functions. `fn_security_report()` returns one row per table with its RLS
status and non-service_role grants, giving Requirement 16 AC8 and Requirement
14 AC1-2 a single query to assert against instead of hand-maintained lists.

## Components and Interfaces

### Database schema (`supabase/migrations/002_v2_phase1.sql`)

The file is idempotent: every `CREATE TABLE`/`CREATE FUNCTION`/`CREATE INDEX`
uses `IF NOT EXISTS` or `CREATE OR REPLACE`, every grant/revoke is reissued
unconditionally (grants are themselves idempotent), and the file never
contains `DROP TABLE` for `checklist_state` or `login_attempts`. `supabase/schema.sql`
is updated to be the full reference (existing two tables + all new ones), so a
fresh project can run `schema.sql` alone.

```sql
-- No extensions needed: gen_random_uuid() is core in Postgres 13+, and
-- case-insensitive usernames use a unique index on lower(username) instead of
-- citext (extensions live in the `extensions` schema on Supabase and would not
-- resolve under search_path = public, pg_temp).

-- global monotonic counter for Requirement 9 (Sync_Position)
create sequence if not exists public.sync_seq;
grant usage, select on sequence public.sync_seq to service_role;
revoke all on sequence public.sync_seq from anon, authenticated;
-- case-insensitive unique username (Requirement 5 AC12), created after the users table:
-- create unique index if not exists users_username_lower_uq on public.users (lower(username));

create table if not exists public.users (
  id            uuid primary key default gen_random_uuid(),
  username      text not null check (length(username) between 3 and 30),
  display_name  text not null check (length(display_name) between 1 and 50),
  role          text not null check (role in ('owner','member')),
  active        boolean not null default true,
  password_hash text not null,
  pw_changed_at timestamptz not null default now(),
  created_at    timestamptz not null default now()
);

create table if not exists public.groups (
  id          text primary key,            -- 'g_' + base62, assigned by API/RPC
  section     text not null,               -- 'dokumen_l' | 'dokumen_p' | 'barangan' | ...
  label       text not null check (length(label) between 1 and 120),
  position    integer not null,
  deleted_at  timestamptz,
  updated_by  uuid references public.users(id),
  updated_at  timestamptz not null default now(),
  sync_seq    bigint not null default nextval('public.sync_seq')
);

create table if not exists public.items (
  id          text primary key,            -- 'i_' + base62
  group_id    text references public.groups(id),
  section     text not null,               -- for ungrouped sections (pre-L, pre-P, WAJIB, VEND)
  kind        text not null,               -- 'checkbox' | 'vendor' | 'barang' | 'step'
  label       text not null check (length(label) between 1 and 120),
  optional    boolean not null default false,
  position    integer not null,
  data        jsonb not null default '{}'::jsonb,   -- {c,a,d,dt,p,...} field values
  field_rev   jsonb not null default '{}'::jsonb,    -- {field: {rev, by, at}}
  revision    integer not null default 0,
  deleted_at  timestamptz,
  updated_by  uuid references public.users(id),
  updated_at  timestamptz not null default now(),
  sync_seq    bigint not null default nextval('public.sync_seq')
);

create table if not exists public.settings (
  key        text primary key,             -- 'akad_date','recep_date','venue','theme','sd','st'
  value      jsonb not null,
  revision   integer not null default 0,
  updated_by uuid references public.users(id),
  updated_at timestamptz not null default now(),
  sync_seq   bigint not null default nextval('public.sync_seq')
);

create table if not exists public.activity_log (
  id        bigserial primary key,
  user_id   uuid references public.users(id),
  username  text not null,                 -- denormalised: survives user deletion
  action    text not null,                 -- 'add'|'rename'|'delete'|'restore'|'reorder'|'save'|'user_create'|...
  target_id text,
  label     text,
  details   jsonb not null default '{}'::jsonb,
  at        timestamptz not null default now()
);
create index if not exists activity_log_target_idx on public.activity_log(target_id, user_id, at desc);

create table if not exists public.migration_unmapped (
  key        text primary key,
  value      jsonb not null,
  reason     text not null,
  created_at timestamptz not null default now()
);

create table if not exists public.meta (
  key   text primary key,
  value jsonb not null
);
```

**Phase-2-ready without a second migration:**
- `items.data`/`field_rev` are `jsonb` — Payments, due-date overrides and
  Timeline fields add new keys, not new columns.
- A `payments` table and `attachments` table can be added later as pure
  additions (foreign key to `items.id`), because `items.id` is permanent from
  Phase 1 onward (Requirement 1 AC4).
- `activity_log.details jsonb` already has room for Payment amount /
  Attachment file name without an `ALTER TABLE`.
- `sync_seq` is a single global sequence already shared by `groups`, `items`
  and `settings`; Phase 2 tables reuse it by adding the same trigger, so sync
  continues to be one `sync_seq` cursor across all tables.
- `meta` holds one JSON blob per flag (`migrated_at`, `migration_confirmed`,
  `timeline_seeded`), so Phase 2's "seed timeline once" flag is a new `meta`
  row, not a new table.

A trigger assigns `sync_seq` on every insert/update so the API never computes
it in PHP (avoids races between concurrent writers):

```sql
create or replace function public.trg_sync_seq() returns trigger
language plpgsql as $$
begin
  new.sync_seq := nextval('public.sync_seq');
  new.updated_at := now();
  return new;
end $$;

-- CREATE TRIGGER has no IF NOT EXISTS: drop first so the file stays idempotent.
drop trigger if exists groups_sync_seq on public.groups;
create trigger groups_sync_seq before insert or update on public.groups
  for each row execute function public.trg_sync_seq();
drop trigger if exists items_sync_seq on public.items;
create trigger items_sync_seq before insert or update on public.items
  for each row execute function public.trg_sync_seq();
drop trigger if exists settings_sync_seq on public.settings;
create trigger settings_sync_seq before insert or update on public.settings
  for each row execute function public.trg_sync_seq();
```

RLS and grants follow the existing pattern for every new table:

```sql
alter table public.users enable row level security;
alter table public.groups enable row level security;
alter table public.items enable row level security;
alter table public.settings enable row level security;
alter table public.activity_log enable row level security;
alter table public.migration_unmapped enable row level security;
alter table public.meta enable row level security;

grant select, insert, update, delete on
  public.users, public.groups, public.items, public.settings,
  public.activity_log, public.migration_unmapped, public.meta
  to service_role;
revoke all on
  public.users, public.groups, public.items, public.settings,
  public.activity_log, public.migration_unmapped, public.meta
  from anon, authenticated;
```

### Item_ID generation

`id` is `'i_' || substr(replace(gen_random_uuid()::text, '-', ''), 1, 16)`
(hex only, no pgcrypto or extension schema needed), generated inside the RPC that creates the row, with a
retry-on-conflict loop (the primary key already enforces uniqueness, so a
collision — astronomically unlikely at 9 random bytes — simply retries).
IDs are never reused: delete is `deleted_at = now()`, never a row delete, so
the primary key permanently excludes that value (Requirement 1 AC1, AC4).

### RPC functions

All functions take a `p_user_id uuid` (the caller, resolved by PHP from the
verified cookie) so the function itself can write `updated_by` and the
activity log, and so `fn_user_action` can re-check the caller's role from the
database row, not from the cookie (Requirement 5 AC14).

```sql
-- supabase/migrations/002_v2_phase1.sql (excerpt)
create or replace function public.fn_save_item(
  p_user_id uuid, p_item_id text, p_base_revision int, p_fields jsonb
) returns jsonb
language plpgsql security definer
set search_path = public, pg_temp
as $$
declare
  v_row public.items%rowtype;
  v_applied jsonb := '{}'::jsonb;
  v_rejected jsonb := '{}'::jsonb;
  v_key text; v_val jsonb; v_field_rev jsonb; v_changed boolean := false;
begin
  select * into v_row from public.items where id = p_item_id and deleted_at is null for update;
  if not found then
    raise exception 'item_not_found' using errcode = 'P0002';
  end if;

  for v_key, v_val in select * from jsonb_each(p_fields) loop
    v_field_rev := v_row.field_rev -> v_key;
    if p_base_revision >= coalesce((v_field_rev->>'rev')::int, 0)
       or v_row.data -> v_key = v_val then
      v_applied := v_applied || jsonb_build_object(v_key, v_val);
    else
      v_rejected := v_rejected || jsonb_build_object(v_key, jsonb_build_object(
        'value', v_row.data -> v_key,
        'revision', (v_field_rev->>'rev')::int,
        'by', v_field_rev->>'by_name'
      ));
    end if;
  end loop;

  if v_applied <> '{}'::jsonb then
    v_changed := true;
    update public.items set
      data = data || v_applied,
      field_rev = field_rev || (
        select jsonb_object_agg(k, jsonb_build_object(
          'rev', v_row.revision + 1, 'by', p_user_id,
          'by_name', (select display_name from public.users where id = p_user_id)))
        from jsonb_object_keys(v_applied) k
      ),
      revision = v_row.revision + 1,
      updated_by = p_user_id
    where id = p_item_id;

    -- 5-minute coalescing per Requirement 8 AC6
    update public.activity_log set at = now(), details = v_applied
      where target_id = p_item_id and user_id = p_user_id and action = 'save'
        and at > now() - interval '5 minutes';
    -- (do not use RETURNING ... INTO v_changed here: it would null v_changed
    -- when no row matches; rely on FOUND instead)
    if not found then
      insert into public.activity_log(user_id, username, action, target_id, label, details)
      select p_user_id, u.username, 'save', p_item_id, v_row.label, v_applied
      from public.users u where u.id = p_user_id;
    end if;
  end if;

  if v_rejected <> '{}'::jsonb then
    perform set_config('response.status', '409', true);
  end if;

  return jsonb_build_object(
    'applied', v_applied, 'rejected', v_rejected,
    'revision', case when v_changed then v_row.revision + 1 else v_row.revision end
  );
end $$;

revoke all on function public.fn_save_item from public, anon, authenticated;
grant execute on function public.fn_save_item to service_role;
```

(`fn_migrate_v1`, `fn_reorder`, `fn_soft_delete`, `fn_restore`,
`fn_create_user`, `fn_user_action`, `fn_change_password`,
`fn_security_report` follow the same shape: `security definer`, pinned
`search_path`, single statement block that either fully commits or raises —
PostgREST wraps every RPC call in its own transaction, so a `raise exception`
rolls the whole function back automatically, which is what gives Requirement
2 AC8 and Requirement 5 AC10 their atomicity without PHP ever opening a
transaction.)

PostgREST maps `raise exception ... using errcode = 'P0002'` to a JSON
error body; PHP inspects the HTTP status PostgREST returns (404 for
`P0002`-style "not found", 409 for a `check_violation` on last-Owner, etc.)
and re-emits the App's own JSON error shape, never forwarding PostgREST's
raw body (keeps error wording in Malay/consistent and avoids leaking schema
details).

### Migration seed data: SQL vs. PHP-supplied JSON

**Decision: the v1 seed lists (`DOCL`, `DOCP`, `STEPS`, `WAJIB`, `VEND`,
`BARANG`) are passed from PHP as a JSON argument to `fn_migrate_v1`, not
hard-coded in SQL.**

Rationale: the seed lists already live in `public/index.html` as the single
source of truth for labels (Malay text, special characters, the `*` "Jika
berkenaan" marker). Duplicating them into SQL means two places can drift
whenever a label is tweaked. Instead, a small PHP script
(`src/seed_data.php`, required by both the Owner-only API action and the
local CLI) holds the same arrays extracted from `index.html` and serializes
them once to JSON; the RPC only knows how to *place* a given seed list into
`groups`/`items` and *map* legacy keys, not what the current wedding checklist
labels are. This also makes the test suite's `zz`-prefixed migration tests
possible: tests pass a small synthetic seed (`zz` labels) and a synthetic
`checklist_state` snapshot to the same RPC, instead of needing to touch the
real lists or real rows (Requirement 16 AC9-10).

```sql
create or replace function public.fn_migrate_v1(
  p_user_id uuid, p_seed jsonb, p_legacy jsonb, p_dry_run boolean default false
) returns jsonb
language plpgsql security definer set search_path = public, pg_temp as $$
declare
  v_already jsonb;
  v_groups_created int := 0; v_items_created int := 0;
  v_mapped int := 0; v_unmapped int := 0;
  v_group jsonb; v_item jsonb; v_legacy_key text; v_legacy_val jsonb;
  v_group_id text; v_item_id text; v_idx int;
begin
  select value into v_already from public.meta where key = 'migrated_at';
  if v_already is not null and not p_dry_run then
    return jsonb_build_object('groups_created', 0, 'items_created', 0,
      'mapped', 0, 'unmapped', 0, 'already_migrated', true);
  end if;

  -- 1) seed groups + items from p_seed (array of {section,label,kind,items:[{label,optional}]})
  for v_group in select * from jsonb_array_elements(p_seed) loop
    v_group_id := 'g_' || substr(replace(gen_random_uuid()::text, '-', ''), 1, 16);
    insert into public.groups(id, section, label, position, updated_by)
    values (v_group_id, v_group->>'section', v_group->>'label',
            (v_group->>'position')::int, p_user_id);
    v_groups_created := v_groups_created + 1;
    v_idx := 0;
    for v_item in select * from jsonb_array_elements(v_group->'items') loop
      v_item_id := 'i_' || substr(replace(gen_random_uuid()::text, '-', ''), 1, 16);
      insert into public.items(id, group_id, section, kind, label, optional, position, updated_by)
      values (v_item_id, v_group_id, v_group->>'section', v_group->>'kind',
              v_item->>'label', coalesce((v_item->>'optional')::boolean, false),
              v_idx, p_user_id);
      v_items_created := v_items_created + 1;
      -- map legacy keys addressed to this (section, index)
      for v_legacy_key, v_legacy_val in select * from jsonb_each(p_legacy) loop
        if legacy_key_matches(v_legacy_key, v_group->>'section', v_idx) then
          update public.items set data = data || jsonb_build_object(
            legacy_field_name(v_legacy_key), v_legacy_val)
          where id = v_item_id;
          v_mapped := v_mapped + 1;
        end if;
      end loop;
      v_idx := v_idx + 1;
    end loop;
  end loop;

  -- 2) anything in p_legacy that didn't match any (section, index) goes to migration_unmapped
  for v_legacy_key, v_legacy_val in select * from jsonb_each(p_legacy) loop
    if not exists (select 1 from public.migration_unmapped where key = v_legacy_key)
       and not legacy_key_was_mapped(v_legacy_key, p_seed) then
      insert into public.migration_unmapped(key, value, reason)
      values (v_legacy_key, v_legacy_val, 'no matching seeded item');
      v_unmapped := v_unmapped + 1;
    end if;
  end loop;

  if p_dry_run then
    raise exception using errcode = '40000'; -- force rollback, caller inspects counts via RETURN not reached
  end if;

  insert into public.meta(key, value) values ('migrated_at', to_jsonb(now()))
    on conflict (key) do nothing;

  return jsonb_build_object('groups_created', v_groups_created,
    'items_created', v_items_created, 'mapped', v_mapped, 'unmapped', v_unmapped);
end $$;
```

`legacy_key_matches`/`legacy_field_name`/`legacy_key_was_mapped` are small
helper functions encoding the v1 key grammar from Requirement 2 AC2
(`pre-L-i`, `dl-i`, `w{i}-c/-a/-d`, `b{g}-{i}-p`, ...). `checklist_state` is
never written to or deleted from by this function — it only *reads* `p_legacy`,
which PHP builds from `checklist_state` (production run) or from a test
fixture (test run), so Requirement 2 AC7 and Requirement 16 AC10 hold by
construction: the RPC has no code path that touches `checklist_state`.

Idempotence (AC4) is enforced by the `meta.migrated_at` guard: a second real
run returns `already_migrated: true` with all-zero counts without inserting
anything. The dry-run failure path (used by the "failure part-way" test, AC8)
raises inside the same function body, so PostgREST's per-call transaction
rolls back every insert made in that call — the test then asserts row counts
are back to the pre-call snapshot.

Trigger: an Owner-only API action `migrate` (production, confirmed by a
human in the UI) and a local CLI script `tools/migrate.php` (dev environment
only, checked via `php_sapi_name() === 'cli'`) both call this same RPC.
`migrate_confirm` is a second, separate Owner-only action that sets
`meta.migration_confirmed` — only after that flag is set does a future
schema change get permission to archive `checklist_state`. Phase 1 never
deletes it regardless.

### `fn_security_report()`

```sql
create or replace function public.fn_security_report() returns table(
  table_name text, rls_enabled boolean, non_service_grants text[]
) language sql security definer set search_path = public, pg_temp as $$
  select c.relname, c.relrowsecurity,
         coalesce(array_agg(distinct g.grantee::text) filter (
           where g.grantee not in ('service_role','postgres') and g.grantee is not null
         ), '{}')
  from pg_class c
  join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
  left join information_schema.role_table_grants g on g.table_name = c.relname
  where c.relkind = 'r'
  group by c.relname, c.relrowsecurity;
$$;
revoke all on function public.fn_security_report from public, anon, authenticated;
grant execute on function public.fn_security_report to service_role;
```

The preservation test (Requirement 16 AC8) calls this once through
`/rest/v1/rpc/fn_security_report` and asserts every row has `rls_enabled =
true` and `non_service_grants = '{}'`.

## API (all actions reachable at `/api.php`, JSON in/out unless noted)

| Action | Method | Auth | Request | Response | Status |
|---|---|---|---|---|---|
| `login` | POST | none | `{username,password}` | `{ok:true}` or `{ok:false}` | 200 / 401 / 429 / 503 |
| `logout` | POST | cookie | `{}` | `{ok:true}` | 200 |
| `me` | GET | cookie | — | `{ok:true,user:{username,display_name,role}}` | 200 / 401 |
| `bootstrap` | POST | legacy pw, users empty | `{password, owners:[{username,display_name,password}×2]}` | `{ok:true}` | 200 / 401 / 409 |
| `state` | GET | cookie | — | `{ok:true, groups:[...], items:[...], settings:{...}, sync_position}` | 200 / 401 |
| `sync` | GET | cookie | `?since=<seq>&limit=500` | `{ok:true, groups:[...], items:[...], settings:[...], deletions:[...], position, more:bool}` | 200 / 401 |
| `item.add` | POST | cookie | `{section, group_id?, label, optional?}` | `{ok:true, item:{id,label,position,...}}` | 200 / 400 / 401 / 403 |
| `item.rename` | POST | cookie | `{id, label}` | `{ok:true}` | 200 / 400 / 404 |
| `item.delete` | POST | cookie | `{id}` | `{ok:true}` | 200 / 404 |
| `item.restore` | POST | cookie | `{id}` | `{ok:true, item:{...}}` | 200 / 404 |
| `item.reorder` | POST | cookie | `{id, direction: up\|down}` | `{ok:true, positions:[{id,position}...]}` | 200 / 404 |
| `item.save` | POST | cookie | `{id, revision, fields:{...}}` | `{ok:true, applied, revision}` or 409 body | 200 / 400 / 404 / 409 |
| `group.add` | POST | cookie | `{section, label}` | `{ok:true, group:{id,label,position}}` | 200 / 400 |
| `group.rename` | POST | cookie | `{id, label}` | `{ok:true}` | 200 / 400 / 404 |
| `group.delete` | POST | cookie | `{id}` | `{ok:true, item_count}` | 200 / 404 |
| `group.restore` | POST | cookie | `{id}` | `{ok:true}` | 200 / 404 |
| `group.reorder` | POST | cookie | `{id, direction}` | `{ok:true, positions}` | 200 / 404 |
| `settings.save` | POST | cookie | `{values:{akad_date,recep_date,venue,theme,sd,st}}` | `{ok:true, values}` | 200 / 400 |
| `users.list` | GET | cookie+Owner | — | `{ok:true, users:[{username,display_name,role,active}]}` | 200 / 403 |
| `users.create` | POST | cookie+Owner | `{username,display_name,role,password}` | `{ok:true, user:{username,display_name,role}}` | 200 / 400 / 409 |
| `users.reset_password` | POST | cookie+Owner | `{username,password}` | `{ok:true}` | 200 / 400 / 404 |
| `users.deactivate` | POST | cookie+Owner | `{username}` | `{ok:true}` | 200 / 404 / 409 |
| `users.delete` | POST | cookie+Owner | `{username}` | `{ok:true}` | 200 / 404 / 409 |
| `password.change` | POST | cookie | `{current,new}` | `{ok:true}` (reissues cookie) | 200 / 400 / 403 |
| `migrate` | POST | cookie+Owner, or local CLI | `{confirm:false}` | `{ok:true, groups_created, items_created, mapped, unmapped:[...]}` | 200 / 403 |
| `migrate.confirm` | POST | cookie+Owner | `{}` | `{ok:true}` | 200 / 403 / 409 |

All responses carry `Content-Type: application/json; charset=utf-8`,
`X-Content-Type-Options: nosniff`, `Cache-Control: no-store` (Requirement 14
AC9), including error responses, because `out()` sets these headers once in
`handle_request()` before dispatch, matching the existing v1 pattern.

### Auth flow

```
cookie value: base64url(payload) "." base64url(HMAC-SHA256(payload))
payload = {uid, role, iat, exp, pwc}   // pwc = pw_changed_at unix time at issue
```

On every request: verify HMAC with `APP_SESSION_SECRET` → decode payload →
check `exp` → **look up `uid` in `users`** (not trust the cookie's `role`) →
reject 401 if missing/inactive → reject 401 if `pwc` in the cookie is older
than the DB's `pw_changed_at`, **except** immediately after the user's own
`password.change` call, which reissues a cookie with the new `pwc` in the
same response (Requirement 5 AC16). Role checks for Owner-only actions read
the freshly-loaded DB row, never the cookie payload (AC14).

Unknown username at `login`: run `password_verify($password, $DUMMY_HASH)`
against a fixed dummy bcrypt hash before returning the same 401 body as a
wrong password for a known user, so both paths do one `password_verify` call
and the same `usleep(500_000)` delay — equalizing timing within the 100 ms
budget of Requirement 5 AC15 (reusing the existing lockout/timing structure
from v1's single-password check).

First-run bootstrap: while `select count(*) from users` is 0, `action=bootstrap`
accepts `APP_PASSWORD_HASH` to create exactly the two Owner accounts in one
request; once any user row exists, `bootstrap` and the legacy password are
rejected for every other action with 401 (Requirement 5 AC17).

Origin check: for every state-changing action (`POST` other than `login`),
if the `Origin` header is present and its scheme+host+port differs from the
request's own, respond 403 before touching the database (Requirement 14
AC10).

### Sync protocol

`GET /api.php?action=sync&since=<seq>&limit=500` issues one PostgREST query
per table filtered on `sync_seq > since`, ordered by `sync_seq`, capped at
`limit`; PHP merges and re-sorts the three result sets by `sync_seq`, takes
the first `limit` rows, and returns `more: true` with the 500th row's
`sync_seq` as `position` if any table had more rows available
(`?select=...&sync_seq=gt.<since>&order=sync_seq.asc&limit=501` — fetching
one extra row is the cheap way to know "more" without a separate `count`
query). Rows with `deleted_at` are included in the same payload as
`deletions: [{id, type}]` so the front end can remove them in one pass.

### Polling cost estimate (Vercel Hobby plan)

Each visible tab issues one `sync` request every 10 s → 6 req/min/tab. For
2–4 concurrent users each with one visible tab, 8 hours/day of active
viewing:

- 4 users × 6 req/min × 60 min × 8 h = **11,520 invocations/day** from sync
  alone, plus autosave/login/state traffic (a few hundred more per day at
  this usage level).
- Vercel Hobby allows 100,000 invocations/day (and ~1M/month on the
  underlying Fluid Compute default) as of the current Hobby plan limits —
  11.5k/day leaves comfortable headroom even if usage doubles.
  [Vercel Limits](https://vercel.com/docs/limits) — content rephrased for compliance with licensing restrictions.

This is well inside the free tier; no change to the polling interval is
needed for 2–4 users.

## Front end (`public/app.js`)

- **Store**: `ITEMS = {}` keyed by `item.id`, `GROUPS = {}` keyed by
  `group.id`, `SETTINGS = {}` by key, `SYNC_POS` cursor. Render functions read
  only from this store, never from array position, so adds/deletes/reorders
  can never misattribute data (Requirement 1 AC2).
- **Per-section render** with an **"Edit" toggle** per section: default view
  shows checkboxes/fields only; toggling "Edit" reveals rename/delete/add/▲▼
  controls inline, keeping the default read view uncluttered on a 320px
  screen.
- **Undo toast**: `item.delete` response is applied optimistically (item
  hidden, kept in a `pendingUndo` map); a 10 s `setTimeout` finalizes the
  removal from the store; the toast's "Buat asal" button calls `item.restore`
  and cancels the timeout.
- **Confirm dialogs**: a single reusable `confirm(message)` promise-based
  modal, used for item delete (if it has data) and group delete (shows item
  count from `group.delete`'s dry count or a pre-computed local count).
- **Conflict dialog**: on a 409 from `item.save`, for each rejected field show
  "`<name>` tukar kepada `<value>` oleh `<by>`" with two buttons, "Guna nilai
  dia" (adopt stored value, field marked synced) and "Guna nilai saya" (resend
  with the new `revision` from the 409 body).
- **Login page**: moved into `#login` in `index.html`, styled with the
  existing CSS variables/fonts (no new design tokens), 7 `<i>` petal elements
  reusing `.petals`/`@keyframes fall`, `✿ ❀ ✿` ornament, and the existing
  `@media (prefers-reduced-motion: reduce){.petals{display:none}}` rule
  (already present) extended to also apply on `#login`.
  Username field: `autocomplete="username"`; password field:
  `autocomplete="current-password"`, plus a show/hide toggle button with
  `aria-pressed` reflecting state.
- **First-run setup screen**: shown instead of the login form when `me`/`state`
  signal "no users yet" (a flag the API includes on an unauthenticated
  request only in that state); collects the legacy password once plus the two
  Owner accounts, calls `bootstrap`.
- **"Pengguna" screen** (Owners only): list from `users.list`, forms for
  `users.create`/`reset_password`/`deactivate`/`delete`; nav entry rendered
  only when `me.role === 'owner'`.
- **Change-password screen**: available to every role, calls `password.change`.
- **Offline pending queue**: `localStorage` key `wc2_queue_<uid>`, an ordered
  array of `{id, field, value, baseRevision, ts}`; flushed in order on
  reconnect/`online` event or a 15 s timer, matching Requirement 10 AC8. On
  login, if the previous session's `uid` differs, that previous key (data +
  queue) is removed before writing the new one (Requirement 10 AC9).
- **Attribution line**: `dikemas kini oleh <nama>, <masa>` rendered under each
  item from `item.updated_by_name`/`item.updated_at`, formatted in
  `Asia/Kuala_Lumpur` as `DD/MM/YYYY HH:mm` by a small pure `formatMY(iso)`
  helper (testable without a DOM).
- Panduan SPPIM stays static (no API calls), unchanged from v1.
- All user-supplied text (labels, display names, notes) is rendered through
  the existing `esc()` helper or `textContent`, never `innerHTML` with raw
  interpolation — the one existing exception, interpolated labels inside
  template strings, continues to route every value through `esc()` first,
  as today.

## Error Handling

- **Validation (400)**: every `item.*`/`group.*`/`settings.save`/`users.*`
  action validates length/charset/date-format server-side before touching the
  database (label 1-120 trimmed, username 3-30 `[A-Za-z0-9._-]`, password
  8-128, venue/theme ≤200, dates real calendar dates); on failure, nothing is
  written (checked by the same "validate fully, then one RPC/REST call"
  structure used by v1's `save` action).
- **Not found (404)**: unknown `id`/`username` in any action; message names
  the kind ("Item tidak dijumpai").
- **Unauthorized (401)**: missing/invalid/expired/stale-`pwc` cookie, or
  deactivated/deleted user.
- **Forbidden (403)**: Member calling an Owner-only action; Origin mismatch
  on a state-changing request; legacy password used for anything but
  bootstrap.
- **Conflict (409)**: `item.save` with rejected fields (body includes
  `applied`, `revision`, `rejected`); `users.*` action that would leave zero
  active Owners; `migrate` run twice without confirm is not an error (returns
  `already_migrated: true`, 200).
- **Payload too large (413)**: enforced the same way v1 would need to — PHP
  checks `Content-Length`/stream size before `json_decode`, rejecting over
  4.5 MB (Requirement 15 AC9).
- **Unsupported media type (415)**: non-`application/json` POST body,
  unchanged from v1.
- **Service unavailable (503)**: PostgREST/network failure on `login`'s
  lockout read/write (fail closed, unchanged from v1); other actions surface
  a `502 Database error` like v1's existing catch-all, preserving that
  behavior for non-auth actions.
- All five-hundred-level and four-hundred-level branches run inside the same
  `try/catch` that logs via `error_log()` and never echoes exception detail
  or stack traces to the client (unchanged from v1 `app.php`).

## Data Models

```php
// Item (API response shape)
['id' => 'i_ab12cd34ef', 'group_id' => 'g_xy9', 'section' => 'barangan',
 'kind' => 'barang', 'label' => 'Gelang Emas', 'optional' => false,
 'position' => 2, 'data' => ['p' => 450.0, 'dt' => '2027-03-01'],
 'revision' => 3, 'updated_by_name' => 'Husna', 'updated_at' => '2027-01-02T03:04:05Z',
 'deleted_at' => null]

// Conflict (409) body
['ok' => false, 'applied' => ['a' => 500.0], 'revision' => 4,
 'rejected' => ['d' => ['value' => 100.0, 'revision' => 3, 'by' => 'Firdaus']]]
```

## Mermaid Sequence Diagrams

### Login

```mermaid
sequenceDiagram
    participant FE as Frontend
    participant API as api/index.php
    participant DB as Supabase (PostgREST)
    FE->>API: POST action=login {username,password}
    API->>DB: GET login_attempts?ip_hash=eq...
    DB-->>API: {fails, lock_until}
    alt locked
        API-->>FE: 429 Retry-After
    else not locked
        API->>DB: GET users?username=eq.<u>&select=*
        DB-->>API: user row or empty
        API->>API: password_verify (real hash or dummy hash)
        alt success
            API->>DB: DELETE login_attempts row
            API-->>FE: 200 Set-Cookie wc_auth
        else failure
            API->>DB: UPSERT login_attempts fails+1
            API->>API: usleep(500ms)
            API-->>FE: 401 (same body as unknown user)
        end
    end
```

### Save with conflict

```mermaid
sequenceDiagram
    participant FE as Frontend
    participant API as api/index.php
    participant RPC as fn_save_item (Postgres)
    FE->>API: POST action=item.save {id, revision=3, fields:{a:500,d:100}}
    API->>RPC: rpc/fn_save_item(item_id, 3, {a:500,d:100})
    RPC->>RPC: compare field_rev per field vs revision 3
    RPC-->>API: {applied:{a:500}, rejected:{d:{value:100,revision:4,by:"Firdaus"}}, revision:4}
    API-->>FE: 409 {applied, revision:4, rejected}
    FE->>FE: show conflict dialog for field "d"
    FE->>API: POST action=item.save {id, revision=4, fields:{d:120}}
    API->>RPC: rpc/fn_save_item(item_id, 4, {d:120})
    RPC-->>API: {applied:{d:120}, rejected:{}, revision:5}
    API-->>FE: 200 {applied, revision:5}
```

### Sync

```mermaid
sequenceDiagram
    participant FE as Frontend
    participant API as api/index.php
    participant DB as Supabase (PostgREST)
    loop every 10s while visible
        FE->>API: GET action=sync&since=<pos>&limit=500
        API->>DB: GET items,groups,settings where sync_seq>since order asc limit 501
        DB-->>API: rows (≤501)
        API->>API: merge, sort, slice 500, detect "more"
        API-->>FE: {groups,items,settings,deletions,position,more}
        FE->>FE: apply to store, skip fields with local pending edits
        alt more == true
            FE->>API: immediate next sync at returned position
        end
    end
```

### Migration

```mermaid
sequenceDiagram
    participant Owner as Owner (UI) / CLI
    participant API as api/index.php
    participant RPC as fn_migrate_v1 (Postgres)
    participant CS as checklist_state (read-only)
    Owner->>API: POST action=migrate
    API->>API: check role==owner or CLI context
    API->>CS: GET checklist_state (read only, production run)
    CS-->>API: legacy rows
    API->>RPC: rpc/fn_migrate_v1(seed, legacy)
    RPC->>RPC: insert groups+items, map legacy keys, record unmapped
    RPC->>RPC: on failure: raise exception (whole call rolled back by PostgREST)
    RPC-->>API: {groups_created, items_created, mapped, unmapped}
    API-->>Owner: 200 summary (checklist_state left untouched)
    Owner->>API: POST action=migrate.confirm
    API->>RPC: rpc fn sets meta.migration_confirmed
    RPC-->>API: ok
    API-->>Owner: 200
```

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system-essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Item_ID uniqueness and permanence

For any sequence of 0 to 100 add, delete and reorder operations, every
Item_ID and Group_ID assigned during the sequence is distinct from every
other Item_ID and Group_ID ever assigned in that sequence, including ones
belonging to deleted Items and Groups, and no later operation is ever
assigned an Item_ID or Group_ID equal to a retired one.

**Validates: Requirements 1.1, 1.4**

### Property 2: Item_Data survives structural change

For any sequence of 0 to 100 add, delete and reorder operations applied to a
checklist, the Item_Data read by Item_ID for each surviving Item after the
sequence equals the Item_Data last saved for that Item_ID, independent of
the Item's position or the number of Items in its Group.

**Validates: Requirements 1.2, 1.3, 1.5, 1.6, 1.8**

### Property 3: Reorder touches only positions

For any Group or Section containing N items and any reorder operation (move
up or down) on one of them, the resulting item set differs from the
pre-reorder set only in the `position` field of the moved item and the
sibling whose position it swapped with; every other field (`id`, `data`,
`label`, `optional`, `revision`) of every item in the group is unchanged.

**Validates: Requirements 1.5, 1.6, 3.12**

### Property 4: Unknown Item_ID is rejected without side effects

For any rename, move, reorder, delete or restore request naming an Item_ID
or Group_ID that does not exist among current rows, the API returns an
error identifying the ID as not found, and the full snapshot of all Items,
Groups and Item_Data after the request equals the snapshot before it.

**Validates: Requirements 1.7**

### Property 5: Legacy key round-trip

For any synthetic (`zz`-prefixed) legacy key set matching the v1 key grammar
and any seed list, running the migration and then reading each mapped
Legacy_Key's value through its resulting Item_ID and field name yields a
value equal to the value stored under that Legacy_Key before migration.

**Validates: Requirements 2.2, 2.9**

### Property 6: Migration is idempotent

For any synthetic seed and legacy key set, running the migration a second
time after a first successful run creates 0 Groups, 0 Items and 0 Item_Data
changes, and reports 0 Legacy_Key values migrated.

**Validates: Requirements 2.4**

### Property 7: Unmappable legacy keys are preserved and reported

For any legacy key that matches no known key pattern or whose index exceeds
the seeded list's last position, the migration copies that key's original
row unchanged into the unmapped table, lists it in the migration output,
and continues migrating every other key in the same run.

**Validates: Requirements 2.5, 2.6**

### Property 8: Migration failure is all-or-nothing

For any seed and legacy key set that causes the migration to fail part-way
through, the row counts and contents of every table the migration could
have touched (`groups`, `items`, `migration_unmapped`, `meta`) equal their
state immediately before the run, and the response identifies that the
migration failed.

**Validates: Requirements 2.8**

### Property 9: Added items are appended with a trimmed label

For any non-empty label string (with arbitrary leading/trailing whitespace)
of 1 to 120 trimmed characters and any existing Group or Section, adding an
Item with that label creates an Item whose label equals the input with
leading and trailing whitespace removed, whose position is one greater than
the previous maximum position in that Group or Section, and whose Item_ID
is returned in the response.

**Validates: Requirements 3.3**

### Property 10: Rename preserves Item_Data

For any Item with arbitrary Item_Data and any valid new label, renaming the
Item changes only its `label` field; every key and value in `data` and the
Item_ID are unchanged after the rename.

**Validates: Requirements 3.4**

### Property 11: Soft delete excludes from totals, restore brings it back unchanged

For any Item with arbitrary Item_Data, deleting it removes it from the
non-deleted list and from progress/budget/Baki totals computed over
non-deleted Items, while its stored Item_Data is unchanged; restoring it
within the undo window returns it to its previous position with its
Item_Data and Item_ID unchanged, and totals recomputed over non-deleted
Items equal the totals from before the delete.

**Validates: Requirements 3.7, 3.8, 3.10**

### Property 12: Label validation rejects invalid labels without side effects

For any string that is empty after trimming or longer than 120 characters
after trimming, submitting it as a label for add or rename returns an error
naming the label rule violated, and the target Item or Group (for rename)
or the Group/Section's item list (for add) is unchanged after the request.

**Validates: Requirements 3.9**

### Property 13: Baki formula (Phase 1)

For any non-negative Jumlah and Deposit values, Baki computed for a WAJIB
or Vendor Item equals max(0, Jumlah − Deposit).

**Validates: Requirements 3.14**

### Property 14: Countdown and SPPIM tip are pure functions of Akad_Date

For any valid Akad_Date and any "today" date in Asia/Kuala_Lumpur, the
countdown shown equals the whole number of days between today and
Akad_Date, and the SPPIM submission tip date equals Akad_Date minus 90
days, recomputed consistently whenever Akad_Date changes.

**Validates: Requirements 4.2, 4.3**

### Property 15: Invalid event-field submissions change nothing

For any string that is not a real calendar date in YYYY-MM-DD format
submitted as Akad_Date or reception date, or any venue/theme string longer
than 200 characters, the API returns an error naming the invalid field and
every previously saved event field value is unchanged after the request.

**Validates: Requirements 4.4, 4.5**

### Property 16: Event info round-trip

For any valid Akad_Date, reception date, venue (≤200 chars) and theme
(≤200 chars), saving them and then loading the App returns exactly the
values that were saved.

**Validates: Requirements 4.6, 4.7**

### Property 17: Password hashes never leak, and never validate as plaintext

For any created User and any API response that includes that User (creation,
list, login), the response body never contains the plaintext password or
the password hash string, and the stored hash, when checked with
`password_verify`, matches only the originally submitted password.

**Validates: Requirements 5.1**

### Property 18: User creation returns safe fields only

For any valid username (3-30 chars, allowed charset), display name (1-50
chars), role and password, creating the User returns success with exactly
the username, display name and role, and a subsequent lookup of that User
shows the same username, display name and role.

**Validates: Requirements 5.4**

### Property 19: Password reset invalidates existing sessions

For any active User with a valid, unexpired session cookie, resetting that
User's password causes every subsequent request made with the
previously-issued cookie to be rejected with 401, while a request using a
cookie newly issued after the reset (with the matching credentials) is
accepted.

**Validates: Requirements 5.5, 5.16**

### Property 20: Deactivation and deletion reject the user's cookie

For any active User holding an unexpired session cookie, deactivating or
deleting that User causes every subsequent request made with that cookie,
regardless of its remaining validity period, to be rejected with 401.

**Validates: Requirements 5.6**

### Property 21: Own password change requires the correct current password

For any User and any pair (correct current password, new password of 8-128
chars), the change succeeds, replaces the hash, and issues a cookie valid
for the requesting User; for any pair (incorrect current password, any new
password), the change is rejected with 403 and the stored hash is
unchanged.

**Validates: Requirements 5.7, 5.8**

### Property 22: Member is forbidden from every user-management action

For any User-management action (create, reset password, deactivate, delete,
list) and any Member-role session, the request is rejected with 403 and no
User row is changed.

**Validates: Requirements 5.9**

### Property 23: At least one active Owner is always preserved

For any sequence of deactivate, delete and role-change actions applied to a
set of Users that starts with at least one active Owner, every action that
would result in zero active Owners is rejected with 409 and leaves the User
set unchanged, so the set always retains at least one active Owner.

**Validates: Requirements 5.10**

### Property 24: Username and password format validation

For any password shorter than 8 or longer than 128 characters, or any
username that is not 3-30 characters drawn from letters, digits, dot, dash
and underscore, the relevant User action is rejected with 400 and no User
row is changed.

**Validates: Requirements 5.11**

### Property 25: Usernames are unique case-insensitively

For any existing username and any new username that is case-insensitively
equal to it, creating a User with the new username is rejected with 409 and
no User row is changed.

**Validates: Requirements 5.12**

### Property 26: Cookie sign/verify round-trip and tamper rejection

For any secret, password hash and issue time, a cookie signed by the API
and verified immediately afterward is accepted; for any single-bit mutation
of the signed cookie's payload or signature, verification rejects it; a
cookie is accepted only while the current time is before its `exp`.

**Validates: Requirements 5.13**

### Property 27: Login response is indistinguishable for unknown user vs wrong password

For any username that does not exist and any password, and for any username
that exists with a different password, the login response has the same
HTTP status and the same JSON body shape in both cases, and the average
response time difference between the two cases over 50 attempts each stays
under 100 ms.

**Validates: Requirements 5.15**

### Property 28: Client IP selection is a pure function of headers

For any set of request headers, the computed client IP equals the first
entry of `X-Forwarded-For` when running on Vercel, and equals `REMOTE_ADDR`
otherwise.

**Validates: Requirements 6.5**

### Property 29: Reducer applies in-place changes without disturbing local edits

For any local store state with a field marked as having an unsaved local
edit, applying a batch of remote changes from a Sync_Poll updates every
field not marked as locally dirty to the remote value, leaves every locally
dirty field's value unchanged, and records the remote Revision for the
affected Items.

**Validates: Requirements 9.4, 9.8**

### Property 30: Sync returns exactly the changes after the given position

For any sequence of writes to Items, Groups and settings and any supplied
Sync_Position, the set of rows returned by a Sync_Poll equals the set of
rows whose `sync_seq` is strictly greater than the supplied position, up to
the page limit, and the returned position equals the `sync_seq` of the last
row returned (or the supplied position unchanged if no rows qualify).

**Validates: Requirements 9.5, 9.6, 9.7**

### Property 31: Revision-based save semantics match the conflict model

For any Item with a field history of saves at increasing revisions, and any
submitted (base revision, field, value): if the base revision is greater
than or equal to the field's last-change revision, the field is applied and
the Item's revision increases by 1; if the base revision is older and the
field's stored value was changed at a revision newer than the base, the
field is rejected with the current value, its last-change revision and the
name of the user who changed it, and the field is not applied; otherwise
(older base, field unchanged since) the field is merged and applied. When
every submitted field in a request is rejected, no stored data changes.

**Validates: Requirements 9.10, 9.11, 9.12, 9.13, 9.14**

### Property 32: Deletions propagate through sync as tombstones

For any Item or Group deleted after a given Sync_Position, a Sync_Poll from
that position includes a deletion entry for it, and applying that entry to
a local store removes the Item or Group from the display and from totals
computed over non-deleted rows.

**Validates: Requirements 9.20**

### Property 33: Offline queue preserves order and per-field base revision

For any sequence of field edits recorded while offline, flushing the queue
after reconnect sends them to the API in the same order they were recorded,
each carrying the Revision that was current for its Item at the time the
edit was queued.

**Validates: Requirements 10.8**

### Property 34: Per-user storage isolation

For any two distinct user identifiers, the localStorage key used for one
user's data and pending queue never equals the key used for the other's,
and logging in as a different user removes the previous user's stored data
and queue before any new data is written.

**Validates: Requirements 10.9**

### Property 35: A 400 response drops only the offending queued change

For any queued change that the API rejects with 400, the queue after
processing no longer contains that change, every other queued change is
still present in its original order, and the remaining changes continue to
be sent.

**Validates: Requirements 10.10**

### Property 36: Every data-changing action writes exactly one attributable log entry

For any create, rename, delete, restore or reorder of an Item, Group or
event setting by a User, exactly one Activity_Log entry is written
containing that User's username, the action, the target's ID (or setting
name) and label, and a UTC timestamp, and the Item's stored last-updated-by
name and time are replaced with that User's and that time.

**Validates: Requirements 8.1, 8.3**

### Property 37: Activity log entries never contain secrets

For any User-management action (create, deactivate, delete, reset
password), the written Activity_Log entry contains the acting Owner's
username, the action, the affected username and a timestamp, and never
contains a password or password hash value.

**Validates: Requirements 8.2**

### Property 38: One log entry per changed item, none for unchanged ones

For any save request touching N Items (1 ≤ N ≤ 100) where M of them have at
least one field actually change, exactly M Activity_Log entries are
written, one per changed Item, and none for the N − M Items whose
Item_Data did not change.

**Validates: Requirements 8.5**

### Property 39: Repeated saves within 5 minutes coalesce into one log entry

For any User and Item, a second save to that Item by the same User within 5
minutes of their previous Activity_Log entry for it updates that entry's
timestamp to the latest save instead of creating a new entry; a save more
than 5 minutes after the previous entry, or by a different User, creates a
new entry.

**Validates: Requirements 8.6**

### Property 40: Attribution line formats time in Malaysia time

For any UTC timestamp, the rendered "dikemas kini oleh ..." line shows the
timestamp converted to Asia/Kuala_Lumpur (UTC+8) formatted as
`DD/MM/YYYY HH:mm`.

**Validates: Requirements 8.4**

### Property 41: RLS and grants hold for every table

For every table in the public schema, row-level security is enabled, and
the set of roles holding any grant on it other than `service_role` is
empty.

**Validates: Requirements 14.1, 14.2**

### Property 42: No secret ever appears in a response or served file

For any API response (success or error) and any static file under
`public/`, the response or file body never contains the Supabase service
key, the database URL, or any string matching the secret-key prefix
pattern.

**Validates: Requirements 14.3**

### Property 43: Non-JSON POST bodies and malformed JSON are rejected uniformly

For any state-changing POST request whose Content-Type is not
`application/json`, the API returns 415 and makes no change; for any POST
request with `application/json` Content-Type but a body that fails to parse
as JSON or fails field validation, the API returns 400 and makes no change.

**Validates: Requirements 14.4, 14.5**

### Property 44: Cookie defects are uniformly rejected with 401

For any request to an action requiring authentication, a missing cookie, a
cookie with an invalid signature, a cookie past its `exp`, or a cookie whose
`pwc` is older than the User's current `pw_changed_at` (other than the
cookie issued by that User's own password change) is rejected with 401 and
makes no change.

**Validates: Requirements 14.6**

### Property 45: Escaped rendering of user-supplied text

For any string containing HTML-significant characters (`<`, `&`, `"`,
script-like substrings) stored as a label, display name or note, rendering
it through the Frontend's text-rendering path produces output in which the
original characters appear as literal text and no element or script from
the input is created in the DOM.

**Validates: Requirements 14.8**

### Property 46: Origin mismatch is rejected for state-changing requests

For any authenticated state-changing request carrying an Origin header whose
origin differs from the App's own origin, the API returns 403 and makes no
change; a request with a matching Origin or no Origin header is processed
normally.

**Validates: Requirements 14.10**

## Testing Strategy

**Unit tests** (`tests/unit.php`, no network): cookie sign/verify and all its
tamper variants (existing, extended with `pwc`), `load_env` precedence,
`client_ip`, the Baki formula, the KL-time formatter, the offline-queue
reducer, the sync-merge reducer, the legacy-key-grammar matcher
(`legacy_key_matches`/`legacy_field_name`) tested in PHP against the same
patterns the RPC uses server-side logic for (mirrored as a pure PHP helper so
it is unit-testable without a database), and the `esc()`/escaping helper.

**Property tests**: implemented with a small seeded-PRNG harness consistent
with the existing `UNIT_SEED`/`UNIT_N` convention in `tests/unit.php` (≥100
iterations per property). Properties 1-16, 36, 38-40, 45 run against the live
test database using `zz`-prefixed rows/users through the API (integration
layer), since they exercise the RPC functions; properties 17-27, 41-44, 46
run partly as unit tests (pure functions: cookie, IP, escaping) and partly as
integration tests against `zz` fixtures (DB-backed role/session/migration
behavior). Each property test is tagged
`Feature: wedding-checklist-v2, Property N: <title>` and references the
design property number.

**Integration tests** (`tests/integration.php`, extended): through the API
only, `zz`-prefixed usernames/labels/keys, cleaned up at the end of each test
regardless of pass/fail; covers role enforcement (5.9), last-Owner protection
(5.10), conflict responses (9.13/9.14), migration round-trip/idempotence/
unmapped/rollback (2.2/2.4/2.5/2.8) using a synthetic seed and synthetic
`checklist_state`-shaped fixture (never the real table).

**Preservation tests** (`tests/preservation.php`, extended): existing 45
checks kept; any check asserting v1's shared-password or position-keyed
behavior is updated with a comment naming the replacing requirement (e.g.
"replaced by Requirement 1 — stable Item_ID" or "replaced by Requirement 5 —
individual accounts"); a new check calls `fn_security_report` and asserts
every table has RLS on and no non-service_role grants (Requirement 14 AC1-2,
16 AC8).

**Smoke-live tests** (`tests/smoke-live.php`, extended): served-HTML checks
for the login page's petal count, ornament, autocomplete attributes, and
that `app.js`/`app.css` are served with 200 and no PHP source leakage, plus
the existing no-source-leak and security-header checks.

**README manual checklist** (new section): step-by-step Malay-UI behaviors
that cannot be asserted by `smoke-live.php` — petal animation and
reduced-motion, responsive layout at 320-1440px, conflict dialog interaction,
undo toast timing, offline banner text and reconnect behavior, setup screen
flow, Pengguna screen visibility by role — each with an expected result.

**`tests/run-tests.ps1`**: unchanged shape (syntax check → unit → run →
integration → preservation → optional smoke-live), with new files added to
the syntax-check and execution list; still exits non-zero if any file fails,
and still prints any remaining `zz`-prefixed rows at the end with a non-zero
exit if any remain (Requirement 16 AC11).

## Manual steps for the user

1. Open the Supabase project's **SQL Editor** and paste the full contents of
   `supabase/migrations/002_v2_phase1.sql`, then run it. It is safe to run
   more than once.
2. No new environment variables are required — `.env`/Vercel env vars stay
   exactly as they are today (`SUPABASE_URL`, `SUPABASE_SERVICE_KEY`,
   `APP_PASSWORD_HASH`, `APP_SESSION_SECRET`).
3. Commit and push the code changes, then let Vercel redeploy (or trigger a
   redeploy manually).
4. Open the app. Since no `users` rows exist yet, the **first-run setup
   screen** appears — enter the existing shared password once and create the
   Husna and Firdaus Owner accounts.
5. Log in as an Owner, open the migration action, run it, review the
   summary (counts and any unmapped legacy keys), and confirm it from the UI.
   `checklist_state` is left untouched throughout.
