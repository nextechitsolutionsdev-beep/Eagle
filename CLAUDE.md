# CLAUDE.md – Eagle (factory management system)

> This file is read automatically by Claude Code at the start of any session in this folder.
> **Read `DOCUMENTATION.md` first**, at the start of every session and before any work. It has the full detailed explanation.

## What the project is
A management system for a clothing factory called Eagle: suppliers, inventory, accessories, printing, expenses, clients and invoices, cutting, cost per piece, supplier accounts, profits, users, backup, operations log.
- **The interface:** fully Arabic, RTL, in plain Egyptian dialect. **Numbers always in English** (`toLocaleString('en-US')`). Designed for the phone first.
- **The users:** the factory owner and staff who are not technical. Any message on screen must be short and clear in Egyptian Arabic.

## Files
| File | What it is |
|---|---|
| `index.html` | **the whole front end** in one file (HTML + CSS + plain JS, no build and no framework) |
| `api.php` | **the whole back end** in one file (PHP 8 + PDO MySQL): login, permissions, saving, users, log, backups |
| `mysql/schema.sql` | the database tables |
| `Dockerfile`, `docker/` | the container Dokploy builds: Alpine + nginx + PHP-FPM (ondemand). `docker/migrate.php` creates/updates tables on every start |
| `mysql/eagle-config.sample.php` | DB settings file, only for running without Docker (local dev) |
| `DEPLOY.md` | step-by-step deploy on Dokploy, staging and production (Arabic) |
| `DOCUMENTATION.md` | full documentation: architecture, data, API, permissions, what was done and what's left |
| `legacy/` | old versions (Supabase back end, the first localStorage-only version, its PDF). Reference only, not edited |
| `.claude/launch.json` | local preview: `php -S 127.0.0.1:5510` (needs a local MySQL + `eagle-config.php`, see DOCUMENTATION.md §9) |

## The server
- The owner's **Hostinger KVM VPS** managed with **Dokploy**, **shared with another system**, so keep resource use minimal: no always-on processes besides the one small container, no cron, no websockets.
- Each environment in Dokploy = one **Application** (built from `Dockerfile`, branch `staging` or `main`) + one **MariaDB** service (`eagle_staging` / `eagle`). DB settings come from env vars `EAGLE_DB_HOST/PORT/NAME/USER/PASS`. Dokploy's Traefik does the domain and HTTPS.
- **Database changes:** add `mysql/0NN_name.sql`. `docker/migrate.php` applies it once on the next deploy (tracked in `schema_migrations`).
- Claude has no access to the server. Give the owner SQL/commands to run over SSH.

## How the code works (summary)
1. All server calls go through `window.__api(action, body)` → `POST api.php?a=<action>` with header `X-Eagle-Token` (token in localStorage `eagle_tok`). Errors reject with `e.code`; `'network'` = unreachable.
2. The last `<script>` (boot) calls `me` → `kv_all` (downloads readable keys into localStorage) → then calls `__main()`.
3. All the app logic lives inside `__main()` and works against **localStorage**, with keys `fx_*`. Their shape is in DOCUMENTATION.md §4.4.
4. `save(k, v)` is the only write path: localStorage → `window.__sync(k)` → after 1.2s `kv_put {key, value, base: version}`.
5. The API rejects the save if the version changed (`409 conflict`) or if there's no permission (`403 forbidden`), and the page shows a message.
6. Change notices: every 10s while the page is visible, `ver` returns `[key, version, by_name]`.
7. Permissions are in `api.php`: `key_readers($k)` / `key_writers($k)`. `can(p)` in the page only hides the menu.
8. Each ledger has `xxBuild()` (once) and `xxRender()` (on every open). The router uses `location.hash` and `route()`.
9. The operations log is written with `logA(w,a,n,d)` → `log_add` (the server stamps the name and time).
10. Daily backup: taken by the first `me` call after 03:00 Cairo time, kept 30 days. No cron.

## Git branches
- Repo: `https://github.com/nextechitsolutionsdev-beep/Eagle` (Next Tech).
- **`staging`** = where all work and testing happen. Commit and push here first.
- **`main`** = **production**. Only updated by merging `staging` after it was tested on the staging server. Never commit to `main` directly.
- Flow: work on `staging` (or a feature branch from it) → test on staging → merge `staging` into `main` → deploy `main` to production.

## Important rules
- **Don't add a framework, a build step, or an always-running process** unless the owner asks. Keep ES5 `var` in one HTML file and plain PHP in one API file.
- **Any change to the database = a new file** `mysql/0NN_name.sql` (applied automatically on deploy). Never edit `schema.sql` after it is applied.
- **A new ledger with a new `fx_*` key** must be:
  1. added to `key_readers` and `key_writers` in `api.php`;
  2. added to `LBL` inside `__main` and to `LB` in the boot script.
- **Don't change the shape of existing data** without a migration step for the old data.
- The API must always keep the rule "the system can never be left without an active admin".
- **Before any risky change**, ask for a backup (the backup page → download a full copy).

## Editing `index.html`
- The file has very long lines (whole functions on a single line). Search with `grep -n -o "function name"`, and edit with `Edit` using a unique piece of text.
- After every edit, check the syntax of the scripts:
  ```bash
  node -e "const h=require('fs').readFileSync('index.html','utf8');const re=/<script>([\s\S]*?)<\/script>/g;let m,i=0;while((m=re.exec(h))){i++;try{new Function(m[1]);console.log('script',i,'OK')}catch(e){console.log('script',i,'ERR',e.message)}}"
  ```
- After editing `api.php`: `php -l api.php`.

## Testing locally
- MySQL 8.4 is installed on this machine at `C:\Program Files\MySQL\MySQL Server 8.4\bin` (no service). For a throwaway server: `mysqld --no-defaults --initialize-insecure --datadir=<temp>`, then run it on a spare port (e.g. 3317). Create database `eagle`, load `mysql/schema.sql`, and write a config file pointed to by the `EAGLE_CONFIG` env var.
- Set the `EAGLE_DB_*` env vars, run `php docker/migrate.php mysql`, then `php -S 127.0.0.1:5511` and open `/index.html`. Delete the temp data folder when done.

## Current state (2026-11-30)
- Moved from Supabase to MySQL + `api.php`. Tested locally (API script with 37 checks + browser run).
- **Not uploaded to the server yet. The owner account has not been created.**
- Docker/Dokploy setup added; `migrate.php` and env-var config tested locally. The Docker image itself was not built locally (no Docker here).
- Next: deploy staging on Dokploy following `DEPLOY.md`, then a full test on phones (PDF, WhatsApp, printing). See DOCUMENTATION.md §11.
