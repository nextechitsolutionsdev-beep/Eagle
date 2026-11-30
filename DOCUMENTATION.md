# Eagle – Factory Management System: Developer Documentation

> **Status (2026-11-30):** the system runs on **MySQL (MariaDB) + a PHP API (`api.php`)** in Docker on the owner's Hostinger KVM server, managed with **Dokploy**, next to another system. **Staging is deployed and running** (Dokploy app `eagle-staging`, DB `eagle-staging-db`, branch `staging`). **Production is not created yet.** Deployment steps: **`DEPLOY.md`**. Environments, workflow and deploy lessons: the top of **`CLAUDE.md`**.
>
> **To continue working with Claude:** open this folder in Claude Code. It reads `CLAUDE.md` by itself. Then tell it "Read DOCUMENTATION.md first".
> The Supabase version is kept in `legacy/supabase/` for reference only. The PDF in `legacy/` describes the older version without a server.

---

## 1. The idea in one line
A management system for a clothing factory called **Eagle**. It turns the paper ledgers into electronic ledgers that are linked to each other: suppliers → inventory → cutting → invoices → expenses → profits.
The interface is fully Arabic (RTL), numbers are in English, and it is designed to work on a phone.

## 2. The files

```
Eagle/
├── index.html                ← the whole front end (one file: HTML + CSS + JS)
├── api.php                   ← the whole back end (one file: PHP 8 + PDO MySQL)
├── DEPLOY.md                 ← step-by-step deploy on Dokploy (Arabic)
├── Dockerfile                ← the container: Alpine + nginx + PHP-FPM ondemand
├── docker/                   ← nginx.conf, php-fpm.conf, php.ini, start.sh, migrate.php
├── CLAUDE.md                 ← summary + rules that Claude Code reads automatically
├── DOCUMENTATION.md          ← this file
├── .claude/launch.json       ← local preview: php -S 127.0.0.1:5510
├── mysql/
│   ├── schema.sql            ← all tables (applied once)
│   └── eagle-config.sample.php ← DB settings file (only without Docker, for local dev)
└── legacy/
    ├── supabase/             ← the previous Supabase back end (not used)
    ├── suppliers2.html       ← the first version (localStorage only)
    └── Eagle – توثيق نظام إدارة المصنع.pdf
```

In the container, the web folder `/app/public` holds **only `index.html` and `api.php`**. The DB settings come from Dokploy environment variables (`EAGLE_DB_HOST`, `EAGLE_DB_PORT`, `EAGLE_DB_NAME`, `EAGLE_DB_USER`, `EAGLE_DB_PASS`). On every start, `docker/migrate.php` waits for the database, applies `schema.sql` (safe to repeat), then each new `mysql/0NN_*.sql` once.

## 3. Why PHP + MySQL (and not Node)
The server is shared with another system, so the goal was the lowest resource use:
- **PHP-FPM `ondemand`:** no process runs while nobody uses the system. A request starts one (~20MB), and it exits after 10s idle. Node would keep a process (~50–80MB) running all the time.
- **No Realtime server:** open pages ask "what changed?" every 10s, only while the page is visible. It's one tiny query on a table of ~12 rows.
- **No cron:** the daily backup is taken by the first page open after 03:00 Cairo time.
- nginx gzips the page and the JSON replies. The whole container idles at ~10–15MB of RAM.
- Behind Dokploy's proxy, the login lock-out uses the client IP from `X-Forwarded-For`, so one person's failed logins don't lock everyone out.

## 4. Architecture

### 4.1 The page (`index.html`)
- Plain JavaScript (ES5), no framework, no build.
- Each ledger has a `xxBuild()` (runs once) and an `xxRender()` (runs every time the page opens). Events are wired by delegation on the `section`.
- The router uses `location.hash` (`#suppliers`, `#clients`, ...), and `route()` checks permissions.
- All the main code is inside `__main()`. It only runs **after** the data has been downloaded from the server.
- External libraries: `jsPDF 2.5.1` and `html2canvas 1.4.1` (cdnjs), used for invoice PDFs. (The Supabase library is gone.)

### 4.2 Talking to the server
Every call goes through `window.__api(action, body)` in the last `<script>`:
- `POST api.php?a=<action>` with a JSON body, and the header `X-Eagle-Token: <token>`.
- The token is kept in localStorage as `eagle_tok`.
- It resolves with `data`. Otherwise it rejects with `Error(code)`, where `e.code` is the server's error code, or `'network'` when the server can't be reached (or answers 5xx without JSON).

### 4.3 Storage: same data shape as before
The app still reads and writes **localStorage** with the same keys (`fx_rows`, `fx_cl`, ...). localStorage is a **cache**; the source of truth is the `kv` table in MySQL:

```
open page ─► token? ─no─► needs_setup → login / "create owner" screen
               │yes
               ▼
        me  ─► 401 (expired / stopped / deleted) ─► wipe device data + login screen
               │ok            └─ no network ─► open with the last copy on the device
               ▼
        kv_all: download every key the user may read → localStorage
               │
               ▼
        __main() runs as usual against localStorage
               │
  save(k,v) ───┼─► localStorage + __sync(k)
               ▼
        after 1.2s: kv_put(key, value, base_version)
               ├─ OK          → store the new version
               ├─ conflict    → reject + "someone else edited, refresh the page"
               ├─ forbidden   → reject + "you don't have permission"
               └─ no internet → stays in eagle_dirty and is resent automatically
        every 10s (page visible): ver → "So-and-so edited X, refresh the page"
```

- **Concurrency (optimistic locking):** every key has a `version`. The browser sends the version its data is based on. If someone saved after it, `kv_put` returns `409 conflict` and the browser stops sending that key until the page is refreshed. **Nobody's work is overwritten silently.** Two first saves of a brand-new key at the same moment are also caught (only one wins).
- **Change notices:** `ver` returns `[key, version, editor name]` for the readable keys. If a version is newer than the page's copy, a banner appears. If you come back to a tab that was in the background and you have no unsaved edits, it reloads itself.
- **Working without internet:** same as before (`eagle_me` + `fx_*` + `eagle_dirty`).
- **Moving old data:** same as before (upload prompt on first admin login + JSON restore on the backup page).

### 4.4 localStorage keys

| Key | Contents |
|---|---|
| `fx_rows`, `fx_types` | supplier rows `{d,s,unit,type,qty,price,total,notes}` + list of fabric types |
| `fx_accessories`, `fx_accessories_t` | `{d,sup,mdl,type,price,qty,total,notes}` + types |
| `fx_printing`, `fx_printing_t` | same shape |
| `fx_ex` | `{m, w:[wages], p:[workplace expenses], emps:{}, arch:[closed months], pt}` |
| `fx_cl` | `{inv, pay, ret, stock, cust, pcs, mt, next:1000, co}`: invoices, payments, returns, manual stock |
| `fx_cut` | `{rows:[{d,x,m,pc,f,cu,cl,cc:[{c,q}],q,p,mt,u,t}], colors}` (`x=1` = external) |
| `fx_cp` | `{model: {ex, mg}}`: extra costs and margin |
| `fx_sp` | supplier payments `{s,d,amt,m,note}` |
| `fx_set` | stock alert settings `{lf, lp}` |
| `eagle_tok` | login token (not synced) |
| `eagle_ver`, `eagle_dirty`, `eagle_me` | sync bookkeeping (not synced) |

## 5. The database (`mysql/schema.sql`)
All times are stored in **UTC**, and the API returns them as ISO strings ending in `Z`.

| Table | Purpose |
|---|---|
| `users` | name, username, `pw_hash` (bcrypt), role (`admin`/`user`), `pages` (JSON array), active |
| `sessions` | login sessions: only the **SHA-256 of the token** is stored. 30 days, sliding. Deleted when the user is stopped, deleted, or has their password reset |
| `login_fails` | failed logins per IP: 10 failures → locked for 15 minutes |
| `kv` | one row per `fx_*` key: `value` (JSON text), `version`, `by_name` (last editor) |
| `kv_audit` | technical log of every save: who, when, key, version, size |
| `oplog` | readable operations log. The name and time are set by the server |
| `kv_backups` | one full snapshot per day (`day` is unique), kept 30 days |

The MySQL user `eagle` only gets `SELECT, INSERT, UPDATE, DELETE` on database `eagle`.

## 6. The API (`api.php`)
**All permission checks are in PHP.** The browser never talks to MySQL.

### 6.1 Who may read and write which key
Defined in `key_readers($k)` / `key_writers($k)` at the top of `api.php`. The admin can do everything.

| Key | Edited by (page) | Read by (page) |
|---|---|---|
| `fx_rows`, `fx_types` | suppliers | suppliers, inventory, cutting, supaccts, accessories, printing |
| `fx_accessories(_t)` | accessories | accessories, supaccts |
| `fx_printing(_t)` | printing | printing, supaccts |
| `fx_ex` | expenses | expenses |
| `fx_cl` | clients | clients, inventory, supaccts, cutting |
| `fx_cut` | cutting | cutting, inventory, clients |
| `fx_cp` | admin only | admin + clients (so the price fills in automatically on invoices) |
| `fx_sp` | supaccts | supaccts |
| `fx_set` | inventory | any active user |

### 6.2 Actions

| Action | Who | Body → data |
|---|---|---|
| `needs_setup` | anyone | → `true` while no user exists |
| `setup` | anyone, only while no user exists | `name, username, password` → `{token}` (creates the owner as admin) |
| `login` | anyone | `username, password` → `{token}` |
| `me` | signed in | → profile. Also takes the daily backup if it's due |
| `logout` | signed in | ends this session |
| `change_pw` | signed in | `old, new` (signs out the user's other devices) |
| `kv_all` | signed in | → `[{key,value,version}]` (readable keys only) |
| `ver` | signed in | → `[[key, version, by_name]]` (readable keys only) |
| `kv_put` | per 6.1 | `key, value, base` → new version. `base: null` = force write (admin only, for restores) |
| `log_add` | signed in | `w, a, n, d` |
| `log_list` | admin | → `{log: last 1500, audit: last 100}` |
| `backups_list` / `backup_get` | admin | → `[{id,taken_at}]` / `{taken_at, data}` |
| `users_list` | admin | → profiles |
| `user_create` / `user_update` / `user_reset` / `user_delete` | admin | same fields as before |

- Error codes: `unauthorized`, `stopped`, `forbidden`, `conflict`, `bad_login`, `locked`, `wrong_password`, `bad_username`, `short_password`, `username_taken`, `last_admin`, `self`, `not_found`, `bad_key`, `too_big`, `server_error`. The page translates them in `errAr()`.
- Usernames are `[a-z0-9._-]`, 2 to 40 characters. Passwords are at least 6 characters.
- The API always prevents the system from being left without an active admin.
- CLI: `php api.php backup` takes today's backup right away (optional).

## 7. What the system has (ledgers and features)
Unchanged by the move:

1. **Suppliers ledger (raw materials)** `#suppliers`: goes into inventory automatically.
2. **Inventory** `#inventory`: raw materials (in − cut = available, average price, stock value), finished products per piece/model/colour, and stock alerts.
3. **Accessories / printing** `#accessories` `#printing`: the model field spreads the cost across models.
4. **Expenses** `#expenses`: wages with advances and deductions, an employee report, workplace expenses, and closing the month.
5. **Clients ledger** `#clients`: invoices starting at 1000 with discounts, printed Arabic invoice + PDF + WhatsApp, trader accounts (FIFO), payments, returns, and account statements.
6. **Cutting** `#cutting`: internal cuts deduct fabric and add pieces by colour; external cuts become income.
7. **Cost per piece** `#costs` (owner only).
8. **Supplier accounts** `#supaccts`.
9. **Profits** `#accounts` (owner only).
10. **Administration:** users and permissions, backup (JSON + CSV + server copies), operations log, dashboard.

## 8. Tests done for the MySQL version (2026-11-30)
Against a throwaway MySQL 8.4 on the developer's machine. It was deleted afterwards.

**API script (37 checks, all passed):**
- setup (only once) and login, including a wrong password and the lockout after 10 failures;
- per-page read/write permissions, admin-only `fx_cp`, and a force write refused for non-admins;
- version conflict, and 4 first saves of the same new key at once (exactly 1 wins);
- the users, log and backups endpoints are admin only;
- change password, stop a user (their session dies, and they can't log in), last-admin protection, can't delete yourself, reset, delete;
- logout.

**In the browser:**
- create the owner, add a supplier row, and check that it reached MySQL with the log and the audit;
- an edit from another session shows the notice within 10s;
- a stale save shows the conflict message;
- the users, log and backup pages load;
- logout wipes the device;
- no console errors besides the expected 409.

**Not tested yet:**
- building the Docker image and running it on Dokploy (no Docker on the dev machine);
- PDF, WhatsApp and printing on phones;
- a full journey through every ledger.

## 9. How to run it locally
You need PHP 8 with `pdo_mysql`, plus any MySQL/MariaDB.
```bash
mysql -u root -p -e "CREATE DATABASE eagle CHARACTER SET utf8mb4"
mysql -u root -p eagle < mysql/schema.sql
# settings: either env vars EAGLE_DB_HOST/PORT/NAME/USER/PASS, or eagle-config.php one folder ABOVE Eagle/
php docker/migrate.php mysql     # creates/updates the tables (needs the env vars)
php -S 127.0.0.1:5510
# open http://127.0.0.1:5510/index.html
```
To test two users at the same time, open `localhost:5510` and `127.0.0.1:5510` (each has its own localStorage).

## 10. Known limits
1. **Each ledger is saved as one block.** Two people editing the **same** ledger at the same time means the second has to refresh and redo their action. Nothing is lost.
2. **Size:** all invoices live in one key (`fx_cl`). With thousands of invoices, saving and loading get slower.
3. **The invoice number** (`next`) lives inside `fx_cl`. It's protected by the version check, but it isn't a standalone sequence.
4. **Read permissions are wider than edit permissions** (see 6.1).
5. **Before the owner account is created**, anyone who opens the link can create it. Create it right after upload.
6. **Admin forgot their password:** another admin resets it. If no other admin exists, set a new hash in MySQL:
   `php -r 'echo password_hash("NEW", PASSWORD_DEFAULT);'` → `UPDATE users SET pw_hash='…' WHERE username='…';`
7. **Change notices arrive up to 10s late** (polling instead of a live connection).
8. Fabric by the kilo vs cutting by the metre: there is no conversion.
9. Old rows without a date don't show up in the period filter.

## 11. What's left (by priority)

### 11.1 Needed before employees use it
1. ~~Deploy staging on Dokploy~~ (done 2026-11-30). Finish testing it, then merge `staging` → `main` and create production (`eagle-prod` + `eagle-db`, real domain + HTTPS) following `DEPLOY.md` §6.
2. **Create the owner account straight after each deploy** (staging and production each have their own users).
3. **Move the old data** with the backup file from the old version.
4. **Full test** of every ledger on the employees' phones, especially PDF, WhatsApp and printing.
5. A weekly **off-server copy** of the database (`mysqldump eagle > eagle.sql`, downloaded somewhere else), because the daily backups live on the same server.

### 11.2 Medium priority
1. **Split the big data into rows:** `fx_cl` → `invoices`, `payments`, `returns`, `stock`, and `fx_cut` → `cuts`, so two people can work on the same ledger. Move the invoice number to its own counter.
2. **Finer permissions:** "view only" + add/edit/delete per ledger.
3. **Restore a server copy directly** from the backup page.
4. Fabric unit conversion, more precise profit reports.

### 11.3 Extra ideas
Production and attendance ledgers, debt ageing, photos of supplier invoices, barcodes, automatic WhatsApp.

## 12. Rules for working on the code
- `index.html` and `api.php` are the only sources. Keep ES5 in the page and plain PHP in the API, with no framework and no build.
- **Any change to the database = a new file** `mysql/0NN_name.sql` (e.g. `002_add_x.sql`). It's applied automatically once on the next deploy. Never edit `schema.sql` after it has been applied.
- **A new ledger with a new `fx_*` key** must be:
  1. added to `key_readers` / `key_writers` in `api.php` (otherwise only the admin can use it);
  2. added to `LB` in the last `<script>` and to `LBL` in `__main`.
- Keep the data shape in section 4.4.
- **Before any risky change:** take a JSON backup from the backup page.

## 13. Git branches
Repo: `https://github.com/nextechitsolutionsdev-beep/Eagle`.

| Branch | Role |
|---|---|
| `staging` | testing. All changes go here first and get tried on the staging copy of the site |
| `main` | **production**. Only gets `staging` merged into it after testing. No direct commits |

In Dokploy, staging and production are separate Applications, each with **its own MariaDB** (`eagle_staging` / `eagle`), so testing never touches real data.

## 14. Continuing the work with Claude
1. Open this folder in Claude Code and say "Read DOCUMENTATION.md first".
2. Claude can't reach the server. Deploys happen from the Dokploy panel; send Claude the deployment logs if something fails.
3. Examples of good requests:
   - "Something failed on Dokploy, here are the logs."
   - "Split `fx_cl` into separate tables as in 11.2, keeping the current data."
   - "Add a 'view only' permission for each ledger."
