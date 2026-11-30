-- Eagle – server schema (Supabase / Postgres)
-- Keeps the same data shape as the HTML app: one row per localStorage key (fx_*),
-- the value is the exact JSON string the app writes. Permissions are enforced here
-- (RLS + security definer functions), not in the browser.

-- ───────────── users ─────────────
create table public.profiles (
  id         uuid primary key references auth.users(id) on delete cascade,
  name       text not null,
  username   text not null unique,
  role       text not null default 'user' check (role in ('admin','user')),
  pages      text[] not null default '{}',
  active     boolean not null default true,
  created_at timestamptz not null default now()
);
alter table public.profiles enable row level security;

create or replace function public.is_admin() returns boolean
language sql stable security definer set search_path = '' as $$
  select exists(select 1 from public.profiles p
                where p.id = (select auth.uid()) and p.active and p.role = 'admin');
$$;

create or replace function public.has_any_page(want text[]) returns boolean
language sql stable security definer set search_path = '' as $$
  select exists(select 1 from public.profiles p
                where p.id = (select auth.uid()) and p.active
                  and (p.role = 'admin' or p.pages && want));
$$;

create or replace function public.is_active() returns boolean
language sql stable security definer set search_path = '' as $$
  select exists(select 1 from public.profiles p where p.id = (select auth.uid()) and p.active);
$$;

create policy profiles_select on public.profiles for select to authenticated
  using (id = (select auth.uid()) or (select public.is_admin()));
-- no insert/update/delete policies: users are managed by the admin-users Edge Function (service role)

-- true while no account exists yet → the app shows "create owner account"
create or replace function public.eagle_needs_setup() returns boolean
language sql stable security definer set search_path = '' as $$
  select not exists(select 1 from public.profiles);
$$;

-- ───────────── which page may read / write which key ─────────────
-- '{*}' = any active user, '{}' = admin only
create or replace function public.key_readers(k text) returns text[]
language sql immutable set search_path = '' as $$
  select case
    when k in ('fx_rows','fx_types') then array['suppliers','inventory','cutting','supaccts','accessories','printing']
    when k in ('fx_accessories','fx_accessories_t') then array['accessories','supaccts']
    when k in ('fx_printing','fx_printing_t') then array['printing','supaccts']
    when k = 'fx_ex'  then array['expenses']
    when k = 'fx_cl'  then array['clients','inventory','supaccts','cutting']
    when k = 'fx_cut' then array['cutting','inventory','clients']
    when k = 'fx_cp'  then array['clients']          -- price auto-fill in invoices
    when k = 'fx_sp'  then array['supaccts']
    when k = 'fx_set' then array['*']
    else array[]::text[] end;
$$;

create or replace function public.key_writers(k text) returns text[]
language sql immutable set search_path = '' as $$
  select case
    when k in ('fx_rows','fx_types') then array['suppliers']
    when k in ('fx_accessories','fx_accessories_t') then array['accessories']
    when k in ('fx_printing','fx_printing_t') then array['printing']
    when k = 'fx_ex'  then array['expenses']
    when k = 'fx_cl'  then array['clients']
    when k = 'fx_cut' then array['cutting']
    when k = 'fx_sp'  then array['supaccts']
    when k = 'fx_set' then array['inventory']
    else array[]::text[] end;   -- fx_cp and anything else: admin only
$$;

create or replace function public.can_read_key(k text) returns boolean
language sql stable set search_path = '' as $$
  select public.is_admin()
      or (public.key_readers(k) = array['*'] and public.is_active())
      or public.has_any_page(public.key_readers(k));
$$;

create or replace function public.can_write_key(k text) returns boolean
language sql stable set search_path = '' as $$
  select public.is_admin() or public.has_any_page(public.key_writers(k));
$$;

-- ───────────── data ─────────────
create table public.kv (
  key        text primary key check (key like 'fx\_%'),
  value      text not null,
  version    integer not null default 1,
  updated_at timestamptz not null default now(),
  updated_by uuid references auth.users(id) on delete set null
);
alter table public.kv enable row level security;
create policy kv_select on public.kv for select to authenticated using ((select public.can_read_key(key)));

-- small table that mirrors key versions; published to Realtime so other devices know what changed
create table public.kv_ver (
  key     text primary key,
  version integer not null,
  by_name text
);
alter table public.kv_ver enable row level security;
create policy kv_ver_select on public.kv_ver for select to authenticated using ((select public.can_read_key(key)));

-- server-side audit: who saved which key, when (identity and time come from the server)
create table public.kv_audit (
  id      bigint generated always as identity primary key,
  at      timestamptz not null default now(),
  user_id uuid,
  user_name text,
  key     text not null,
  version integer not null,
  bytes   integer not null
);
alter table public.kv_audit enable row level security;
create policy kv_audit_select on public.kv_audit for select to authenticated using ((select public.is_admin()));
create index kv_audit_at on public.kv_audit (at desc);

-- the only write path. p_base = version the client last saw; null = force (admin restore only)
create or replace function public.kv_put(p_key text, p_value text, p_base integer)
returns integer language plpgsql security definer set search_path = '' as $$
declare cur integer; nv integer; nm text;
begin
  if not public.can_write_key(p_key) then
    raise exception 'forbidden' using errcode = '42501';
  end if;
  if p_base is null and not public.is_admin() then
    raise exception 'forbidden' using errcode = '42501';
  end if;
  select version into cur from public.kv where key = p_key for update;
  if p_base is not null and coalesce(cur, 0) <> p_base then
    raise exception 'conflict' using errcode = 'P0001', detail = coalesce(cur, 0)::text;
  end if;
  nv := coalesce(cur, 0) + 1;
  select name into nm from public.profiles where id = auth.uid();
  insert into public.kv as t (key, value, version, updated_at, updated_by)
       values (p_key, p_value, nv, now(), auth.uid())
  on conflict (key) do update set value = excluded.value, version = excluded.version,
       updated_at = excluded.updated_at, updated_by = excluded.updated_by;
  insert into public.kv_ver (key, version, by_name) values (p_key, nv, nm)
  on conflict (key) do update set version = excluded.version, by_name = excluded.by_name;
  insert into public.kv_audit (user_id, user_name, key, version, bytes)
       values (auth.uid(), nm, p_key, nv, length(p_value));
  return nv;
end $$;

-- ───────────── human-readable operations log (replaces fx_log) ─────────────
create table public.oplog (
  id        bigint generated always as identity primary key,
  at        timestamptz not null default now(),
  user_id   uuid default auth.uid(),
  user_name text,
  w text, a text, n integer, d text
);
alter table public.oplog enable row level security;
create policy oplog_insert on public.oplog for insert to authenticated
  with check (user_id = (select auth.uid()) and (select public.is_active()));
create policy oplog_select on public.oplog for select to authenticated using ((select public.is_admin()));
create index oplog_at on public.oplog (at desc);

create or replace function public.oplog_stamp() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  new.at := now();
  new.user_id := auth.uid();
  select name into new.user_name from public.profiles where id = auth.uid();
  return new;
end $$;
create trigger oplog_stamp before insert on public.oplog for each row execute function public.oplog_stamp();

-- ───────────── daily automatic backups (kept 30 days) ─────────────
create table public.kv_backups (
  id       bigint generated always as identity primary key,
  taken_at timestamptz not null default now(),
  data     jsonb not null
);
alter table public.kv_backups enable row level security;
create policy kv_backups_select on public.kv_backups for select to authenticated using ((select public.is_admin()));

create or replace function public.eagle_backup() returns void
language sql security definer set search_path = '' as $$
  insert into public.kv_backups (data)
    select coalesce(jsonb_object_agg(key, value), '{}'::jsonb) from public.kv;
  delete from public.kv_backups where taken_at < now() - interval '30 days';
$$;

-- ───────────── grants ─────────────
revoke execute on function public.kv_put(text, text, integer) from public, anon;
grant  execute on function public.kv_put(text, text, integer) to authenticated;
revoke execute on function public.eagle_backup() from public, anon, authenticated;
grant  execute on function public.eagle_needs_setup() to anon, authenticated;

alter publication supabase_realtime add table public.kv_ver;
