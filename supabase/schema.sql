-- Wedding Checklist: full schema reference (fresh Supabase projects).
-- Run this whole file once in Supabase: SQL Editor > New query.
-- schema.sql = v1 tables (checklist_state, login_attempts) + the full contents of
-- migrations/002_v2_phase1.sql (v2 tables, triggers, grants, RPC functions).
-- EXISTING projects that already have the v1 tables only need to run
-- supabase/migrations/002_v2_phase1.sql. Keep the two in sync: the section below
-- the v2 marker is a verbatim copy of that migration.

-- Run in Supabase: SQL Editor > New query
create table if not exists public.checklist_state (
  key        text primary key,
  value      jsonb not null,
  updated_at timestamptz not null default now()
);

-- RLS on with no policies: the publishable (anon) key can read/write nothing.
alter table public.checklist_state enable row level security;

-- Only the PHP backend (secret key -> service_role) may access the table.
-- Supabase no longer grants table access to API roles automatically.
grant select, insert, update, delete on table public.checklist_state to service_role;
revoke all on table public.checklist_state from anon, authenticated;

-- Login lockout counters, keyed by HMAC of the client IP (no raw IPs stored).
create table if not exists public.login_attempts (
  ip_hash    text primary key,
  fails      int not null default 0,
  lock_until timestamptz,
  updated_at timestamptz not null default now()
);

alter table public.login_attempts enable row level security;

grant select, insert, update, delete on table public.login_attempts to service_role;
revoke all on table public.login_attempts from anon, authenticated;

-- ============================================================================
-- v2 Phase 1: verbatim copy of supabase/migrations/002_v2_phase1.sql
-- ============================================================================
-- Wedding Checklist v2, Phase 1 migration.
-- Paste into Supabase: SQL Editor > New query. Safe to re-run (idempotent).
-- Never drops or alters checklist_state or login_attempts.
-- No extensions required: gen_random_uuid() is core in Postgres 13+, and
-- usernames are made case-insensitively unique with an index on lower(username).

begin;

-- ===== Sequence: global Sync_Position counter =====
create sequence if not exists public.sync_seq;
grant usage, select on sequence public.sync_seq to service_role;
revoke all on sequence public.sync_seq from anon, authenticated;

-- ===== Tables =====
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
-- case-insensitive unique username
create unique index if not exists users_username_lower_uq on public.users (lower(username));

create table if not exists public.groups (
  id          text primary key,            -- 'g_' + base62, assigned by API/RPC
  section     text not null,
  label       text not null check (length(label) between 1 and 120),
  position    integer not null,
  deleted_at  timestamptz,
  updated_by  uuid references public.users(id),
  updated_at  timestamptz not null default now(),
  sync_seq    bigint not null default nextval('public.sync_seq')
);

create table if not exists public.items (
  id          text primary key,            -- 'i_' + hex
  group_id    text references public.groups(id),
  section     text not null,
  kind        text not null,               -- 'checkbox' | 'vendor' | 'barang' | 'step'
  label       text not null check (length(label) between 1 and 120),
  optional    boolean not null default false,
  position    integer not null,
  data        jsonb not null default '{}'::jsonb,
  field_rev   jsonb not null default '{}'::jsonb,
  revision    integer not null default 0,
  deleted_at  timestamptz,
  updated_by  uuid references public.users(id),
  updated_at  timestamptz not null default now(),
  sync_seq    bigint not null default nextval('public.sync_seq')
);

create table if not exists public.settings (
  key        text primary key,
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
  action    text not null,
  target_id text,
  label     text,
  details   jsonb not null default '{}'::jsonb,
  at        timestamptz not null default now()
);
create index if not exists activity_log_target_idx
  on public.activity_log (target_id, user_id, at desc);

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

-- Supporting indexes for sync/listing queries.
create index if not exists groups_sync_seq_idx on public.groups (sync_seq);
create index if not exists items_sync_seq_idx on public.items (sync_seq);
create index if not exists settings_sync_seq_idx on public.settings (sync_seq);
create index if not exists items_group_idx on public.items (group_id);

-- ===== Trigger: assign sync_seq and updated_at on every insert/update =====
create or replace function public.trg_sync_seq() returns trigger
language plpgsql
set search_path = public, pg_temp
as $$
begin
  new.sync_seq := nextval('public.sync_seq');
  new.updated_at := now();
  return new;
end $$;

revoke all on function public.trg_sync_seq() from public, anon, authenticated;
grant execute on function public.trg_sync_seq() to service_role;

-- CREATE TRIGGER has no IF NOT EXISTS: drop first so re-runs succeed.
drop trigger if exists groups_sync_seq on public.groups;
create trigger groups_sync_seq before insert or update on public.groups
  for each row execute function public.trg_sync_seq();

drop trigger if exists items_sync_seq on public.items;
create trigger items_sync_seq before insert or update on public.items
  for each row execute function public.trg_sync_seq();

drop trigger if exists settings_sync_seq on public.settings;
create trigger settings_sync_seq before insert or update on public.settings
  for each row execute function public.trg_sync_seq();

-- ===== RLS (no policies: anon/authenticated can read/write nothing) =====
alter table public.users              enable row level security;
alter table public.groups             enable row level security;
alter table public.items              enable row level security;
alter table public.settings           enable row level security;
alter table public.activity_log       enable row level security;
alter table public.migration_unmapped enable row level security;
alter table public.meta               enable row level security;

-- ===== Grants: service_role only =====
grant select, insert, update, delete on table public.users              to service_role;
grant select, insert, update, delete on table public.groups             to service_role;
grant select, insert, update, delete on table public.items              to service_role;
grant select, insert, update, delete on table public.settings           to service_role;
grant select, insert, update, delete on table public.activity_log       to service_role;
grant select, insert, update, delete on table public.migration_unmapped to service_role;
grant select, insert, update, delete on table public.meta               to service_role;

-- activity_log.id is bigserial: its backing sequence needs access too.
grant usage, select on sequence public.activity_log_id_seq to service_role;

revoke all on table public.users              from anon, authenticated;
revoke all on table public.groups             from anon, authenticated;
revoke all on table public.items              from anon, authenticated;
revoke all on table public.settings           from anon, authenticated;
revoke all on table public.activity_log       from anon, authenticated;
revoke all on table public.migration_unmapped from anon, authenticated;
revoke all on table public.meta               from anon, authenticated;
revoke all on sequence public.activity_log_id_seq from anon, authenticated;

-- ===== FK fix: allow deleting a user who is referenced as an author =====
-- Bug fix (task 1.2): the table definitions above created these foreign keys
-- with the default NO ACTION, so DELETE on users would fail for any user who
-- ever saved anything. Requirement 5.6/8.8 need user deletion while the log is
-- kept (activity_log.username is denormalised). Dropping and re-adding the
-- constraints is idempotent and also repairs tables created by an earlier run.
alter table public.items        drop constraint if exists items_updated_by_fkey;
alter table public.items        add  constraint items_updated_by_fkey
  foreign key (updated_by) references public.users(id) on delete set null;
alter table public.groups       drop constraint if exists groups_updated_by_fkey;
alter table public.groups       add  constraint groups_updated_by_fkey
  foreign key (updated_by) references public.users(id) on delete set null;
alter table public.settings     drop constraint if exists settings_updated_by_fkey;
alter table public.settings     add  constraint settings_updated_by_fkey
  foreign key (updated_by) references public.users(id) on delete set null;
alter table public.activity_log drop constraint if exists activity_log_user_id_fkey;
alter table public.activity_log add  constraint activity_log_user_id_fkey
  foreign key (user_id) references public.users(id) on delete set null;

-- ===== RPC functions (task 1.2) =====
-- Conventions shared by every function below
--   * Called by PHP through PostgREST /rest/v1/rpc/<name> with named arguments.
--     Every argument is prefixed p_. NEVER define two functions with the same
--     name (PostgREST cannot resolve overloads). If a signature changes in a
--     later revision, `drop function if exists public.<name>(<old types>);`
--     BEFORE the new create, otherwise the old overload stays behind.
--   * p_user_id is the acting user (resolved by PHP from the cookie). Functions
--     re-read the user from the database; they never trust a role from PHP.
--   * SECURITY DEFINER + pinned search_path; EXECUTE revoked from
--     public/anon/authenticated and granted to service_role only.
--   * Error convention (PostgREST returns the SQLSTATE in "code" and the
--     message in "message"; PHP maps them, it never forwards the raw body):
--       P0002 'not_found'            unknown/deleted item, group or user  -> 404
--       22023 '<what>_invalid' etc.  bad argument value                   -> 400
--       23505 'username_taken'       duplicate username (any case)        -> 409
--       23514 'last_owner'           would leave zero active Owners       -> 409
--       23514 'group_deleted'        restore item whose group is deleted  -> 409
--       42501 'forbidden'            actor is not an active Owner         -> 403
--       28000 'user_not_found'       acting user missing/unknown          -> 401
--       28P01 'wrong_password'       stale/incorrect current password     -> 403
--   * An exception rolls back the whole call (PostgREST wraps each RPC in one
--     transaction), which gives atomicity for the activity-log write too.

-- ---------------------------------------------------------------------------
-- fn_log_activity: single place that writes an activity_log row.
-- A null p_user_id is logged as username 'system' (CLI / bootstrap). An unknown
-- non-null user raises, so a failed log write fails the whole request (8.7).
-- Callers must never put a password or hash in p_details.
-- ---------------------------------------------------------------------------
create or replace function public.fn_log_activity(
  p_user_id   uuid,
  p_action    text,
  p_target_id text,
  p_label     text,
  p_details   jsonb default '{}'::jsonb
) returns void
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_username text;
begin
  if p_user_id is null then
    v_username := 'system';
  else
    select u.username into v_username from public.users u where u.id = p_user_id;
    if not found then
      raise exception 'user_not_found' using errcode = '28000';
    end if;
  end if;
  insert into public.activity_log (user_id, username, action, target_id, label, details)
  values (p_user_id, v_username, p_action, p_target_id, p_label, coalesce(p_details, '{}'::jsonb));
end $$;

-- ---------------------------------------------------------------------------
-- fn_legacy_candidates: v1 key grammar for one seeded item.
--   kind 'vendor'  (WAJIB w{i}, VEND v{i}) : {prefix}{i}-c / -a / -d
--   kind 'barang'  (BARANG b{g})           : {prefix}-{i} (c), -dt (dt), -p (p)
--   any other kind (pre-L, pre-P, dl, dp)  : {prefix}-{i} (c)
-- Returns (legacy_key, field) where field is the items.data key.
-- ---------------------------------------------------------------------------
create or replace function public.fn_legacy_candidates(
  p_kind   text,
  p_prefix text,
  p_idx    integer
) returns table (legacy_key text, field text)
language sql
immutable
set search_path = public, pg_temp
as $$
  select p_prefix || p_idx::text || '-c', 'c'::text where p_kind = 'vendor'
  union all
  select p_prefix || p_idx::text || '-a', 'a'::text where p_kind = 'vendor'
  union all
  select p_prefix || p_idx::text || '-d', 'd'::text where p_kind = 'vendor'
  union all
  select p_prefix || '-' || p_idx::text, 'c'::text where p_kind = 'barang'
  union all
  select p_prefix || '-' || p_idx::text || '-dt', 'dt'::text where p_kind = 'barang'
  union all
  select p_prefix || '-' || p_idx::text || '-p', 'p'::text where p_kind = 'barang'
  union all
  select p_prefix || '-' || p_idx::text, 'c'::text where p_kind not in ('vendor', 'barang')
$$;

-- ---------------------------------------------------------------------------
-- fn_save_item(p_user_id, p_item_id, p_base_revision, p_fields)
-- Returns {applied:{field:value}, rejected:{field:{value,rev,by_name}}, revision}
-- PHP responds 409 when `rejected` is non-empty, else 200 (no set_config here).
-- Conflict rule (Requirement 9 AC10-14), per submitted field:
--   conflicting  <=> items.field_rev[field].rev > p_base_revision
--                    AND the stored value differs from the submitted value
--   otherwise the field is applied (merged).
-- The item revision rises by 1 when at least one field is applied (even if the
-- stored value happens to equal the submitted one). Only fields whose value
-- really changes get a new field_rev entry, authorship and an activity-log
-- entry. If nothing is applied, nothing is written.
-- Errors: unknown/deleted item -> P0002 'not_found'.
-- ---------------------------------------------------------------------------
create or replace function public.fn_save_item(
  p_user_id       uuid,
  p_item_id       text,
  p_base_revision integer,
  p_fields        jsonb
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_row      public.items%rowtype;
  v_applied  jsonb := '{}'::jsonb;
  v_changed  jsonb := '{}'::jsonb;
  v_rejected jsonb := '{}'::jsonb;
  v_key      text;
  v_val      jsonb;
  v_frev     integer;
  v_name     text;
  v_new_rev  integer;
begin
  if p_fields is null or jsonb_typeof(p_fields) <> 'object' then
    raise exception 'fields_invalid' using errcode = '22023';
  end if;
  if p_base_revision is null or p_base_revision < 0 then
    raise exception 'revision_invalid' using errcode = '22023';
  end if;

  select * into v_row
    from public.items
   where id = p_item_id and deleted_at is null
     for update;
  if not found then
    raise exception 'not_found' using errcode = 'P0002', detail = 'item';
  end if;

  select u.display_name into v_name from public.users u where u.id = p_user_id;
  if not found then
    raise exception 'user_not_found' using errcode = '28000';
  end if;

  v_new_rev := v_row.revision;

  for v_key, v_val in select e.key, e.value from jsonb_each(p_fields) e loop
    v_frev := coalesce((v_row.field_rev -> v_key ->> 'rev')::integer, 0);
    if v_frev > p_base_revision
       and (v_row.data -> v_key) is distinct from v_val then
      v_rejected := v_rejected || jsonb_build_object(v_key, jsonb_build_object(
        'value',   v_row.data -> v_key,
        'rev',     v_frev,
        'by_name', v_row.field_rev -> v_key ->> 'by_name'));
    else
      v_applied := v_applied || jsonb_build_object(v_key, v_val);
      if (v_row.data -> v_key) is distinct from v_val then
        v_changed := v_changed || jsonb_build_object(v_key, v_val);
      end if;
    end if;
  end loop;

  if v_applied <> '{}'::jsonb then
    v_new_rev := v_row.revision + 1;
    update public.items i set
      data       = i.data || v_applied,
      field_rev  = i.field_rev || coalesce((
                     select jsonb_object_agg(k, jsonb_build_object(
                              'rev', v_new_rev, 'by', p_user_id, 'by_name', v_name))
                       from jsonb_object_keys(v_changed) as k), '{}'::jsonb),
      revision   = v_new_rev,
      updated_by = case when v_changed <> '{}'::jsonb then p_user_id else i.updated_by end
     where i.id = p_item_id;

    if v_changed <> '{}'::jsonb then
      -- 5-minute coalescing (Requirement 8 AC6): refresh the same user's latest
      -- 'save' entry for this item if it is recent. Use FOUND, not RETURNING.
      update public.activity_log a set
        at      = now(),
        details = a.details || v_changed
       where a.id = (select l.id from public.activity_log l
                      where l.target_id = p_item_id
                        and l.user_id   = p_user_id
                        and l.action    = 'save'
                        and l.at > now() - interval '5 minutes'
                      order by l.at desc, l.id desc
                      limit 1);
      if not found then
        insert into public.activity_log (user_id, username, action, target_id, label, details)
        select p_user_id, u.username, 'save', p_item_id, v_row.label, v_changed
          from public.users u where u.id = p_user_id;
      end if;
    end if;
  end if;

  return jsonb_build_object(
    'applied',  v_applied,
    'rejected', v_rejected,
    'revision', v_new_rev);
end $$;

-- ---------------------------------------------------------------------------
-- fn_migrate_v1(p_seed, p_legacy, p_dry_run, p_user_id, p_namespace)
-- Returns {groups_created, items_created, mapped, unmapped, unmapped_keys[],
--          already_migrated, dry_run, rolled_back}
--
-- p_seed   jsonb array built by PHP (src/seed_data.php), one element per group:
--          {"legacy":"b0","section":"barangan","label":"...","kind":"barang",
--           "position":0 (optional, defaults to array index),
--           "items":[{"label":"...","optional":false}, ...]}
--          `legacy` is the v1 key prefix (pre-L, pre-P, dl, dp, w, v, b0, b1..).
--          PHP strips the leading '*' of v1 labels and sets optional=true.
-- p_legacy jsonb OBJECT {legacy_key: value}, built by PHP from checklist_state
--          (production) or a test fixture. This function never reads, writes
--          or deletes checklist_state.
-- p_dry_run  do all the work, report real counts, then roll everything back.
--          Implemented with a sub-block that ends in a private SQLSTATE
--          ('DR001'); the handler swallows it, which undoes the sub-block's
--          writes (implicit savepoint) while local counters survive.
-- p_namespace  test isolation. When set (e.g. 'zz'): meta key becomes
--          'migrated_at:zz' (the real 'migrated_at' flag is untouched), group
--          and item ids become 'g_zz_<hex>' / 'i_zz_<hex>', unmapped keys are
--          stored as 'zz:<key>', sd/st settings as 'zz:sd' / 'zz:st', and no
--          activity-log row is written. Tests clean up by those prefixes.
-- Idempotence: if the meta key exists the call returns zero counts with
--   already_migrated=true (also for dry runs). A real failure (bad seed, not
--   null violation, ...) propagates as an exception, so the whole call, i.e.
--   every insert, is rolled back and PHP reports "migration failed, no changes".
-- Legacy sd/st keys are copied to settings rows 'sd'/'st' (existing rows kept).
-- ---------------------------------------------------------------------------
create or replace function public.fn_migrate_v1(
  p_seed      jsonb,
  p_legacy    jsonb,
  p_dry_run   boolean default false,
  p_user_id   uuid    default null,
  p_namespace text    default null
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_legacy        jsonb := coalesce(p_legacy, '{}'::jsonb);
  v_meta_key      text;
  v_pfx           text;   -- id prefix
  v_kpfx          text;   -- key prefix for unmapped/settings rows
  v_group         jsonb;
  v_gpos          bigint;
  v_item          jsonb;
  v_ipos          bigint;
  v_group_id      text;
  v_item_id       text;
  v_kind          text;
  v_data          jsonb;
  v_cand          record;
  v_key           text;
  v_val           jsonb;
  v_groups        integer := 0;
  v_items         integer := 0;
  v_mapped        integer := 0;
  v_mapped_keys   text[]  := '{}';
  v_unmapped_keys text[]  := '{}';
  v_rolled_back   boolean := false;
begin
  if p_seed is null or jsonb_typeof(p_seed) <> 'array' then
    raise exception 'seed_invalid' using errcode = '22023';
  end if;
  if jsonb_typeof(v_legacy) <> 'object' then
    raise exception 'legacy_invalid' using errcode = '22023';
  end if;
  if p_namespace is not null and p_namespace !~ '^[A-Za-z0-9]{1,20}$' then
    raise exception 'namespace_invalid' using errcode = '22023';
  end if;

  v_meta_key := 'migrated_at' || case when p_namespace is null then '' else ':' || p_namespace end;
  v_pfx      := case when p_namespace is null then '' else p_namespace || '_' end;
  v_kpfx     := case when p_namespace is null then '' else p_namespace || ':' end;

  -- Serialise concurrent migrations; the meta check below is then race-free.
  perform pg_advisory_xact_lock(hashtext('fn_migrate_v1'));

  if exists (select 1 from public.meta m where m.key = v_meta_key) then
    return jsonb_build_object(
      'groups_created', 0, 'items_created', 0, 'mapped', 0, 'unmapped', 0,
      'unmapped_keys', '[]'::jsonb, 'already_migrated', true,
      'dry_run', coalesce(p_dry_run, false), 'rolled_back', false);
  end if;

  begin
    -- 1) groups + items, mapping legacy keys onto each item as it is created
    for v_group, v_gpos in
      select t.value, t.ord - 1 from jsonb_array_elements(p_seed) with ordinality as t(value, ord)
    loop
      v_group_id := 'g_' || v_pfx || replace(gen_random_uuid()::text, '-', '');
      insert into public.groups (id, section, label, position, updated_by)
      values (v_group_id, v_group ->> 'section', v_group ->> 'label',
              coalesce((v_group ->> 'position')::integer, v_gpos::integer), p_user_id);
      v_groups := v_groups + 1;

      for v_item, v_ipos in
        select t.value, t.ord - 1
          from jsonb_array_elements(coalesce(v_group -> 'items', '[]'::jsonb)) with ordinality as t(value, ord)
      loop
        v_kind    := coalesce(v_item ->> 'kind', v_group ->> 'kind');
        v_item_id := 'i_' || v_pfx || replace(gen_random_uuid()::text, '-', '');
        v_data    := '{}'::jsonb;

        for v_cand in
          select c.legacy_key, c.field
            from public.fn_legacy_candidates(v_kind, v_group ->> 'legacy', v_ipos::integer) c
        loop
          if (v_legacy -> v_cand.legacy_key) is not null then
            v_data := v_data || jsonb_build_object(v_cand.field, v_legacy -> v_cand.legacy_key);
            v_mapped_keys := v_mapped_keys || v_cand.legacy_key;
            v_mapped := v_mapped + 1;
          end if;
        end loop;

        insert into public.items (id, group_id, section, kind, label, optional, position, data, updated_by)
        values (v_item_id, v_group_id, v_group ->> 'section', v_kind, v_item ->> 'label',
                coalesce((v_item ->> 'optional')::boolean, false), v_ipos::integer, v_data, p_user_id);
        v_items := v_items + 1;
      end loop;
    end loop;

    -- 2) sanding date / time (v1 keys sd, st) -> settings rows; never overwrite
    foreach v_key in array array['sd', 'st'] loop
      if (v_legacy -> v_key) is not null then
        insert into public.settings (key, value, revision, updated_by)
        values (v_kpfx || v_key, v_legacy -> v_key, 1, p_user_id)
        on conflict (key) do nothing;
        v_mapped_keys := v_mapped_keys || v_key;
        v_mapped := v_mapped + 1;
      end if;
    end loop;

    -- 3) every legacy key not mapped goes to migration_unmapped, unchanged
    for v_key, v_val in select e.key, e.value from jsonb_each(v_legacy) e order by e.key loop
      if not (v_key = any (v_mapped_keys)) then
        insert into public.migration_unmapped (key, value, reason)
        values (v_kpfx || v_key, v_val, 'no matching seeded item or unknown key pattern')
        on conflict (key) do nothing;
        v_unmapped_keys := v_unmapped_keys || v_key;
      end if;
    end loop;

    insert into public.meta (key, value) values (v_meta_key, to_jsonb(now()));

    if p_namespace is null then
      perform public.fn_log_activity(p_user_id, 'migrate', null, null,
        jsonb_build_object('groups_created', v_groups, 'items_created', v_items,
                           'mapped', v_mapped, 'unmapped', coalesce(array_length(v_unmapped_keys, 1), 0)));
    end if;

    if coalesce(p_dry_run, false) then
      raise exception 'dry_run_rollback' using errcode = 'DR001';
    end if;
  exception
    when sqlstate 'DR001' then
      v_rolled_back := true;   -- sub-block writes are undone; counters are kept
  end;

  return jsonb_build_object(
    'groups_created', v_groups,
    'items_created',  v_items,
    'mapped',         v_mapped,
    'unmapped',       coalesce(array_length(v_unmapped_keys, 1), 0),
    'unmapped_keys',  to_jsonb(v_unmapped_keys),
    'already_migrated', false,
    'dry_run',        coalesce(p_dry_run, false),
    'rolled_back',    v_rolled_back);
end $$;

-- ---------------------------------------------------------------------------
-- fn_reorder(p_user_id, p_kind 'item'|'group', p_id, p_direction 'up'|'down')
-- Swaps the position of the target with its nearest non-deleted sibling
-- (items: same section and group_id; groups: same section). Only those two
-- rows change. If the two positions are equal (possible after restore) the
-- siblings are first renumbered 0..n-1. At the top/bottom edge it is a no-op.
-- Returns {positions:[{id,position}...]} for all non-deleted siblings, in order.
-- Errors: unknown/deleted id -> P0002 'not_found'; bad kind/direction -> 22023.
-- ---------------------------------------------------------------------------
create or replace function public.fn_reorder(
  p_user_id   uuid,
  p_kind      text,
  p_id        text,
  p_direction text
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_pos     integer;
  v_group   text;
  v_section text;
  v_label   text;
  v_nid     text;
  v_npos    integer;
  v_result  jsonb;
begin
  if p_kind not in ('item', 'group') then
    raise exception 'kind_invalid' using errcode = '22023';
  end if;
  if p_direction not in ('up', 'down') then
    raise exception 'direction_invalid' using errcode = '22023';
  end if;

  perform pg_advisory_xact_lock(hashtext('wc_reorder'));

  if p_kind = 'item' then
    select i.position, i.group_id, i.section, i.label
      into v_pos, v_group, v_section, v_label
      from public.items i where i.id = p_id and i.deleted_at is null for update;
    if not found then
      raise exception 'not_found' using errcode = 'P0002', detail = 'item';
    end if;

    if p_direction = 'up' then
      select i.id, i.position into v_nid, v_npos from public.items i
       where i.section = v_section and i.group_id is not distinct from v_group
         and i.deleted_at is null and i.id <> p_id and (i.position, i.id) < (v_pos, p_id)
       order by i.position desc, i.id desc limit 1;
    else
      select i.id, i.position into v_nid, v_npos from public.items i
       where i.section = v_section and i.group_id is not distinct from v_group
         and i.deleted_at is null and i.id <> p_id and (i.position, i.id) > (v_pos, p_id)
       order by i.position asc, i.id asc limit 1;
    end if;

    if v_nid is not null then
      if v_npos = v_pos then
        update public.items i set position = r.rn
          from (select x.id, (row_number() over (order by x.position, x.id) - 1)::integer as rn
                  from public.items x
                 where x.section = v_section and x.group_id is not distinct from v_group
                   and x.deleted_at is null) r
         where i.id = r.id and i.position <> r.rn;
        select i.position into v_pos  from public.items i where i.id = p_id;
        select i.position into v_npos from public.items i where i.id = v_nid;
      end if;
      update public.items set position = v_npos, updated_by = p_user_id where id = p_id;
      update public.items set position = v_pos,  updated_by = p_user_id where id = v_nid;
      perform public.fn_log_activity(p_user_id, 'reorder', p_id, v_label,
        jsonb_build_object('kind', 'item', 'direction', p_direction));
    end if;

    select coalesce(jsonb_agg(jsonb_build_object('id', s.id, 'position', s.position)
                              order by s.position, s.id), '[]'::jsonb)
      into v_result
      from public.items s
     where s.section = v_section and s.group_id is not distinct from v_group
       and s.deleted_at is null;
  else
    select g.position, g.section, g.label
      into v_pos, v_section, v_label
      from public.groups g where g.id = p_id and g.deleted_at is null for update;
    if not found then
      raise exception 'not_found' using errcode = 'P0002', detail = 'group';
    end if;

    if p_direction = 'up' then
      select g.id, g.position into v_nid, v_npos from public.groups g
       where g.section = v_section and g.deleted_at is null and g.id <> p_id
         and (g.position, g.id) < (v_pos, p_id)
       order by g.position desc, g.id desc limit 1;
    else
      select g.id, g.position into v_nid, v_npos from public.groups g
       where g.section = v_section and g.deleted_at is null and g.id <> p_id
         and (g.position, g.id) > (v_pos, p_id)
       order by g.position asc, g.id asc limit 1;
    end if;

    if v_nid is not null then
      if v_npos = v_pos then
        update public.groups g set position = r.rn
          from (select x.id, (row_number() over (order by x.position, x.id) - 1)::integer as rn
                  from public.groups x
                 where x.section = v_section and x.deleted_at is null) r
         where g.id = r.id and g.position <> r.rn;
        select g.position into v_pos  from public.groups g where g.id = p_id;
        select g.position into v_npos from public.groups g where g.id = v_nid;
      end if;
      update public.groups set position = v_npos, updated_by = p_user_id where id = p_id;
      update public.groups set position = v_pos,  updated_by = p_user_id where id = v_nid;
      perform public.fn_log_activity(p_user_id, 'reorder', p_id, v_label,
        jsonb_build_object('kind', 'group', 'direction', p_direction));
    end if;

    select coalesce(jsonb_agg(jsonb_build_object('id', s.id, 'position', s.position)
                              order by s.position, s.id), '[]'::jsonb)
      into v_result
      from public.groups s
     where s.section = v_section and s.deleted_at is null;
  end if;

  return jsonb_build_object('positions', v_result);
end $$;

-- ---------------------------------------------------------------------------
-- fn_soft_delete(p_user_id, p_kind 'item'|'group', p_id)
-- Sets deleted_at (item data is kept). Deleting a group also deletes its
-- non-deleted items with the SAME timestamp, so fn_restore can bring back
-- exactly those. Returns {kind, id, item_count} (item_count = items deleted
-- together with the group, 0 for an item).
-- Errors: unknown or already-deleted id -> P0002 'not_found'.
-- ---------------------------------------------------------------------------
create or replace function public.fn_soft_delete(
  p_user_id uuid,
  p_kind    text,
  p_id      text
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_ts    timestamptz := now();
  v_label text;
  v_count integer := 0;
begin
  if p_kind not in ('item', 'group') then
    raise exception 'kind_invalid' using errcode = '22023';
  end if;

  if p_kind = 'item' then
    update public.items set deleted_at = v_ts, updated_by = p_user_id
     where id = p_id and deleted_at is null
    returning label into v_label;
    if not found then
      raise exception 'not_found' using errcode = 'P0002', detail = 'item';
    end if;
  else
    update public.groups set deleted_at = v_ts, updated_by = p_user_id
     where id = p_id and deleted_at is null
    returning label into v_label;
    if not found then
      raise exception 'not_found' using errcode = 'P0002', detail = 'group';
    end if;
    update public.items set deleted_at = v_ts, updated_by = p_user_id
     where group_id = p_id and deleted_at is null;
    get diagnostics v_count = row_count;
  end if;

  perform public.fn_log_activity(p_user_id, 'delete', p_id, v_label,
    jsonb_build_object('kind', p_kind, 'item_count', v_count));

  return jsonb_build_object('kind', p_kind, 'id', p_id, 'item_count', v_count);
end $$;

-- ---------------------------------------------------------------------------
-- fn_restore(p_user_id, p_kind 'item'|'group', p_id)
-- Clears deleted_at, keeping data and position. Restoring a group restores only
-- the items deleted together with it (same deleted_at). Returns
-- {kind, id, item_count, position}.
-- Errors: unknown or not-deleted id -> P0002 'not_found';
--         item whose group is still deleted -> 23514 'group_deleted'.
-- ---------------------------------------------------------------------------
create or replace function public.fn_restore(
  p_user_id uuid,
  p_kind    text,
  p_id      text
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_label    text;
  v_position integer;
  v_gid      text;
  v_ts       timestamptz;
  v_count    integer := 0;
begin
  if p_kind not in ('item', 'group') then
    raise exception 'kind_invalid' using errcode = '22023';
  end if;

  if p_kind = 'item' then
    select i.label, i.position, i.group_id into v_label, v_position, v_gid
      from public.items i where i.id = p_id and i.deleted_at is not null for update;
    if not found then
      raise exception 'not_found' using errcode = 'P0002', detail = 'item';
    end if;
    if v_gid is not null and exists (
         select 1 from public.groups g where g.id = v_gid and g.deleted_at is not null) then
      raise exception 'group_deleted' using errcode = '23514';
    end if;
    update public.items set deleted_at = null, updated_by = p_user_id where id = p_id;
  else
    select g.label, g.position, g.deleted_at into v_label, v_position, v_ts
      from public.groups g where g.id = p_id and g.deleted_at is not null for update;
    if not found then
      raise exception 'not_found' using errcode = 'P0002', detail = 'group';
    end if;
    update public.groups set deleted_at = null, updated_by = p_user_id where id = p_id;
    update public.items set deleted_at = null, updated_by = p_user_id
     where group_id = p_id and deleted_at = v_ts;
    get diagnostics v_count = row_count;
  end if;

  perform public.fn_log_activity(p_user_id, 'restore', p_id, v_label,
    jsonb_build_object('kind', p_kind, 'item_count', v_count));

  return jsonb_build_object('kind', p_kind, 'id', p_id, 'item_count', v_count, 'position', v_position);
end $$;

-- ---------------------------------------------------------------------------
-- fn_save_settings(p_user_id, p_values jsonb object {key: value})
-- Upserts each setting whose value actually changes (revision +1, sync_seq via
-- trigger) and writes one activity-log entry per changed key (target_id and
-- label = the setting key). PHP validates formats; this checks only the key
-- shape. Event keys per design: akad_date, recep_date, venue, theme (and the
-- migrated v1 keys sd, st).
-- Returns {values:{key:storedValue}, revisions:{key:int}, changed:[key,...]}.
-- ---------------------------------------------------------------------------
create or replace function public.fn_save_settings(
  p_user_id uuid,
  p_values  jsonb
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_key     text;
  v_val     jsonb;
  v_cur_val jsonb;
  v_cur_rev integer;
  v_values  jsonb := '{}'::jsonb;
  v_revs    jsonb := '{}'::jsonb;
  v_changed jsonb := '[]'::jsonb;
begin
  if p_values is null or jsonb_typeof(p_values) <> 'object' then
    raise exception 'values_invalid' using errcode = '22023';
  end if;

  for v_key, v_val in select e.key, e.value from jsonb_each(p_values) e order by e.key loop
    if v_key !~ '^[A-Za-z0-9_-]{1,40}$' then
      raise exception 'key_invalid' using errcode = '22023';
    end if;

    insert into public.settings as s (key, value, revision, updated_by)
    values (v_key, v_val, 1, p_user_id)
    on conflict (key) do update
      set value      = excluded.value,
          revision   = s.revision + 1,
          updated_by = excluded.updated_by
      where s.value is distinct from excluded.value;

    if found then
      v_changed := v_changed || to_jsonb(v_key);
      perform public.fn_log_activity(p_user_id, 'settings', v_key, v_key,
        jsonb_build_object('value', v_val));
    end if;

    select s.value, s.revision into v_cur_val, v_cur_rev from public.settings s where s.key = v_key;
    v_values := v_values || jsonb_build_object(v_key, v_cur_val);
    v_revs   := v_revs   || jsonb_build_object(v_key, v_cur_rev);
  end loop;

  return jsonb_build_object('values', v_values, 'revisions', v_revs, 'changed', v_changed);
end $$;

-- ---------------------------------------------------------------------------
-- fn_create_user(p_username, p_display_name, p_role, p_password_hash, p_user_id)
-- PHP hashes the password (password_hash) and passes only the hash; the hash is
-- never logged or returned. Validates username ^[A-Za-z0-9._-]{3,30}$, trimmed
-- display name 1..50, role owner|member.
-- Actor rule: p_user_id must be an active Owner. p_user_id may be null ONLY
-- while no active Owner exists (first-run bootstrap: create owner #1 with
-- null, then create owner #2 passing owner #1's id).
-- Returns {id, username, display_name, role, active}.
-- Errors: 22023 username_invalid|display_name_invalid|role_invalid|hash_invalid;
--         23505 'username_taken' (case-insensitive); 42501 'forbidden'.
-- ---------------------------------------------------------------------------
create or replace function public.fn_create_user(
  p_username      text,
  p_display_name  text,
  p_role          text,
  p_password_hash text,
  p_user_id       uuid default null
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_name text := btrim(coalesce(p_display_name, ''));
  v_user public.users%rowtype;
begin
  if p_username is null or p_username !~ '^[A-Za-z0-9._-]{3,30}$' then
    raise exception 'username_invalid' using errcode = '22023';
  end if;
  if length(v_name) < 1 or length(v_name) > 50 then
    raise exception 'display_name_invalid' using errcode = '22023';
  end if;
  if p_role is null or p_role not in ('owner', 'member') then
    raise exception 'role_invalid' using errcode = '22023';
  end if;
  if p_password_hash is null or length(p_password_hash) = 0 then
    raise exception 'hash_invalid' using errcode = '22023';
  end if;

  perform pg_advisory_xact_lock(hashtext('wc_user_admin'));

  if p_user_id is null then
    if exists (select 1 from public.users u where u.role = 'owner' and u.active) then
      raise exception 'forbidden' using errcode = '42501';
    end if;
  elsif not exists (select 1 from public.users u
                     where u.id = p_user_id and u.role = 'owner' and u.active) then
    raise exception 'forbidden' using errcode = '42501';
  end if;

  if exists (select 1 from public.users u where lower(u.username) = lower(p_username)) then
    raise exception 'username_taken' using errcode = '23505';
  end if;

  begin
    insert into public.users (username, display_name, role, password_hash)
    values (p_username, v_name, p_role, p_password_hash)
    returning * into v_user;
  exception when unique_violation then
    raise exception 'username_taken' using errcode = '23505';
  end;

  -- details carry no password or hash
  perform public.fn_log_activity(p_user_id, 'user_create', v_user.username, v_user.username,
    jsonb_build_object('role', v_user.role));

  return jsonb_build_object('id', v_user.id, 'username', v_user.username,
    'display_name', v_user.display_name, 'role', v_user.role, 'active', v_user.active);
end $$;

-- ---------------------------------------------------------------------------
-- fn_user_action(p_user_id, p_username, p_action, p_new_hash, p_role)
-- p_action: 'reset_password' (needs p_new_hash) | 'deactivate' | 'delete'
--           | 'set_role' (needs p_role 'owner'|'member').
-- The actor is re-read from the database and must be an active Owner. All
-- user-admin calls are serialised with an advisory lock, so the "would this
-- leave zero active Owners" check is atomic with the change (no race between
-- two concurrent demotions).
-- Deleting a user nulls items/groups/settings.updated_by and activity_log.user_id
-- (FK on delete set null); log rows keep their denormalised username.
-- Returns {username, action, role, active}.
-- Errors: 22023 invalid_action|hash_invalid|role_invalid; 42501 'forbidden';
--         P0002 'not_found' (target); 23514 'last_owner'.
-- ---------------------------------------------------------------------------
create or replace function public.fn_user_action(
  p_user_id  uuid,
  p_username text,
  p_action   text,
  p_new_hash text default null,
  p_role     text default null
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_target       public.users%rowtype;
  v_other_owners integer;
  v_role         text;
  v_active       boolean;
begin
  if p_action is null or p_action not in ('reset_password', 'deactivate', 'delete', 'set_role') then
    raise exception 'invalid_action' using errcode = '22023';
  end if;
  if p_action = 'reset_password' and (p_new_hash is null or length(p_new_hash) = 0) then
    raise exception 'hash_invalid' using errcode = '22023';
  end if;
  if p_action = 'set_role' and (p_role is null or p_role not in ('owner', 'member')) then
    raise exception 'role_invalid' using errcode = '22023';
  end if;

  perform pg_advisory_xact_lock(hashtext('wc_user_admin'));

  if not exists (select 1 from public.users u
                  where u.id = p_user_id and u.role = 'owner' and u.active) then
    raise exception 'forbidden' using errcode = '42501';
  end if;

  select * into v_target from public.users u
   where lower(u.username) = lower(coalesce(p_username, '')) for update;
  if not found then
    raise exception 'not_found' using errcode = 'P0002', detail = 'user';
  end if;

  if v_target.role = 'owner' and v_target.active
     and (p_action in ('deactivate', 'delete')
          or (p_action = 'set_role' and p_role <> 'owner')) then
    select count(*) into v_other_owners from public.users u
     where u.role = 'owner' and u.active and u.id <> v_target.id;
    if v_other_owners = 0 then
      raise exception 'last_owner' using errcode = '23514';
    end if;
  end if;

  -- Log first: if the actor deletes their own account the actor row is gone
  -- afterwards. Details never include a password or hash.
  perform public.fn_log_activity(p_user_id, 'user_' || p_action, v_target.username, v_target.username,
    case when p_action = 'set_role' then jsonb_build_object('role', p_role) else '{}'::jsonb end);

  v_role   := v_target.role;
  v_active := v_target.active;

  if p_action = 'reset_password' then
    update public.users set password_hash = p_new_hash, pw_changed_at = now()
     where id = v_target.id;
  elsif p_action = 'deactivate' then
    update public.users set active = false where id = v_target.id;
    v_active := false;
  elsif p_action = 'set_role' then
    update public.users set role = p_role where id = v_target.id;
    v_role := p_role;
  else
    delete from public.users where id = v_target.id;
    v_active := false;
  end if;

  return jsonb_build_object('username', v_target.username, 'action', p_action,
                            'role', v_role, 'active', v_active);
end $$;

-- ---------------------------------------------------------------------------
-- fn_change_password(p_user_id, p_new_hash, p_old_hash)
-- PHP verifies the current password with password_verify and passes the hash it
-- verified as p_old_hash; the update only happens if the stored hash still
-- equals it (atomic compare-and-set). Returns {pw_changed_at, pwc} where pwc is
-- the whole-second Unix time to put in the new cookie.
-- Errors: P0002 'not_found' (missing/inactive user); 28P01 'wrong_password'
--         (stored hash differs from p_old_hash); 22023 hash_invalid.
-- ---------------------------------------------------------------------------
create or replace function public.fn_change_password(
  p_user_id  uuid,
  p_new_hash text,
  p_old_hash text default null
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_pw       timestamptz;
  v_username text;
begin
  if p_new_hash is null or length(p_new_hash) = 0 then
    raise exception 'hash_invalid' using errcode = '22023';
  end if;

  update public.users u
     set password_hash = p_new_hash, pw_changed_at = now()
   where u.id = p_user_id and u.active
     and (p_old_hash is null or u.password_hash = p_old_hash)
  returning u.pw_changed_at, u.username into v_pw, v_username;

  if not found then
    if exists (select 1 from public.users u where u.id = p_user_id and u.active) then
      raise exception 'wrong_password' using errcode = '28P01';
    end if;
    raise exception 'not_found' using errcode = 'P0002', detail = 'user';
  end if;

  perform public.fn_log_activity(p_user_id, 'password_change', v_username, v_username, '{}'::jsonb);

  return jsonb_build_object('pw_changed_at', v_pw,
                            'pwc', floor(extract(epoch from v_pw))::bigint);
end $$;

-- ---------------------------------------------------------------------------
-- fn_security_report(): one row per table, sequence and function in schema
-- public (extension-owned functions excluded).
--   object_type        'table' | 'sequence' | 'function'
--   object_name        table/sequence name, or regprocedure text for functions
--   rls_enabled        relrowsecurity for tables, NULL otherwise
--   non_service_grants subset of {anon, authenticated} that hold ANY table
--                      privilege / sequence privilege / EXECUTE (effective, so
--                      PUBLIC grants are included)
-- Expected state: every table has rls_enabled = true and every row has
-- non_service_grants = '{}'.
-- ---------------------------------------------------------------------------
create or replace function public.fn_security_report()
returns table (
  object_type        text,
  object_name        text,
  rls_enabled        boolean,
  non_service_grants text[]
)
language sql
stable
security definer
set search_path = public, pg_temp
as $$
  select 'table'::text, c.relname::text, c.relrowsecurity,
         coalesce((select array_agg(r.rolname::text order by r.rolname)
                     from pg_roles r
                    where r.rolname in ('anon', 'authenticated')
                      and has_table_privilege(r.rolname, c.oid,
                          'SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER')), '{}'::text[])
    from pg_class c
    join pg_namespace n on n.oid = c.relnamespace
   where n.nspname = 'public' and c.relkind in ('r', 'p')
  union all
  select 'sequence'::text, c.relname::text, null::boolean,
         coalesce((select array_agg(r.rolname::text order by r.rolname)
                     from pg_roles r
                    where r.rolname in ('anon', 'authenticated')
                      and has_sequence_privilege(r.rolname, c.oid, 'USAGE,SELECT,UPDATE')), '{}'::text[])
    from pg_class c
    join pg_namespace n on n.oid = c.relnamespace
   where n.nspname = 'public' and c.relkind = 'S'
  union all
  select 'function'::text, p.oid::regprocedure::text, null::boolean,
         coalesce((select array_agg(r.rolname::text order by r.rolname)
                     from pg_roles r
                    where r.rolname in ('anon', 'authenticated')
                      and has_function_privilege(r.rolname, p.oid, 'EXECUTE')), '{}'::text[])
    from pg_proc p
    join pg_namespace n on n.oid = p.pronamespace
   where n.nspname = 'public' and p.prokind = 'f'
     and not exists (select 1 from pg_depend d where d.objid = p.oid and d.deptype = 'e')
  order by 1, 2
$$;

-- ---------------------------------------------------------------------------
-- fn_add_item(p_user_id, p_group_id, p_section, p_kind, p_label, p_optional)
-- Inserts a new item at the end of its siblings (non-deleted rows with the same
-- section and group_id): position = max(position)+1, or 0 when there are none.
-- Uses the same advisory lock as fn_reorder, so concurrent adds/reorders never
-- produce duplicate positions. The row write and the activity-log entry share
-- one transaction. p_group_id may be null (ungrouped item).
-- Returns {id, group_id, section, kind, label, optional, position, revision, data}.
-- Errors: 22023 label_invalid (trimmed length not 1..120) | section_invalid |
--         kind_invalid (not checkbox|vendor|barang|step);
--         P0002 'not_found' (group missing or deleted); 28000 'user_not_found'.
-- ---------------------------------------------------------------------------
create or replace function public.fn_add_item(
  p_user_id  uuid,
  p_group_id text,
  p_section  text,
  p_kind     text,
  p_label    text,
  p_optional boolean default false
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_label text := btrim(coalesce(p_label, ''));
  v_pos   integer;
  v_row   public.items%rowtype;
begin
  if length(v_label) < 1 or length(v_label) > 120 then
    raise exception 'label_invalid' using errcode = '22023';
  end if;
  if p_section is null or length(btrim(p_section)) = 0 then
    raise exception 'section_invalid' using errcode = '22023';
  end if;
  if p_kind is null or p_kind not in ('checkbox', 'vendor', 'barang', 'step') then
    raise exception 'kind_invalid' using errcode = '22023';
  end if;

  if not exists (select 1 from public.users u where u.id = p_user_id) then
    raise exception 'user_not_found' using errcode = '28000';
  end if;

  perform pg_advisory_xact_lock(hashtext('wc_reorder'));

  if p_group_id is not null and not exists (
       select 1 from public.groups g where g.id = p_group_id and g.deleted_at is null) then
    raise exception 'not_found' using errcode = 'P0002', detail = 'group';
  end if;

  select coalesce(max(i.position) + 1, 0) into v_pos
    from public.items i
   where i.section = p_section
     and i.group_id is not distinct from p_group_id
     and i.deleted_at is null;

  insert into public.items (id, group_id, section, kind, label, optional, position, updated_by)
  values ('i_' || replace(gen_random_uuid()::text, '-', ''), p_group_id, p_section, p_kind,
          v_label, coalesce(p_optional, false), v_pos, p_user_id)
  returning * into v_row;

  perform public.fn_log_activity(p_user_id, 'add', v_row.id, v_row.label,
    jsonb_build_object('kind', 'item', 'item_kind', v_row.kind, 'section', v_row.section,
                       'group_id', v_row.group_id));

  return jsonb_build_object('id', v_row.id, 'group_id', v_row.group_id, 'section', v_row.section,
    'kind', v_row.kind, 'label', v_row.label, 'optional', v_row.optional,
    'position', v_row.position, 'revision', v_row.revision, 'data', v_row.data);
end $$;

-- ---------------------------------------------------------------------------
-- fn_add_group(p_user_id, p_section, p_label)
-- Inserts a group at the end of its section (position = max+1 of non-deleted
-- groups in the section, or 0). Same advisory lock as fn_reorder. Row write and
-- activity-log entry are atomic. Returns {id, section, label, position}.
-- Errors: 22023 label_invalid | section_invalid; 28000 'user_not_found'.
-- ---------------------------------------------------------------------------
create or replace function public.fn_add_group(
  p_user_id uuid,
  p_section text,
  p_label   text
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_label text := btrim(coalesce(p_label, ''));
  v_pos   integer;
  v_row   public.groups%rowtype;
begin
  if length(v_label) < 1 or length(v_label) > 120 then
    raise exception 'label_invalid' using errcode = '22023';
  end if;
  if p_section is null or length(btrim(p_section)) = 0 then
    raise exception 'section_invalid' using errcode = '22023';
  end if;

  if not exists (select 1 from public.users u where u.id = p_user_id) then
    raise exception 'user_not_found' using errcode = '28000';
  end if;

  perform pg_advisory_xact_lock(hashtext('wc_reorder'));

  select coalesce(max(g.position) + 1, 0) into v_pos
    from public.groups g
   where g.section = p_section and g.deleted_at is null;

  insert into public.groups (id, section, label, position, updated_by)
  values ('g_' || replace(gen_random_uuid()::text, '-', ''), p_section, v_label, v_pos, p_user_id)
  returning * into v_row;

  perform public.fn_log_activity(p_user_id, 'add', v_row.id, v_row.label,
    jsonb_build_object('kind', 'group', 'section', v_row.section));

  return jsonb_build_object('id', v_row.id, 'section', v_row.section,
    'label', v_row.label, 'position', v_row.position);
end $$;

-- ---------------------------------------------------------------------------
-- fn_rename(p_user_id, p_kind 'item'|'group', p_id, p_label, p_optional)
-- Changes the label (trimmed, 1..120). p_optional applies to items only
-- (null = unchanged; ignored for groups). id, position and data are untouched.
-- Logs action 'rename' with {kind, old, new} (plus optional old/new for an item
-- whose flag changed). Returns {kind, id, label, optional} (optional is null
-- for groups).
-- Errors: 22023 kind_invalid | label_invalid; P0002 'not_found' (unknown or
--         deleted); 28000 'user_not_found'.
-- ---------------------------------------------------------------------------
create or replace function public.fn_rename(
  p_user_id  uuid,
  p_kind     text,
  p_id       text,
  p_label    text,
  p_optional boolean default null
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_label   text := btrim(coalesce(p_label, ''));
  v_old     text;
  v_old_opt boolean;
  v_new_opt boolean;
  v_details jsonb;
begin
  if p_kind is null or p_kind not in ('item', 'group') then
    raise exception 'kind_invalid' using errcode = '22023';
  end if;
  if length(v_label) < 1 or length(v_label) > 120 then
    raise exception 'label_invalid' using errcode = '22023';
  end if;

  if not exists (select 1 from public.users u where u.id = p_user_id) then
    raise exception 'user_not_found' using errcode = '28000';
  end if;

  if p_kind = 'item' then
    select i.label, i.optional into v_old, v_old_opt
      from public.items i where i.id = p_id and i.deleted_at is null for update;
    if not found then
      raise exception 'not_found' using errcode = 'P0002', detail = 'item';
    end if;
    v_new_opt := coalesce(p_optional, v_old_opt);
    update public.items set label = v_label, optional = v_new_opt, updated_by = p_user_id
     where id = p_id;
    v_details := jsonb_build_object('kind', 'item', 'old', v_old, 'new', v_label);
    if v_new_opt is distinct from v_old_opt then
      v_details := v_details || jsonb_build_object('optional_old', v_old_opt, 'optional_new', v_new_opt);
    end if;
  else
    select g.label into v_old
      from public.groups g where g.id = p_id and g.deleted_at is null for update;
    if not found then
      raise exception 'not_found' using errcode = 'P0002', detail = 'group';
    end if;
    update public.groups set label = v_label, updated_by = p_user_id where id = p_id;
    v_details := jsonb_build_object('kind', 'group', 'old', v_old, 'new', v_label);
  end if;

  perform public.fn_log_activity(p_user_id, 'rename', p_id, v_label, v_details);

  return jsonb_build_object('kind', p_kind, 'id', p_id, 'label', v_label, 'optional', v_new_opt);
end $$;

-- ===== Privileges for every function (new functions default to PUBLIC) =====
revoke all on function public.fn_log_activity(uuid, text, text, text, jsonb)        from public, anon, authenticated;
revoke all on function public.fn_legacy_candidates(text, text, integer)            from public, anon, authenticated;
revoke all on function public.fn_save_item(uuid, text, integer, jsonb)             from public, anon, authenticated;
revoke all on function public.fn_migrate_v1(jsonb, jsonb, boolean, uuid, text)    from public, anon, authenticated;
revoke all on function public.fn_reorder(uuid, text, text, text)                   from public, anon, authenticated;
revoke all on function public.fn_soft_delete(uuid, text, text)                     from public, anon, authenticated;
revoke all on function public.fn_restore(uuid, text, text)                         from public, anon, authenticated;
revoke all on function public.fn_save_settings(uuid, jsonb)                        from public, anon, authenticated;
revoke all on function public.fn_create_user(text, text, text, text, uuid)         from public, anon, authenticated;
revoke all on function public.fn_user_action(uuid, text, text, text, text)         from public, anon, authenticated;
revoke all on function public.fn_change_password(uuid, text, text)                 from public, anon, authenticated;
revoke all on function public.fn_security_report()                                 from public, anon, authenticated;
revoke all on function public.fn_add_item(uuid, text, text, text, text, boolean)   from public, anon, authenticated;
revoke all on function public.fn_add_group(uuid, text, text)                       from public, anon, authenticated;
revoke all on function public.fn_rename(uuid, text, text, text, boolean)           from public, anon, authenticated;

grant execute on function public.fn_log_activity(uuid, text, text, text, jsonb)        to service_role;
grant execute on function public.fn_legacy_candidates(text, text, integer)            to service_role;
grant execute on function public.fn_save_item(uuid, text, integer, jsonb)             to service_role;
grant execute on function public.fn_migrate_v1(jsonb, jsonb, boolean, uuid, text)    to service_role;
grant execute on function public.fn_reorder(uuid, text, text, text)                   to service_role;
grant execute on function public.fn_soft_delete(uuid, text, text)                     to service_role;
grant execute on function public.fn_restore(uuid, text, text)                         to service_role;
grant execute on function public.fn_save_settings(uuid, jsonb)                        to service_role;
grant execute on function public.fn_create_user(text, text, text, text, uuid)         to service_role;
grant execute on function public.fn_user_action(uuid, text, text, text, text)         to service_role;
grant execute on function public.fn_change_password(uuid, text, text)                 to service_role;
grant execute on function public.fn_security_report()                                 to service_role;
grant execute on function public.fn_add_item(uuid, text, text, text, text, boolean)   to service_role;
grant execute on function public.fn_add_group(uuid, text, text)                       to service_role;
grant execute on function public.fn_rename(uuid, text, text, text, boolean)           to service_role;

commit;

-- ============================================================================
-- v2 Phase 2: verbatim copy of supabase/migrations/003_v2_phase2.sql
-- ============================================================================
-- Wedding Checklist v2, Phase 2 migration: receipts (attachments) and moving items between groups.
-- Paste into Supabase: SQL Editor > New query. Safe to re-run (idempotent).
-- Requires 002_v2_phase1.sql. Never drops or alters existing data.
-- Error convention is the same as 002 (P0002 not_found -> 404, 22023 invalid -> 400, 23514 -> 409, 28000 -> 401).

begin;

-- ===== attachments: receipt images stored in the private Storage bucket "receipts" =====
create table if not exists public.attachments (
  id         text primary key,                       -- 'a_' + hex
  item_id    text not null references public.items(id) on delete cascade,
  path       text not null unique,                   -- <item_id>/<random>.jpg inside bucket "receipts"
  name       text not null check (length(name) between 1 and 255),
  size       integer not null check (size > 0),
  mime       text not null check (mime in ('image/jpeg', 'image/png')),
  created_by uuid references public.users(id) on delete set null,
  created_at timestamptz not null default now()
);
create index if not exists attachments_item_idx on public.attachments (item_id);

alter table public.attachments enable row level security;
grant select, insert, update, delete on table public.attachments to service_role;
revoke all on table public.attachments from anon, authenticated;

-- ---------------------------------------------------------------------------
-- fn_move_item(p_user_id, p_item_id, p_group_id)
-- Moves a non-deleted item into another non-deleted group of the SAME section, at the end.
-- Only group_id and position change; id, data and revision stay. Same group = no-op.
-- Returns {id, group_id, position}.
-- ---------------------------------------------------------------------------
create or replace function public.fn_move_item(
  p_user_id  uuid,
  p_item_id  text,
  p_group_id text
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_item  public.items%rowtype;
  v_from  text;
  v_to    text;
  v_sect  text;
  v_pos   integer;
begin
  if not exists (select 1 from public.users u where u.id = p_user_id) then
    raise exception 'user_not_found' using errcode = '28000';
  end if;
  perform pg_advisory_xact_lock(hashtext('wc_reorder'));

  select * into v_item from public.items where id = p_item_id and deleted_at is null for update;
  if not found then
    raise exception 'not_found' using errcode = 'P0002', detail = 'item';
  end if;
  select g.section, g.label into v_sect, v_to from public.groups g
   where g.id = p_group_id and g.deleted_at is null;
  if not found then
    raise exception 'not_found' using errcode = 'P0002', detail = 'group';
  end if;
  if v_sect <> v_item.section then
    raise exception 'group_invalid' using errcode = '22023';
  end if;
  if v_item.group_id is not distinct from p_group_id then
    return jsonb_build_object('id', v_item.id, 'group_id', v_item.group_id, 'position', v_item.position);
  end if;

  select g.label into v_from from public.groups g where g.id = v_item.group_id;
  select coalesce(max(i.position) + 1, 0) into v_pos from public.items i
   where i.group_id = p_group_id and i.deleted_at is null;

  update public.items set group_id = p_group_id, position = v_pos, updated_by = p_user_id where id = p_item_id;
  perform public.fn_log_activity(p_user_id, 'move', p_item_id, v_item.label,
    jsonb_build_object('from', v_from, 'to', v_to));
  return jsonb_build_object('id', p_item_id, 'group_id', p_group_id, 'position', v_pos);
end $$;

-- ---------------------------------------------------------------------------
-- fn_add_attachment: record an uploaded receipt (object already stored by PHP) and log it.
-- Max 20 receipts per item -> 23514 'attachment_limit'. Returns the new row.
-- ---------------------------------------------------------------------------
create or replace function public.fn_add_attachment(
  p_user_id uuid,
  p_item_id text,
  p_path    text,
  p_name    text,
  p_size    integer,
  p_mime    text
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_label text;
  v_id    text := 'a_' || replace(gen_random_uuid()::text, '-', '');
begin
  if not exists (select 1 from public.users u where u.id = p_user_id) then
    raise exception 'user_not_found' using errcode = '28000';
  end if;
  select i.label into v_label from public.items i where i.id = p_item_id and i.deleted_at is null for update;
  if not found then
    raise exception 'not_found' using errcode = 'P0002', detail = 'item';
  end if;
  if (select count(*) from public.attachments a where a.item_id = p_item_id) >= 20 then
    raise exception 'attachment_limit' using errcode = '23514';
  end if;
  insert into public.attachments (id, item_id, path, name, size, mime, created_by)
  values (v_id, p_item_id, p_path, p_name, p_size, p_mime, p_user_id);
  perform public.fn_log_activity(p_user_id, 'receipt_add', p_item_id, v_label,
    jsonb_build_object('attachment_id', v_id, 'name', p_name));
  return (select to_jsonb(a) from public.attachments a where a.id = v_id);
end $$;

-- ---------------------------------------------------------------------------
-- fn_delete_attachment: delete the row (PHP has already removed the object) and log it.
-- Returns {id, item_id, path}. Unknown id -> P0002.
-- ---------------------------------------------------------------------------
create or replace function public.fn_delete_attachment(
  p_user_id uuid,
  p_id      text
) returns jsonb
language plpgsql
security definer
set search_path = public, pg_temp
as $$
declare
  v_row   public.attachments%rowtype;
  v_label text;
begin
  if not exists (select 1 from public.users u where u.id = p_user_id) then
    raise exception 'user_not_found' using errcode = '28000';
  end if;
  delete from public.attachments where id = p_id returning * into v_row;
  if not found then
    raise exception 'not_found' using errcode = 'P0002', detail = 'attachment';
  end if;
  select i.label into v_label from public.items i where i.id = v_row.item_id;
  perform public.fn_log_activity(p_user_id, 'receipt_delete', v_row.item_id, v_label,
    jsonb_build_object('attachment_id', v_row.id, 'name', v_row.name));
  return jsonb_build_object('id', v_row.id, 'item_id', v_row.item_id, 'path', v_row.path);
end $$;

-- ===== Privileges: service_role only =====
revoke all on function public.fn_move_item(uuid, text, text)                              from public, anon, authenticated;
revoke all on function public.fn_add_attachment(uuid, text, text, text, integer, text)    from public, anon, authenticated;
revoke all on function public.fn_delete_attachment(uuid, text)                            from public, anon, authenticated;
grant execute on function public.fn_move_item(uuid, text, text)                           to service_role;
grant execute on function public.fn_add_attachment(uuid, text, text, text, integer, text) to service_role;
grant execute on function public.fn_delete_attachment(uuid, text)                         to service_role;

-- Supabase helper exposed to API roles by default; the app never uses it.
do $$ begin
  if exists (select 1 from pg_proc p join pg_namespace n on n.oid = p.pronamespace
             where n.nspname = 'public' and p.proname = 'rls_auto_enable') then
    execute 'revoke execute on function public.rls_auto_enable() from anon, authenticated';
  end if;
end $$;

commit;

notify pgrst, 'reload schema';

