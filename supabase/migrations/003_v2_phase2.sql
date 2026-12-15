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
