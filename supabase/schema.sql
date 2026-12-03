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
