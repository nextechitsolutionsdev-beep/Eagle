# CLAUDE.md – Eagle (factory management system)

> This file is read automatically by Claude Code at the start of any session in this folder.
> **Read `DOCUMENTATION.md` first**, at the start of every session and before any work. It has the full detailed explanation.

## ⚠️ Environments & deployment (read before touching anything)
The project is **live on Dokploy** with two environments. **Never push untested work to `main`.**

| | **Staging** (testing) | **Production** (real factory data) |
|---|---|---|
| Git branch | `staging` | `main` |
| Dokploy app | `eagle-staging` | `eagle-prod` (not created yet) |
| Dokploy DB (MariaDB) | `eagle-staging-db`, database `eagle_staging`, user `eagle` | `eagle-db`, database `eagle` (not created yet) |
| Domain | temporary `*.traefik.me` (HTTP) | real domain + HTTPS (not set yet) |

- **Repo:** `https://github.com/nextechitsolutionsdev-beep/Eagle` (public, Next Tech). Commits are made as "Next Tech" (repo-local git config).
- **Server:** the owner's Hostinger KVM VPS, managed with **Dokploy** (Docker + Traefik), **shared with another system**. Keep resource use minimal: one small container, no cron, no websockets, no extra services.
- **Claude has no access to the server or the Dokploy panel.** The owner clicks in the panel; ask them for screenshots or the Logs tab when something fails.

### Git workflow
1. Work and commit on `staging` (or a feature branch made from it). Push `staging`.
2. The owner deploys `eagle-staging` in Dokploy (Deploy button) and tests it.
3. Only after the owner confirms it works: merge `staging` into `main` and push. **Ask the owner first.** Never commit to `main` directly.
4. The owner deploys `eagle-prod` from `main`.

### How a deploy works
- **Staging autodeploys:** a GitHub webhook (repo Settings → Webhooks, push events) calls Dokploy, so every push to `staging` deploys `eagle-staging` by itself. Production stays manual.
- **Which version is live:** `<meta name="eagle-build">` near the top of `index.html`. Bump it on every change, then check it with `curl -s <site>/index.html | grep eagle-build`.
- Dokploy clones the branch and builds `Dockerfile`: Alpine + nginx + PHP-FPM (`ondemand`, ~10-15MB idle). Only `index.html` and `api.php` are served.
- **DB settings are env vars** set in the Dokploy app's Environment tab: `EAGLE_DB_HOST` (the DB's *Internal Host* from Dokploy), `EAGLE_DB_PORT=3306`, `EAGLE_DB_NAME`, `EAGLE_DB_USER`, `EAGLE_DB_PASS`. Never put passwords in the repo.
- **Mail (admin password recovery)** is also env vars: `EAGLE_SMTP_HOST`, `EAGLE_SMTP_PORT` (465 SSL / 587 STARTTLS), `EAGLE_SMTP_USER`, `EAGLE_SMTP_PASS` (a Gmail **app password**), optional `EAGLE_SMTP_FROM`, `EAGLE_SMTP_NAME`. Without them the app works, but "نسيت الباسورد؟" answers `mail_off`.
- On every container start, `docker/start.sh` runs `docker/migrate.php`: it waits for the DB, applies `mysql/schema.sql` (safe to repeat), then each new `mysql/0NN_name.sql` **once** (tracked in table `schema_migrations`). A good start logs `migrate: database ready`.
- **Database changes = a new `mysql/0NN_name.sql` file** (e.g. `002_add_x.sql`). It reaches staging first, then production when merged to `main`. It must be safe for existing data.
- Full click-by-click steps (Arabic) are in `DEPLOY.md`.

### Lessons from the first staging deploy (2026-11-30)
- In Dokploy choose Provider **Git** (plain URL), not **GitHub**. GitHub needs a linked GitHub app and fails with "Github Provider not found".
- The branch is `staging`. A typo (`stagging`) fails the clone.
- `getaddrinfo ... failed` in the Logs = `EAGLE_DB_HOST` is wrong (it must be the DB's Internal Host, with no placeholder text). After changing env vars, press **Deploy** again.
- Behind Traefik the client IP comes from `X-Forwarded-For` (`client_ip()` in `api.php`), so the login lock-out is per person.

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
| `.claude/launch.json` | local preview: `php -S 127.0.0.1:5510` (needs a local MySQL + DB settings, see DOCUMENTATION.md §9) |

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
11. Assistant "عايز تعمل إيه؟" (branch `feature/assistant`): local rule-based matching, no AI. Its only knowledge is `AS_GUIDE` in `__main` (slang phrases, typo tolerant). It opens allowed pages and highlights a button; it never saves data. Its only API call logs no-match queries (`asq_add`, table `unmatched_queries` from `003`), shown to the admin in the operations log page. **A new page or main button should get an `AS_GUIDE` entry.** See DOCUMENTATION.md §7.1.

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
- **The look** (DOCUMENTATION.md §4.5): colours only through the CSS variables at the top of `<style>` (JS inline styles use `--dn --tx --grt --pr --ok --gdt --gd --mu --hd --bd`, never rename them). Gold `.add` = the one main action of a form. Keep the emoji. Don't restyle `.paper` or the print rules: they are the printed invoice and the PDF. Eagle is **always light, for everyone** (the owner's choice): no dark mode, no light/dark setting. Check a visual change at phone width (375) and laptop width.

## Testing locally
- MySQL 8.4 is installed on this machine at `C:\Program Files\MySQL\MySQL Server 8.4\bin` (no service). For a throwaway server: `mysqld --no-defaults --initialize-insecure --datadir=<temp>`, then run it on a spare port (e.g. 3317). Create a database (e.g. `eagle_staging`) and a user for it.
- On a machine without MySQL or admin rights, use the portable MariaDB zip: `mariadb-install-db.exe --datadir=<temp>`, then `mysqld --datadir=<temp> --port=3317`. The winget PHP needs a small `php.ini` enabling `pdo_mysql`, `openssl`, `mbstring` (run with `php -c php.ini`).
- Email recovery tests: `tests/fake_smtp.py` (fake SMTP on 127.0.0.1:2525) + `tests/test_reset.py` (32 API checks). See DOCUMENTATION.md §9.
- Set the `EAGLE_DB_*` env vars, run `php docker/migrate.php mysql`, then `php -S 127.0.0.1:5511` and open `/index.html`. Delete the temp data folder when done.

## Password recovery (2026-12-05)
- Normal user forgot → the admin resets it from the Users page.
- Admin forgot → "نسيت الباسورد؟" on the login screen → 6-digit code to the admin's linked email (⚙️ الإعدادات → 📧 إيميل استرجاع الباسورد). Migration `002_admin_email_reset.sql`, actions `forgot` / `forgot_reset` / `email_start` / `email_confirm` (DOCUMENTATION.md §6.3).
- Last resort → `php /app/public/api.php reset-password <username> <new>` from the Dokploy container terminal.

## Current state (2026-11-30)
- Moved from Supabase to MySQL + `api.php`, then to Docker on Dokploy.
- **Staging is deployed and running** on Dokploy (`eagle-staging` + `eagle-staging-db`, branch `staging`). The container connects and the tables were created (`migrate: database ready`).
- 2026-12-05: admin email recovery added on `staging` (tested locally); needs the `EAGLE_SMTP_*` env vars in Dokploy and a real Gmail test.
- 2026-12-05: full walk-through on staging (build `.5`), test data and 4 employee accounts left there (accounts on the Notion page). Fixed: manual stock now in its own key `fx_stock` so store staff can save it.
- 2026-12-09 (branch `feature/assistant`, build `2026-12-09.2-assistant`, local only): full journey through every ledger. Fixed: a save made during an upload of the same key was lost, the log now waits for the save, a warning when an invoice needs more than the stock, the return price (colour, invoice number, discounts), a warning when closing a month early, wages by days in the profits filter, CSVs for returns and supplier payments (DOCUMENTATION.md §8).
- 2026-12-09 (same branch, builds `2026-12-09.3` to `.5-assistant`, local only): new look in the logo's navy and gold, the device's own font, key figures under a navy rule, the side menu stays open on laptops, invoice lines become a small form on phones. Emoji kept; the invoice paper, print and PDF unchanged. Since `.5` always light for everyone: dark mode and its setting removed (DOCUMENTATION.md §4.5).
- Not confirmed yet: real phones (PDF, WhatsApp, printing) and real Gmail SMTP.
- **Production is not created yet.** Next: finish testing staging → merge `staging` into `main` (after the owner's OK) → create `eagle-prod` + `eagle-db` with the real domain and HTTPS (`DEPLOY.md` §6). See DOCUMENTATION.md §11.
