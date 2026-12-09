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
- **A save made while the same key is uploading** is not lost: `GEN[k]` counts the saves of each key, and when an upload finishes the key stays dirty (and is sent again) if it was saved meanwhile. Before 2026-12-09 that second save was marked as sent and never reached the server.
- **The operations log follows the save:** `save()` calls `__sync(k)` first, then the audit; `logA(..., k)` hands the line to `window.__logK(k, line)`, which queues it in `eagle_logq` while `k` is waiting to upload and sends it only after `kv_put` succeeds. On `conflict` / `forbidden` the queued lines are dropped (the conflict writes its own "تعديل ما اتحفظش" line); with no internet they wait. Log lines that are not about a key (login, users, backup) are sent at once.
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
| `fx_cl` | `{inv, pay, ret, stock, cust, pcs, mt, next:1000, co}`: invoices, payments, returns (`stock` is the old place of manual stock, read only as a fallback) |
| `fx_stock` | manual finished-product stock `[{p, m, c, q, d, note}]` (since 2026-12-05; before that `fx_cl.stock`, which store staff could not save) |
| `fx_cut` | `{rows:[{d,x,m,pc,f,cu,cl,cc:[{c,q}],q,p,mt,u,t}], colors}` (`x=1` = external) |
| `fx_cp` | `{model: {ex, mg}}`: extra costs and margin |
| `fx_sp` | supplier payments `{s,d,amt,m,note}` |
| `fx_set` | stock alert settings `{lf, lp}` |
| `eagle_tok` | login token (not synced) |
| `eagle_ver`, `eagle_dirty`, `eagle_logq`, `eagle_me` | sync bookkeeping (not synced). `eagle_logq` = log lines waiting for their key's save |

### 4.5 The look (CSS, since build `2026-12-09.3-assistant`)
All the styling is the one `<style>` block at the top of `index.html`. The idea: a well-kept ledger in the logo's colours, navy `#0F2747` and gold `#E0A526`.
- **Always light, for everyone** (the owner's choice, build `2026-12-09.5-assistant`): there is no dark mode and no light/dark setting, and a phone set to dark is ignored. `<meta name="color-scheme" content="only light">` and `:root{color-scheme:only light}` keep the browser's own parts (date pickers, scrollbars) light and ask phone browsers not to darken the page by themselves.
- **Colours are variables only**, set at the top of `<style>`. JS inline styles use `--dn --tx --grt --pr --ok --gdt --gd --mu --hd --bd`, so **never rename a variable**; add a new one instead.
- **Font:** the device's own font (`system-ui`, Segoe UI, Noto Sans Arabic, Tahoma). Nothing to download, works offline. Numbers use `tabular-nums` so columns line up.
- **Gold = the one main action of a form** (`.add`: save, add, log in), navy text on gold. `.edit` is a quiet outline, `.del` red text, `.cancel` / `.ghost` plain. Don't add a second gold button to a form.
- **Key figures** (`.stats` / `.stat`, e.g. the dashboard) are not boxes: a navy rule over a big number and a small label. `fitStats()` still shrinks long numbers. **Totals** (`tfoot`) sit over a double rule, like a paper ledger.
- The emoji stay as the icons (menu, titles, dashboard shortcuts in a 42px square).
- **Phone first:** inputs and buttons are at least 44–52px tall. Wide tables scroll sideways with a soft shade at the edge (`.scroll`), one line per entry. On phones (≤600px) the invoice lines (`#cl-items`) turn into a small form per line; the labels come from CSS (`td:nth-child(n)::before`), so **if `clRows()` changes its columns, change those labels too**.
- **Laptop (≥1100px):** the menu stays open at the side and the ☰ button hides; main buttons stop at 340px wide. From 700px the dashboard shows its 8 figures and 8 shortcuts as two rows of 4.
- **The invoice / statement paper (`.paper`) and the print rules keep their old look on purpose** (they make the printout and the PDF). `.modal .box` uses 15px padding + 1px border = the old 16px, so the paper keeps its exact width. Checked on 2026-12-09 by comparing every element's computed style under the old and new CSS: no difference on screen, in the PDF capture or in print, at phone and laptop width.

## 5. The database (`mysql/schema.sql`)
All times are stored in **UTC**, and the API returns them as ISO strings ending in `Z`.

| Table | Purpose |
|---|---|
| `users` | name, username, `email` (recovery email, admins only, nullable, unique; added in `002`), `pw_hash` (bcrypt), role (`admin`/`user`), `pages` (JSON array), active |
| `pw_resets` | "forgot password" codes (`002`): one row per user, SHA-256 of `uid:code`, expires after 15 min, `sent_at` (60s resend guard), `tries` (max 5) |
| `email_codes` | codes that confirm a new recovery email before it's saved (`002`): same rules as `pw_resets` |
| `sessions` | login sessions: only the **SHA-256 of the token** is stored. 30 days, sliding. Deleted when the user is stopped, deleted, or has their password reset |
| `login_fails` | failed logins per IP: 10 failures → locked for 15 minutes. Also holds prefixed per-IP counters for recovery: `rs:` (code sends, 5 / 15 min) and `rc:` (code checks, 10 / 15 min) |
| `kv` | one row per `fx_*` key: `value` (JSON text), `version`, `by_name` (last editor) |
| `kv_audit` | technical log of every save: who, when, key, version, size |
| `oplog` | readable operations log. The name and time are set by the server |
| `kv_backups` | one full snapshot per day (`day` is unique), kept 30 days |
| `unmatched_queries` | assistant questions with no match (`003`): `qnorm` + `role` unique, `qraw`, `hits`, `first_at`, `last_at`. At most 500 rows |
| `unmatched_rate` | per-user counter for `asq_add` (`003`): 30 per hour |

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
| `fx_stock` | inventory | clients, inventory, supaccts, cutting |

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
| `asq_add` | signed in | `q` (assistant query with no match, cut to 160 chars) → `true`. Same normalized text and role = `hits + 1`. `bad_query` if empty, `rate_limited` (429) after 30 per user per hour |
| `asq_list` / `asq_del` | admin | → top 200 `[{id,q,role,hits,last_at}]` / `id` → `true` |
| `backups_list` / `backup_get` | admin | → `[{id,taken_at}]` / `{taken_at, data}` |
| `users_list` | admin | → profiles |
| `user_create` / `user_update` / `user_reset` / `user_delete` | admin | same fields as before |
| `forgot` | anyone | `login` (username or email) → always `true`. Sends a 6-digit code only to an **active admin with a linked email**, at most once per 60s. `mail_off` (503) if SMTP isn't set, `locked` (429) after 5 sends per IP in 15 min, `mail_failed` (502) if SMTP refused |
| `forgot_reset` | anyone | `login, code, password` → `{token}`. Wrong code → `bad_code` (the code dies after 5 tries; 10 checks per IP per 15 min). On success: new password, all the user's sessions deleted, signed in on this device |
| `email_start` | admin | `email, password` (current password) → `'sent'` (confirmation code mailed) or `'removed'` if `email` is empty. Errors: `wrong_password`, `bad_email`, `email_taken`, `mail_off`, `too_soon` |
| `email_confirm` | admin | `code` → the saved email, or `bad_code` |

- Error codes: `unauthorized`, `stopped`, `forbidden`, `conflict`, `bad_login`, `locked`, `wrong_password`, `bad_username`, `short_password`, `username_taken`, `last_admin`, `self`, `not_found`, `bad_key`, `too_big`, `server_error`, `mail_off`, `mail_failed`, `bad_code`, `bad_email`, `email_taken`, `too_soon`, `bad_query`, `rate_limited`. The page translates them in `errAr()`.
- Usernames are `[a-z0-9._-]`, 2 to 40 characters. Passwords are at least 6 characters.
- The API always prevents the system from being left without an active admin.
- CLI: `php api.php backup` takes today's backup right away (optional).
- CLI (last resort): `php api.php reset-password <username> <new>` sets a new password, re-activates the user and signs out their devices. Run it from the container terminal in Dokploy.

### 6.3 Admin password recovery by email
- Only admins can link an email: ⚙️ **الإعدادات** → **📧 إيميل استرجاع الباسورد** → email + current password → a code arrives → type it → saved. Normal users don't get this; the admin resets their password from the Users page.
- Login screen → **نسيت الباسورد؟** → username or email → the code arrives → code + new password → signed in.
- Mail is sent by a small SMTP client inside `api.php` (`send_mail()`, no library). Settings are env vars (or `smtp_*` keys in `eagle-config.php`):
  `EAGLE_SMTP_HOST`, `EAGLE_SMTP_PORT` (465 = SSL, 587 = STARTTLS), `EAGLE_SMTP_USER`, `EAGLE_SMTP_PASS`, optional `EAGLE_SMTP_FROM` (defaults to the user) and `EAGLE_SMTP_NAME`. Plain (unencrypted) SMTP is refused unless the host is localhost. For Gmail use an **app password** (needs 2-step verification on the sending account).
- Without SMTP settings everything else works; the recovery buttons just show "إرسال الإيميل لسه مش متظبط على السيرفر".
- The `forgot` reply is the same whether the account exists or not, so it can't be used to find usernames.

## 7. What the system has (ledgers and features)
Unchanged by the move:

1. **Suppliers ledger (raw materials)** `#suppliers`: goes into inventory automatically.
2. **Inventory** `#inventory`: raw materials (in − cut = available, average price, stock value), finished products per piece/model/colour, and stock alerts.
3. **Accessories / printing** `#accessories` `#printing`: the model field spreads the cost across models.
4. **Expenses** `#expenses`: wages with advances and deductions, an employee report, workplace expenses, and closing the month. Closing the current month (or a later one) before it ends shows a warning first: anything added afterwards counts on the next month.
5. **Clients ledger** `#clients`: invoices starting at 1000 with discounts, printed Arabic invoice + PDF + WhatsApp, trader accounts (FIFO), payments, returns, and account statements.
   - **Stock warning:** saving an invoice that needs more than the finished stock (`stShort()`, same sums as the stock table, `stGroups()`) asks first and lists the lines; the owner can still save. A line without a colour is checked against all colours of its model. Editing an invoice leaves its own old quantities out.
   - **Return price:** filled in by itself with the unit price the client really paid, line and invoice discounts taken off (`lastPrice()`): from the invoice number written in the return form if it has the piece, else the client's latest invoice that has it, the same colour first. Changing the colour or the invoice number updates it, unless the price was typed by hand.
6. **Cutting** `#cutting`: internal cuts deduct fabric and add pieces by colour; external cuts become income.
7. **Cost per piece** `#costs` (owner only).
8. **Supplier accounts** `#supaccts`.
9. **Profits** `#accounts` (owner only). With a date range, dated rows count by day, and each month's wages count by the share of the month's days inside the range (wages are monthly; before 2026-12-09 a 2-day range counted the whole month).
10. **Administration:** users and permissions, backup (JSON + 9 CSVs: suppliers, supplier payments, accessories, printing, invoices, trader payments, returns, cutting, expenses + server copies), operations log, dashboard.
11. **Settings** `#settings` (everyone): change own password, admin recovery email. (The light/dark choice was removed on 2026-12-09: Eagle is always light.)
12. **Assistant "عايز تعمل إيه؟"** (floating 💬 button; branch `feature/assistant`, see 7.1).

### 7.1 The assistant (local, rule-based, no AI)
A floating **💬 مساعد** button opens a small panel. The user types in their own words ("الزبون رجّعلي 3 قطع", "عايز أطلّع بون", "فتورة"...). The assistant opens the right page and highlights the right button with a short tip. Everything runs in the page: **no external AI, no cost, no data leaves the server**.
- **Its only knowledge is `AS_GUIDE`** inside `__main` in `index.html`, one entry per thing a user can do: `{page, title, words, tab?, target?, hint, admin?}`. `words` holds keywords **and full sentences** people really say (factory slang included).
  - `page` must be in `PAGES`. An entry with an unknown page is dropped at start with a console warning, so the assistant can never open a page that does not exist.
  - `tab` is clicked first (e.g. `#s-clients .tabs [data-c="0"]`). `target` is highlighted; if it is missing or hidden, the page title is highlighted and the tip says the button isn't shown. `admin:1` marks an admin-only item inside a page everyone can open.
- **Matching** (`asTok()` → `asRank()`):
  1. `asBasic()`: lower case, no tashkeel/tatweel, أ/إ/آ/ٱ→ا, ة→ه, ى→ي, ؤ→و, ئ→ي, Arabic digits → 0-9, no punctuation, repeated letters squeezed ("فاتووووره"), single spaces.
  2. Drop stop words (`AS_STOP`: في، من، عايز، ممكن، إزاي، فين، لو سمحت...) and pure numbers.
  3. Light stemming (`asStem`: ال/بال/وال/لل prefixes, ات/ين/ون and لي/ني suffixes), then synonyms (`AS_SYN`: زبون/عميل، بون/فاتورة، صنايعية/عمال، مصاريف/مصروف...). Both the guide and the query go through the same steps.
  4. Each guide phrase is scored against the query: exact word 1, typo 0.8 (1 letter) / 0.65 (2 letters, words of 6+ letters; Levenshtein `asLev`), prefix 0.7. A phrase counts only if at least half of it matches; longer full phrases score higher; covering more of the query adds a bonus.
- **Decision** (`asDecide`): score ≥ 0.7 → open and highlight right away (plus up to 2 "أو يمكن تقصد" buttons). Two or three results within 15% → "تقصد أنهي واحدة؟" buttons. 0.55–0.7, or one vague word like "حساب" → "مش متأكد قوي" buttons. Greetings, thanks ("شكرًا يا باشا") and help requests ("ممكن تساعدني") get a friendly reply (`AS_GREET`). "عامل/عاملة إيه" is read as "how is it going" and dropped before matching (`AS_HOW` + `AS_WHAT`), so it never opens the workers' wages. Only stop words → "اكتبلي أكتر شوية".
- **Print vs. the printing ledger:** the verb "اطبع" (`AS_SYN` group `print`) goes to printing an invoice; "الطباعة" / "مطبعة" go to 🖨️ دفتر الطباعة. Keep these synonym groups apart. The group's first word (its canonical token) is `print` on purpose: with `اطبع` as canonical, "أطلّع بون" was taken as a 1-letter typo of "اطبع البون".
- **Live suggestions** while typing (from 2 letters, up to 5, arrow keys + Enter), then the quick chips when the box is empty.
- **Permissions:** `asOk(e)` = `can(page)` (plus admin for `admin:1`). Suggestions, chips and results use **only allowed entries**. Restricted entries are used only to choose the reply "الحاجة دي في صفحة مش مسموحالك…", with **no page name and no button**. `route()` and the PHP permissions still apply as before.
- **Unmatched queries:** a query that matches nothing at all (not a restricted one) is sent once per session to `asq_add`. The admin sees them, most frequent first, at the bottom of 📜 سجل العمليات ("🤖 أسئلة المساعد اللي ملهاش إجابة"), adds their words to `AS_GUIDE`, then presses "✔ اتحلت" (`asq_del`).
- **Never saves data:** it only changes `location.hash`, clicks a tab and adds a CSS highlight. Its only server call is `asq_add`. Hidden on the login screen and when printing.
- **Adding an entry:** append to `AS_GUIDE` with an existing page and a real element id, then try it in the panel. A new page or main button should get an entry. Avoid phrases made only of generic words (تعديل، مسح، حساب، فلوس).
- **Tests:** the engine was checked with 86 real sentences (typos, slang, greetings, denials) for admin, warehouse and sales accounts on a local DB.
- The paid AI phase 2 is deferred in ClickUp ("AI Assistant - Eagle"); this local engine replaced it for now.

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

**Admin email recovery (2026-12-05)**, against a throwaway MariaDB 11.4 + a fake SMTP server (`tests/fake_smtp.py`), script `tests/test_reset.py`, **32 checks, all passed**: linking (wrong password, bad email, too soon, wrong code, confirm), non-admins can't link and get no mail, forgot by username or email, the 60s resend guard, wrong code, short password, successful reset (old sessions die, code can't be reused, old password rejected), the code dies after 5 wrong tries, per-IP send lock, removing the email, and the CLI `reset-password`. The browser flow (link → log out → نسيت الباسورد → code → new password → signed in) was also checked.

**Full walk-through (2026-12-05)**, local MariaDB, phone width 375: suppliers → inventory (in − cut = available), accessories and printing spread over the model, internal and external cutting (colours, piece name auto-filled), cost per piece (60+20+4+5 = 89, correct), invoice with discount + amount in words + PDF + WhatsApp link (`wa.me/20…`), payment and return (FIFO, stock comes back), wages/advances/deductions and place expenses, supplier payments, profits, a page-only user (menu, blocked pages, server refuses writes), change notice within 10s, conflict keeps the other person's work, full backup download + restore, CSV export, stopping a user (session dies, device wiped), no page wider than the screen.
Fixed during it: the dashboard "total purchases" showed the demo number with no data; an old "data is only on this device" note in clients; an old note on the cost page; a rejected (conflict) save now writes "تعديل ما اتحفظش" to the log instead of only the earlier "أضاف".

**Staging walk-through (2026-12-05)**, on the live staging site with build `2026-12-05.5`. The test data was left there on purpose: 6 supplier rows, accessories/printing, 4 cuts (T100, J200, H300 and external X50), invoices #1000–#1003 with payments, a return and an edit, wages and place expenses, cost per piece for 3 models, and 4 employee accounts (purchases, cutting, sales, store). The accounts are on the owner's Notion page, not in the repo. Checked: every page's totals, discounts (line + invoice, % and amount), FIFO payments, invoice edit updating stock, alerts, profits with a date filter, stopping/reactivating a user, password reset, permission changes taking effect at once, each employee seeing only their pages (the server refuses the rest), JSON backup + CSV export (BOM), the log with user filter, printing.
Fixed during it: negative numbers showed as `600-` in RTL (now `-600`); the cost page wrote one log line per keystroke (now one per edit); `/` was cached by browsers after a deploy (nginx `no-cache`); **manual stock added by a store-only user was rejected** (moved to its own key `fx_stock`, writable by inventory).

**Full journey through every ledger (2026-12-09)**, local MySQL 8.4, branch `feature/assistant`, two browser sessions (owner + a cutting-only user): suppliers (21,700), inventory (180 m, average 50.67, value 9,120), accessories and printing spread over models, internal and external cutting, cost per piece (81.3 → 109.56 with extras 10 and margin 20%), invoice #1000 = 3,131.2 (line + invoice discounts, numbers in words), deleting an invoice restores stock, print / PDF / WhatsApp, payments and returns (FIFO), supplier accounts (23,850), wages / advances / deductions, place expenses, closing a month, profits with a date filter, JSON backup + restore, CSVs with BOM, users (add with pages, stop, reset), the log, the change notice within 10s and a conflict between the two users.
Fixed during it (build `2026-12-09.2-assistant`), each checked again in the browser:
- **a save made while the same key was uploading was lost** (marked as sent, never reached the server): now `GEN` (§4.3). Checked with a 3s slow upload: both rows reach MySQL;
- the log wrote "أضاف" for a save the server then refused: log lines now wait for the save (`eagle_logq`). Checked: conflict (only "تعديل ما اتحفظش"), no internet (sent after it comes back), the cost page's delayed line;
- invoices sold more than the stock without a word (black went to -70): now a warning (`stShort()`). Checked: one colour over, a line without a colour against the model's total, an unknown item, editing an invoice (its own quantities left out), cancel saves nothing;
- the return price took the last line of the same piece and model, ignoring the colour, the invoice number and the discounts (110 for a red line sold at 109.56 with a 50 EGP invoice discount): now 107.84 (`lastPrice()`);
- closing a month before it ends gave no warning (December was closed on the 9th);
- the profits date filter counted a whole month's wages for a 2-day range (10,800 → now 696.77 = 2/31);
- no CSV for returns and supplier payments (now 9 CSVs).
Left as is (small): the cost page's warning ignores printing for a model that was never cut; the stock alert uses one threshold for metres and kilos.

**New look (2026-12-09, build `2026-12-09.3-assistant`)**, see §4.5. Checked in the browser at phone width (375) and laptop width (1280), light and dark: dashboard (owner and a cutting-only user), every ledger, invoice form (lines as a small form on the phone), invoices list, trader account and statement, expenses, profits, cost per piece, users, log, settings, the menu, the assistant panel and the login screen. The invoice and statement paper were compared element by element with the old CSS (screen, PDF capture, print): identical, apart from the on-screen "فتح" button in the statement, which is hidden in the PDF and in print. The page just before this change was build `2026-12-09.2-assistant`.
Build `2026-12-09.4-assistant`: the dashboard shortcuts stay 2 per row on 360px-wide phones (most Android phones); before, they fell to one per row there.
Build `2026-12-09.5-assistant`: dark mode removed at the owner's request, so Eagle is always light for everyone. Removed: the dark colours, the "المظهر" card in ⚙️ الإعدادات with its code, and the assistant's light/dark entry. Checked on a phone set to dark mode: light page, light date picker, no console errors.

**Not tested yet:**
- sending through real Gmail SMTP on the server;
- printing from a real phone (only the print CSS was checked);
- building the Docker image and running it on Dokploy (no Docker on the dev machine);
- PDF, WhatsApp and printing on phones.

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

**Testing email recovery locally** (no real mail): run `python tests/fake_smtp.py mails.jsonl` (listens on 127.0.0.1:2525 and writes each mail as a JSON line), and set `EAGLE_SMTP_HOST=127.0.0.1`, `EAGLE_SMTP_PORT=2525`, `EAGLE_SMTP_USER=sender@example.com`, `EAGLE_SMTP_PASS=x` before `php -S 127.0.0.1:5511`. Then, on a fresh empty database, `PHP=<php.exe> INI=<php.ini> APPDIR=<repo> python tests/test_reset.py mails.jsonl` (takes ~1 minute because of the 60s resend guard).
On Windows without admin rights, the portable MariaDB zip works (`mariadb-install-db.exe --datadir=<temp>`, then `mysqld --datadir=<temp> --port=3317`), and the winget PHP needs a small `php.ini` that enables `pdo_mysql`, `openssl` and `mbstring`.

## 10. Known limits
1. **Each ledger is saved as one block.** Two people editing the **same** ledger at the same time means the second has to refresh and redo their action. Nothing is lost.
2. **Size:** all invoices live in one key (`fx_cl`). With thousands of invoices, saving and loading get slower.
3. **The invoice number** (`next`) lives inside `fx_cl`. It's protected by the version check, but it isn't a standalone sequence.
4. **Read permissions are wider than edit permissions** (see 6.1).
5. **Before the owner account is created**, anyone who opens the link can create it. Create it right after upload.
6. **Forgotten passwords:** a normal user → the admin resets it from the Users page. An admin → **نسيت الباسورد؟** with the email code (§6.3; needs a linked email + SMTP settings) or another admin. Last resort → `php api.php reset-password <username> <new>` from the container terminal in Dokploy.
7. **Change notices arrive up to 10s late** (polling instead of a live connection).
8. Fabric by the kilo vs cutting by the metre: there is no conversion.
9. Old rows without a date don't show up in the period filter.

## 11. What's left (by priority)

### 11.1 Needed before employees use it
1. ~~Deploy staging on Dokploy~~ (done 2026-11-30). Finish testing it, then merge `staging` → `main` and create production (`eagle-prod` + `eagle-db`, real domain + HTTPS) following `DEPLOY.md` §6.
2. **Create the owner account straight after each deploy** (staging and production each have their own users). Then link the admin recovery email (⚙️ الإعدادات → 📧) after setting the `EAGLE_SMTP_*` env vars (`DEPLOY.md`).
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
- **Styling:** colours only through the CSS variables (§4.5); don't restyle `.paper` or the print rules (they are the printed invoice and the PDF).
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
