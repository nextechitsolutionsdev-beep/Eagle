<?php
// Eagle – server API (PHP 8 + MySQL). Replaces Supabase: login, permissions, saving with
// version check, users, operations log and daily backups.
// Every request: POST api.php?a=<action> with a JSON body of that action's fields
// Signed-in requests send the header  X-Eagle-Token: <token>
// Reply: JSON. On error: {"error": "<code>"} with an HTTP status.
//
// CLI:  php api.php backup   → take today's backup now (optional, for cron)

declare(strict_types=1);

// ───────────── config ─────────────
// Docker / Dokploy: environment variables EAGLE_DB_HOST, EAGLE_DB_PORT, EAGLE_DB_NAME, EAGLE_DB_USER, EAGLE_DB_PASS.
// Plain server: a config file outside the web folder, so the password is never inside the site.
if (getenv('EAGLE_DB_NAME')) {
  $CFG = ['db_host' => getenv('EAGLE_DB_HOST') ?: '127.0.0.1', 'db_port' => (int)(getenv('EAGLE_DB_PORT') ?: 3306),
          'db_name' => getenv('EAGLE_DB_NAME'), 'db_user' => getenv('EAGLE_DB_USER') ?: '', 'db_pass' => getenv('EAGLE_DB_PASS') ?: ''];
} else {
  $cfgFile = getenv('EAGLE_CONFIG') ?: '';
  foreach ([$cfgFile, dirname(__DIR__) . '/eagle-config.php', __DIR__ . '/eagle-config.php'] as $f) {
    if ($f && is_file($f)) { $CFG = require $f; break; }
  }
}
if (empty($CFG)) { http_response_code(500); exit('{"error":"no_config"}'); }

const PAGES = ['suppliers', 'supaccts', 'inventory', 'accessories', 'printing', 'expenses', 'clients', 'cutting'];
const SESSION_DAYS = 30;
const MAX_VALUE = 20 * 1024 * 1024; // 20MB per ledger

// which page may read / write which key. ['*'] = any active user, [] = admin only
function key_readers(string $k): array {
  switch ($k) {
    case 'fx_rows': case 'fx_types': return ['suppliers', 'inventory', 'cutting', 'supaccts', 'accessories', 'printing'];
    case 'fx_accessories': case 'fx_accessories_t': return ['accessories', 'supaccts'];
    case 'fx_printing': case 'fx_printing_t': return ['printing', 'supaccts'];
    case 'fx_ex': return ['expenses'];
    case 'fx_cl': return ['clients', 'inventory', 'supaccts', 'cutting'];
    case 'fx_cut': return ['cutting', 'inventory', 'clients'];
    case 'fx_cp': return ['clients']; // price auto-fill in invoices
    case 'fx_sp': return ['supaccts'];
    case 'fx_set': return ['*'];
  }
  return [];
}
function key_writers(string $k): array {
  switch ($k) {
    case 'fx_rows': case 'fx_types': return ['suppliers'];
    case 'fx_accessories': case 'fx_accessories_t': return ['accessories'];
    case 'fx_printing': case 'fx_printing_t': return ['printing'];
    case 'fx_ex': return ['expenses'];
    case 'fx_cl': return ['clients'];
    case 'fx_cut': return ['cutting'];
    case 'fx_sp': return ['supaccts'];
    case 'fx_set': return ['inventory'];
  }
  return []; // fx_cp and anything else: admin only
}
function allowed(?array $me, array $want): bool {
  if (!$me || !$me['active']) return false;
  if ($me['role'] === 'admin') return true;
  if ($want === ['*']) return true;
  return (bool)array_intersect($me['pages'], $want);
}
function valid_key(string $k): bool {
  return (bool)preg_match('/^fx_[a-z_]{1,30}$/', $k) && $k !== 'fx_log' && $k !== 'fx_users';
}

// ───────────── helpers ─────────────
function out($data, int $status = 200): void {
  http_response_code($status);
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}
function fail(string $code, int $status = 400): void { out(['error' => $code], $status); }

function db(): PDO {
  static $pdo = null;
  global $CFG;
  if ($pdo) return $pdo;
  $pdo = new PDO(
    'mysql:host=' . ($CFG['db_host'] ?? '127.0.0.1') . ';port=' . ($CFG['db_port'] ?? 3306) . ';dbname=' . $CFG['db_name'] . ';charset=utf8mb4',
    $CFG['db_user'], $CFG['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
  );
  $pdo->exec("SET time_zone = '+00:00'"); // all times stored in UTC
  return $pdo;
}
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
const ISO = "DATE_FORMAT(%s,'%%Y-%%m-%%dT%%H:%%i:%%sZ')";
function iso(string $col): string { return sprintf(ISO, $col); }

function user_out(array $u): array {
  return [
    'id' => (string)$u['id'], 'name' => $u['name'], 'username' => $u['username'], 'role' => $u['role'],
    'pages' => json_decode($u['pages'] ?: '[]', true) ?: [], 'active' => (bool)$u['active'],
    'created_at' => $u['created_at'] ?? null,
  ];
}
function clean_un($s): string { return strtolower(trim((string)$s)); }
function valid_un(string $un): bool { return (bool)preg_match('/^[a-z0-9._-]{2,40}$/', $un); }
function clean_pages($p): array {
  return is_array($p) ? array_values(array_unique(array_filter(array_map('strval', $p), fn($x) => in_array($x, PAGES, true)))) : [];
}
// Behind Dokploy's proxy (Traefik) REMOTE_ADDR is the proxy, so use the address the proxy appended last.
function client_ip(): string {
  $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
  $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
  if ($xff !== '' && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
    $parts = array_map('trim', explode(',', $xff));
    $last = end($parts);
    if (filter_var($last, FILTER_VALIDATE_IP)) $ip = $last;
  }
  return substr($ip, 0, 45);
}

function new_session(int $uid): string {
  $tok = bin2hex(random_bytes(32));
  q('INSERT INTO sessions (token_hash, user_id, expires_at) VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL ' . SESSION_DAYS . ' DAY)', [hash('sha256', $tok), $uid]);
  if (random_int(1, 50) === 1) q('DELETE FROM sessions WHERE expires_at < UTC_TIMESTAMP()');
  return $tok;
}

// the signed-in user, or null. Stopped users count as not signed in.
function current_user(): ?array {
  static $me = false;
  if ($me !== false) return $me;
  $tok = (string)($_SERVER['HTTP_X_EAGLE_TOKEN'] ?? '');
  $me = null;
  if (!preg_match('/^[0-9a-f]{64}$/', $tok)) return null;
  $h = hash('sha256', $tok);
  $r = q('SELECT u.*, s.expires_at < UTC_TIMESTAMP() + INTERVAL ' . (SESSION_DAYS - 1) . ' DAY AS renew
          FROM sessions s JOIN users u ON u.id = s.user_id
          WHERE s.token_hash = ? AND s.expires_at > UTC_TIMESTAMP()', [$h])->fetch();
  if (!$r) return null;
  // sliding expiry, updated at most once a day
  if ($r['renew']) q('UPDATE sessions SET expires_at = UTC_TIMESTAMP() + INTERVAL ' . SESSION_DAYS . ' DAY WHERE token_hash = ?', [$h]);
  $me = user_out($r);
  $me['_tok'] = $h;
  return $me;
}
function need_user(): array {
  $me = current_user();
  if (!$me) fail('unauthorized', 401);
  if (!$me['active']) fail('stopped', 401);
  return $me;
}
function need_admin(): array {
  $me = need_user();
  if ($me['role'] !== 'admin') fail('forbidden', 403);
  return $me;
}
function active_admins_except(int $id): int {
  return (int)q("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1 AND id <> ?", [$id])->fetchColumn();
}

// daily snapshot, taken by the first request after 03:00 Cairo time. No cron needed.
function maybe_backup(bool $force = false): void {
  $now = new DateTime('now', new DateTimeZone('Africa/Cairo'));
  if (!$force && (int)$now->format('G') < 3) return;
  $day = $now->format('Y-m-d');
  if (q('SELECT 1 FROM kv_backups WHERE day = ?', [$day])->fetchColumn()) return;
  $data = [];
  foreach (q('SELECT `key`, value FROM kv')->fetchAll() as $r) $data[$r['key']] = $r['value'];
  q('INSERT IGNORE INTO kv_backups (day, data) VALUES (?, ?)', [$day, json_encode((object)$data, JSON_UNESCAPED_UNICODE)]);
  q('DELETE FROM kv_backups WHERE taken_at < UTC_TIMESTAMP() - INTERVAL 30 DAY');
}

// ───────────── CLI ─────────────
if (PHP_SAPI === 'cli') {
  if (($argv[1] ?? '') === 'backup') { maybe_backup(true); echo "ok\n"; exit(0); }
  echo "usage: php api.php backup\n"; exit(1);
}

// ───────────── request ─────────────
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('method', 405);
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) fail('bad_json');
$A = (string)($_GET['a'] ?? '');

try {
  switch ($A) {

  // ── before login ──
  case 'needs_setup':
    out(['data' => !q('SELECT 1 FROM users LIMIT 1')->fetchColumn()]);

  case 'setup': {
    $un = clean_un($in['username'] ?? ''); $name = trim((string)($in['name'] ?? '')); $pw = (string)($in['password'] ?? '');
    if ($name === '' || !valid_un($un)) fail('bad_username');
    if (strlen($pw) < 6) fail('short_password');
    $pdo = db(); $pdo->beginTransaction();
    if (q('SELECT 1 FROM users LIMIT 1 FOR UPDATE')->fetchColumn()) { $pdo->rollBack(); fail('already_setup', 409); }
    q("INSERT INTO users (name, username, pw_hash, role, pages) VALUES (?, ?, ?, 'admin', '[]')", [mb_substr($name, 0, 100), $un, password_hash($pw, PASSWORD_DEFAULT)]);
    $id = (int)$pdo->lastInsertId();
    $pdo->commit();
    out(['data' => ['token' => new_session($id)]]);
  }

  case 'login': {
    $ip = client_ip();
    $f = q('SELECT n, last_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE AS recent FROM login_fails WHERE ip = ?', [$ip])->fetch();
    if ($f && $f['recent'] && (int)$f['n'] >= 10) fail('locked', 429);
    $un = clean_un($in['username'] ?? ''); $pw = (string)($in['password'] ?? '');
    $u = valid_un($un) ? q('SELECT * FROM users WHERE username = ?', [$un])->fetch() : false;
    $ok = password_verify($pw, $u ? $u['pw_hash'] : '$2y$10$nfmyfnFM5zCTCsDlpoP.ieDHAKtjJ9CqbbFi7RQTP9Vk4lil.ck0m');
    if (!$u || !$ok) {
      q('INSERT INTO login_fails (ip, n, last_at) VALUES (?, 1, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE n = IF(last_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE, n + 1, 1), last_at = UTC_TIMESTAMP()', [$ip]);
      fail('bad_login', 401);
    }
    q('DELETE FROM login_fails WHERE ip = ?', [$ip]);
    if (!$u['active']) fail('stopped', 401);
    if (password_needs_rehash($u['pw_hash'], PASSWORD_DEFAULT)) q('UPDATE users SET pw_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
    out(['data' => ['token' => new_session((int)$u['id'])]]);
  }

  // ── signed in ──
  case 'me': {
    $me = current_user();
    if (!$me) fail('unauthorized', 401);
    if (!$me['active']) fail('stopped', 401);
    try { maybe_backup(); } catch (Throwable $e) { error_log('eagle backup: ' . $e->getMessage()); }
    unset($me['_tok']);
    out(['data' => $me]);
  }

  case 'logout': {
    $me = current_user();
    if ($me) q('DELETE FROM sessions WHERE token_hash = ?', [$me['_tok']]);
    out(['data' => true]);
  }

  case 'change_pw': {
    $me = need_user();
    $old = (string)($in['old'] ?? ''); $new = (string)($in['new'] ?? '');
    if (strlen($new) < 6) fail('short_password');
    $h = q('SELECT pw_hash FROM users WHERE id = ?', [$me['id']])->fetchColumn();
    if (!$h || !password_verify($old, $h)) fail('wrong_password', 403);
    q('UPDATE users SET pw_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $me['id']]);
    q('DELETE FROM sessions WHERE user_id = ? AND token_hash <> ?', [$me['id'], $me['_tok']]); // sign out other devices
    out(['data' => true]);
  }

  case 'kv_all': {
    $me = need_user(); $res = [];
    foreach (q('SELECT `key`, value, version FROM kv')->fetchAll() as $r) {
      if (allowed($me, key_readers($r['key']))) $res[] = ['key' => $r['key'], 'value' => $r['value'], 'version' => (int)$r['version']];
    }
    out(['data' => $res]);
  }

  // light call made every 10s by open pages: which keys changed and by whom
  case 'ver': {
    $me = need_user(); $res = [];
    foreach (q('SELECT `key`, version, by_name FROM kv')->fetchAll() as $r) {
      if (allowed($me, key_readers($r['key']))) $res[] = [$r['key'], (int)$r['version'], $r['by_name']];
    }
    out(['data' => $res]);
  }

  // the only write path. base = version the page last saw; null = force (admin restore only)
  case 'kv_put': {
    $me = need_user();
    $k = (string)($in['key'] ?? ''); $v = $in['value'] ?? null; $base = $in['base'] ?? null;
    if (!valid_key($k) || !is_string($v)) fail('bad_key');
    if (strlen($v) > MAX_VALUE) fail('too_big', 413);
    if (!allowed($me, key_writers($k))) fail('forbidden', 403);
    if ($base === null && $me['role'] !== 'admin') fail('forbidden', 403);
    $pdo = db();
    try {
      $pdo->beginTransaction();
      $cur = q('SELECT version FROM kv WHERE `key` = ? FOR UPDATE', [$k])->fetchColumn();
      $cur = $cur === false ? null : (int)$cur;
      if ($base !== null && (int)$base !== ($cur ?? 0)) { $pdo->rollBack(); out(['error' => 'conflict', 'version' => $cur ?? 0], 409); }
      $nv = ($cur ?? 0) + 1;
      if ($cur === null) q('INSERT INTO kv (`key`, value, version, by_name, updated_at, updated_by) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), ?)', [$k, $v, $nv, $me['name'], $me['id']]);
      else q('UPDATE kv SET value = ?, version = ?, by_name = ?, updated_at = UTC_TIMESTAMP(), updated_by = ? WHERE `key` = ?', [$v, $nv, $me['name'], $me['id'], $k]);
      q('INSERT INTO kv_audit (user_id, user_name, `key`, version, bytes) VALUES (?, ?, ?, ?, ?)', [$me['id'], $me['name'], $k, $nv, strlen($v)]);
      $pdo->commit();
    } catch (PDOException $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      // two first-saves of the same key at once (duplicate / deadlock): the loser gets a conflict
      if (in_array($e->getCode(), ['23000', '40001'], true)) fail('conflict', 409);
      throw $e;
    }
    out(['data' => $nv]);
  }

  case 'log_add': {
    $me = need_user();
    q('INSERT INTO oplog (user_id, user_name, w, a, n, d) VALUES (?, ?, ?, ?, ?, ?)', [
      $me['id'], $me['name'], mb_substr((string)($in['w'] ?? ''), 0, 100), mb_substr((string)($in['a'] ?? ''), 0, 100),
      (int)($in['n'] ?? 0), mb_substr((string)($in['d'] ?? ''), 0, 1000)]);
    out(['data' => true]);
  }

  // ── admin only ──
  case 'log_list': {
    need_admin();
    $L = q('SELECT ' . iso('at') . ' AS at, user_name, w, a, n, d FROM oplog ORDER BY id DESC LIMIT 1500')->fetchAll();
    $A2 = q('SELECT ' . iso('at') . ' AS at, user_name, `key`, version, bytes FROM kv_audit ORDER BY id DESC LIMIT 100')->fetchAll();
    foreach ($L as &$x) $x['n'] = (int)$x['n'];
    foreach ($A2 as &$x) { $x['version'] = (int)$x['version']; $x['bytes'] = (int)$x['bytes']; }
    out(['data' => ['log' => $L, 'audit' => $A2]]);
  }

  case 'backups_list':
    need_admin();
    out(['data' => array_map(fn($r) => ['id' => (int)$r['id'], 'taken_at' => $r['taken_at']],
      q('SELECT id, ' . iso('taken_at') . ' AS taken_at FROM kv_backups ORDER BY taken_at DESC LIMIT 30')->fetchAll())]);

  case 'backup_get': {
    need_admin();
    $r = q('SELECT ' . iso('taken_at') . ' AS taken_at, data FROM kv_backups WHERE id = ?', [(int)($in['id'] ?? 0)])->fetch();
    if (!$r) fail('not_found', 404);
    out(['data' => ['taken_at' => $r['taken_at'], 'data' => json_decode($r['data'])]]);
  }

  case 'users_list':
    need_admin();
    out(['data' => array_map('user_out', q('SELECT * FROM users ORDER BY created_at, id')->fetchAll())]);

  case 'user_create': {
    need_admin();
    $un = clean_un($in['username'] ?? ''); $name = trim((string)($in['name'] ?? '')); $pw = (string)($in['password'] ?? '');
    $role = ($in['role'] ?? '') === 'admin' ? 'admin' : 'user';
    if ($name === '' || !valid_un($un)) fail('bad_username');
    if (strlen($pw) < 6) fail('short_password');
    if (q('SELECT 1 FROM users WHERE username = ?', [$un])->fetchColumn()) fail('username_taken', 409);
    try {
      q('INSERT INTO users (name, username, pw_hash, role, pages) VALUES (?, ?, ?, ?, ?)', [
        mb_substr($name, 0, 100), $un, password_hash($pw, PASSWORD_DEFAULT), $role, json_encode($role === 'admin' ? [] : clean_pages($in['pages'] ?? []))]);
    } catch (PDOException $e) { if ($e->getCode() === '23000') fail('username_taken', 409); throw $e; }
    out(['data' => ['id' => (string)db()->lastInsertId()]]);
  }

  case 'user_update': case 'user_reset': case 'user_delete': {
    $me = need_admin();
    $id = (int)($in['id'] ?? 0);
    $t = q('SELECT * FROM users WHERE id = ?', [$id])->fetch();
    if (!$t) fail('not_found', 404);

    if ($A === 'user_update') {
      $set = []; $p = [];
      if (array_key_exists('name', $in)) { $n = trim((string)$in['name']); if ($n === '') fail('bad_name'); $set[] = 'name = ?'; $p[] = mb_substr($n, 0, 100); }
      $role = array_key_exists('role', $in) ? (($in['role'] === 'admin') ? 'admin' : 'user') : null;
      if ($role !== null) { $set[] = 'role = ?'; $p[] = $role; }
      if ($role === 'admin') { $set[] = 'pages = ?'; $p[] = '[]'; }
      elseif (array_key_exists('pages', $in)) { $set[] = 'pages = ?'; $p[] = json_encode(clean_pages($in['pages'])); }
      $active = array_key_exists('active', $in) ? (bool)$in['active'] : null;
      if ($active !== null) { $set[] = 'active = ?'; $p[] = $active ? 1 : 0; }
      $losesAdmin = $t['role'] === 'admin' && $t['active'] && ($role === 'user' || $active === false);
      if ($losesAdmin && active_admins_except($id) < 1) fail('last_admin', 409);
      if ($set) { $p[] = $id; q('UPDATE users SET ' . implode(', ', $set) . ' WHERE id = ?', $p); }
      if ($active === false) q('DELETE FROM sessions WHERE user_id = ?', [$id]); // stopped = signed out everywhere
      out(['data' => true]);
    }
    if ($A === 'user_reset') {
      $pw = (string)($in['password'] ?? '');
      if (strlen($pw) < 6) fail('short_password');
      q('UPDATE users SET pw_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
      q('DELETE FROM sessions WHERE user_id = ?', [$id]);
      out(['data' => true]);
    }
    // delete
    if ($id === (int)$me['id']) fail('self', 409);
    if ($t['role'] === 'admin' && $t['active'] && active_admins_except($id) < 1) fail('last_admin', 409);
    q('DELETE FROM users WHERE id = ?', [$id]); // sessions go with it
    out(['data' => true]);
  }

  default:
    fail('unknown_action', 404);
  }
} catch (Throwable $e) {
  error_log('eagle api ' . $A . ': ' . $e->getMessage());
  fail('server_error', 500);
}
