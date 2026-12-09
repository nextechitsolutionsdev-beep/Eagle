<?php
// Eagle – server API (PHP 8 + MySQL). Replaces Supabase: login, permissions, saving with
// version check, users, operations log and daily backups.
// Every request: POST api.php?a=<action> with a JSON body of that action's fields
// Signed-in requests send the header  X-Eagle-Token: <token>
// Reply: JSON. On error: {"error": "<code>"} with an HTTP status.
//
// CLI:  php api.php backup                            → take today's backup now (optional, for cron)
//       php api.php reset-password <username> <new>   → last-resort password reset from the server terminal
//
// Admin password recovery by email needs SMTP settings (env vars, or smtp_* keys in eagle-config.php):
//   EAGLE_SMTP_HOST, EAGLE_SMTP_PORT (465 = SSL, 587 = STARTTLS), EAGLE_SMTP_USER, EAGLE_SMTP_PASS,
//   EAGLE_SMTP_FROM (defaults to the user), EAGLE_SMTP_NAME (defaults to "Eagle")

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
    case 'fx_cl': case 'fx_stock': return ['clients', 'inventory', 'supaccts', 'cutting'];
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
    case 'fx_set': case 'fx_stock': return ['inventory']; // fx_stock = manual finished-product stock (was fx_cl.stock)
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
    'email' => $u['email'] ?? null,
    'created_at' => $u['created_at'] ?? null,
  ];
}
function clean_email($s): string { return strtolower(trim((string)$s)); }
function valid_email(string $e): bool { return strlen($e) <= 190 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false; }

// simple per-IP lock-out, shared by login and the email codes. $kind keeps the counters apart.
function ip_key(string $kind): string { return substr(($kind === '' ? '' : $kind . ':') . client_ip(), 0, 45); }
function ip_locked(string $kind, int $max): bool {
  $f = q('SELECT n, last_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE AS recent FROM login_fails WHERE ip = ?', [ip_key($kind)])->fetch();
  return $f && $f['recent'] && (int)$f['n'] >= $max;
}
function ip_fail(string $kind): void {
  q('INSERT INTO login_fails (ip, n, last_at) VALUES (?, 1, UTC_TIMESTAMP())
     ON DUPLICATE KEY UPDATE n = IF(last_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE, n + 1, 1), last_at = UTC_TIMESTAMP()', [ip_key($kind)]);
}

// ───────────── email (plain SMTP, no extra libraries) ─────────────
function smtp_cfg(): ?array {
  global $CFG;
  $g = function (string $k, string $d = '') use ($CFG): string {
    $v = getenv('EAGLE_SMTP_' . strtoupper($k));
    return (string)($v !== false && $v !== '' ? $v : ($CFG['smtp_' . $k] ?? $d));
  };
  $host = $g('host');
  if ($host === '') return null;
  $user = $g('user');
  return ['host' => $host, 'port' => (int)($g('port') ?: '465'), 'user' => $user, 'pass' => $g('pass'),
          'from' => $g('from') ?: $user, 'name' => $g('name') ?: 'Eagle'];
}
function send_mail(string $to, string $subject, string $text): bool {
  $c = smtp_cfg();
  if (!$c || !valid_email($to) || !valid_email($c['from'])) return false;
  $ssl = $c['port'] === 465;
  $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $c['host']]]);
  $s = @stream_socket_client(($ssl ? 'ssl://' : 'tcp://') . $c['host'] . ':' . $c['port'], $en, $es, 15, STREAM_CLIENT_CONNECT, $ctx);
  if (!$s) { error_log('eagle mail: connect failed: ' . $es); return false; }
  stream_set_timeout($s, 20);
  $read = function () use ($s): string {
    $all = '';
    while (($l = fgets($s, 2048)) !== false) { $all .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; }
    return $all;
  };
  // sends one line (never logged: it may hold the password) and checks the reply code
  $cmd = function (?string $line, array $ok) use ($s, $read): string {
    if ($line !== null) fwrite($s, $line . "\r\n");
    $r = $read();
    if (!in_array(substr($r, 0, 3), $ok, true)) throw new RuntimeException('smtp replied: ' . trim(substr($r, 0, 200)));
    return $r;
  };
  try {
    $cmd(null, ['220']);
    $ehlo = $cmd('EHLO eagle', ['250']);
    if (!$ssl) {
      if (stripos($ehlo, 'STARTTLS') !== false) {
        $cmd('STARTTLS', ['220']);
        if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('tls failed');
        $cmd('EHLO eagle', ['250']);
      } elseif (!in_array($c['host'], ['127.0.0.1', 'localhost'], true)) {
        throw new RuntimeException('server has no STARTTLS; refusing to send the password in clear text');
      }
    }
    if ($c['user'] !== '') {
      $cmd('AUTH LOGIN', ['334']);
      $cmd(base64_encode($c['user']), ['334']);
      $cmd(base64_encode($c['pass']), ['235']);
    }
    $cmd('MAIL FROM:<' . $c['from'] . '>', ['250']);
    $cmd('RCPT TO:<' . $to . '>', ['250', '251']);
    $cmd('DATA', ['354']);
    $b = fn(string $x): string => '=?UTF-8?B?' . base64_encode($x) . '?=';
    $dom = substr(strrchr($c['from'], '@'), 1);
    $msg = 'From: ' . $b($c['name']) . ' <' . $c['from'] . ">\r\n"
         . 'To: <' . $to . ">\r\n"
         . 'Subject: ' . $b($subject) . "\r\n"
         . 'Date: ' . date('r') . "\r\n"
         . 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $dom . ">\r\n"
         . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
         . chunk_split(base64_encode($text));
    $cmd($msg . '.', ['250']);
    try { $cmd('QUIT', ['221']); } catch (Throwable $e) { /* the mail was already accepted */ }
  } catch (Throwable $e) {
    error_log('eagle mail: ' . $e->getMessage());
    fclose($s);
    return false;
  }
  fclose($s);
  return true;
}
function code_hash(int $uid, string $code): string { return hash('sha256', $uid . ':' . $code); }
function new_code(): string { return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT); }
// the active admin who owns this username or recovery email, or false
function admin_by_login(string $login) {
  $login = strtolower(trim($login));
  if ($login === '') return false;
  return q("SELECT * FROM users WHERE role = 'admin' AND active = 1 AND email IS NOT NULL AND (username = ? OR email = ?) LIMIT 1", [$login, $login])->fetch();
}
function clean_un($s): string { return strtolower(trim((string)$s)); }
// Duplicate key for assistant queries: same Arabic letter unification as asBasic() in index.html.
function asq_norm(string $s): string {
  $s = mb_strtolower($s);
  $s = preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', $s);
  $s = strtr($s, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي', 'ء' => '',
    '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
  $s = preg_replace('/[^\x{0600}-\x{06FF}a-z0-9]+|[\x{060C}\x{061B}\x{061F}]/u', ' ', $s);
  $s = preg_replace('/(.)\1{2,}/u', '$1', $s);
  return mb_substr(trim(preg_replace('/\s+/u', ' ', $s)), 0, 120);
}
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
  if (($argv[1] ?? '') === 'reset-password') {
    $un = clean_un($argv[2] ?? ''); $pw = (string)($argv[3] ?? '');
    if (!valid_un($un) || strlen($pw) < 6) { echo "usage: php api.php reset-password <username> <new password, 6+ chars>\n"; exit(1); }
    $u = q('SELECT id FROM users WHERE username = ?', [$un])->fetch();
    if (!$u) { echo "no user named $un\n"; exit(1); }
    q('UPDATE users SET pw_hash = ?, active = 1 WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
    q('DELETE FROM sessions WHERE user_id = ?', [$u['id']]);
    echo "ok: password changed for $un\n"; exit(0);
  }
  echo "usage: php api.php backup | php api.php reset-password <username> <new password>\n"; exit(1);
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

  // ── forgot password (admins with a confirmed recovery email only) ──
  // step 1: send a 6-digit code. The reply is the same whether or not the account exists.
  case 'forgot': {
    if (!smtp_cfg()) fail('mail_off', 503);
    if (ip_locked('rs', 5)) fail('locked', 429);
    ip_fail('rs'); // at most 5 requests per 15 minutes from one place
    $u = admin_by_login((string)($in['login'] ?? ''));
    if ($u) {
      $recent = q('SELECT sent_at > UTC_TIMESTAMP() - INTERVAL 60 SECOND FROM pw_resets WHERE user_id = ?', [$u['id']])->fetchColumn();
      if (!$recent) {
        $code = new_code();
        q('INSERT INTO pw_resets (user_id, code_hash, expires_at, sent_at, tries) VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL 15 MINUTE, UTC_TIMESTAMP(), 0)
           ON DUPLICATE KEY UPDATE code_hash = VALUES(code_hash), expires_at = VALUES(expires_at), sent_at = VALUES(sent_at), tries = 0',
          [$u['id'], code_hash((int)$u['id'], $code)]);
        $ok = send_mail($u['email'], 'Eagle – كود تغيير الباسورد',
          "أهلاً {$u['name']}،\n\nالكود بتاع تغيير باسورد Eagle:\n\n    $code\n\nالكود شغال 15 دقيقة بس.\n"
          . "لو إنت مطلبتش تغيير الباسورد، تجاهل الرسالة دي، والباسورد بتاعك هيفضل زي ما هو.\n");
        if (!$ok) { q('DELETE FROM pw_resets WHERE user_id = ?', [$u['id']]); fail('mail_failed', 502); }
      }
    }
    out(['data' => true]);
  }

  // step 2: the code + a new password → password changed, other devices signed out, signed in here
  case 'forgot_reset': {
    if (ip_locked('rc', 10)) fail('locked', 429);
    $code = (string)preg_replace('/\D/', '', (string)($in['code'] ?? '')); $pw = (string)($in['password'] ?? '');
    if (strlen($pw) < 6) fail('short_password');
    $u = admin_by_login((string)($in['login'] ?? ''));
    $r = $u ? q('SELECT code_hash, tries, expires_at > UTC_TIMESTAMP() AS live FROM pw_resets WHERE user_id = ?', [$u['id']])->fetch() : false;
    if (!$r || !$r['live'] || (int)$r['tries'] >= 5 || !hash_equals($r['code_hash'], code_hash((int)$u['id'], $code))) {
      ip_fail('rc');
      if ($r) q('UPDATE pw_resets SET tries = tries + 1 WHERE user_id = ?', [$u['id']]);
      fail('bad_code', 400);
    }
    q('UPDATE users SET pw_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
    q('DELETE FROM pw_resets WHERE user_id = ?', [$u['id']]);
    q('DELETE FROM sessions WHERE user_id = ?', [$u['id']]);
    q('DELETE FROM login_fails WHERE ip IN (?, ?)', [ip_key(''), ip_key('rc')]);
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

  // ── admin's recovery email: send a code to the new address, saved only after the code comes back ──
  case 'email_start': {
    $me = need_admin();
    $email = clean_email($in['email'] ?? ''); $pw = (string)($in['password'] ?? '');
    $h = q('SELECT pw_hash FROM users WHERE id = ?', [$me['id']])->fetchColumn();
    if (!$h || !password_verify($pw, $h)) fail('wrong_password', 403);
    if ($email === '') { // remove the recovery email
      q('UPDATE users SET email = NULL WHERE id = ?', [$me['id']]);
      q('DELETE FROM email_codes WHERE user_id = ?', [$me['id']]);
      out(['data' => 'removed']);
    }
    if (!valid_email($email)) fail('bad_email');
    if (q('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$email, $me['id']])->fetchColumn()) fail('email_taken', 409);
    if (!smtp_cfg()) fail('mail_off', 503);
    if (q('SELECT sent_at > UTC_TIMESTAMP() - INTERVAL 60 SECOND FROM email_codes WHERE user_id = ?', [$me['id']])->fetchColumn()) fail('too_soon', 429);
    $code = new_code();
    q('INSERT INTO email_codes (user_id, email, code_hash, expires_at, sent_at, tries) VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL 15 MINUTE, UTC_TIMESTAMP(), 0)
       ON DUPLICATE KEY UPDATE email = VALUES(email), code_hash = VALUES(code_hash), expires_at = VALUES(expires_at), sent_at = VALUES(sent_at), tries = 0',
      [$me['id'], $email, code_hash((int)$me['id'], $code)]);
    $ok = send_mail($email, 'Eagle – تأكيد إيميل الاسترجاع',
      "أهلاً {$me['name']}،\n\nالكود بتاع تأكيد إيميل الاسترجاع في Eagle:\n\n    $code\n\n"
      . "اكتبه في السيستم عشان نربط الإيميل ده بحسابك. الكود شغال 15 دقيقة.\n"
      . "لو الطلب ده مش منك، تجاهل الرسالة دي.\n");
    if (!$ok) { q('DELETE FROM email_codes WHERE user_id = ?', [$me['id']]); fail('mail_failed', 502); }
    out(['data' => 'sent']);
  }

  case 'email_confirm': {
    $me = need_admin();
    $code = (string)preg_replace('/\D/', '', (string)($in['code'] ?? ''));
    $r = q('SELECT email, code_hash, tries, expires_at > UTC_TIMESTAMP() AS live FROM email_codes WHERE user_id = ?', [$me['id']])->fetch();
    if (!$r || !$r['live'] || (int)$r['tries'] >= 5 || !hash_equals($r['code_hash'], code_hash((int)$me['id'], $code))) {
      if ($r) q('UPDATE email_codes SET tries = tries + 1 WHERE user_id = ?', [$me['id']]);
      fail('bad_code', 400);
    }
    try { q('UPDATE users SET email = ? WHERE id = ?', [$r['email'], $me['id']]); }
    catch (PDOException $e) { if ($e->getCode() === '23000') fail('email_taken', 409); throw $e; }
    q('DELETE FROM email_codes WHERE user_id = ?', [$me['id']]);
    out(['data' => $r['email']]);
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

  // Assistant query it could not answer (the page sends only no-match queries, never restricted ones).
  // Caps: 160 chars, 30 logs per user per hour, 500 distinct rows in total (old rows still count hits).
  case 'asq_add': {
    $me = need_user();
    $q = $in['q'] ?? '';
    if (!is_string($q)) fail('bad_query');
    $raw = trim(preg_replace('/\s+/u', ' ', mb_substr($q, 0, 160)));
    $norm = asq_norm($raw);
    if ($norm === '') fail('bad_query');
    $pdo = db(); $pdo->beginTransaction();
    $r = q('SELECT n, win_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR AS fresh FROM unmatched_rate WHERE user_id = ? FOR UPDATE', [$me['id']])->fetch();
    if ($r && $r['fresh'] && (int)$r['n'] >= 30) { $pdo->rollBack(); fail('rate_limited', 429); }
    q('INSERT INTO unmatched_rate (user_id, n, win_at) VALUES (?, 1, UTC_TIMESTAMP())
       ON DUPLICATE KEY UPDATE n = IF(win_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR, n + 1, 1),
                               win_at = IF(win_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR, win_at, UTC_TIMESTAMP())', [$me['id']]);
    $role = $me['role'] === 'admin' ? 'admin' : 'user';
    $hit = q('UPDATE unmatched_queries SET hits = hits + 1, qraw = ?, last_at = UTC_TIMESTAMP() WHERE qnorm = ? AND role = ?', [$raw, $norm, $role])->rowCount();
    if (!$hit && (int)q('SELECT COUNT(*) FROM unmatched_queries')->fetchColumn() < 500) {
      q('INSERT IGNORE INTO unmatched_queries (qnorm, qraw, role, first_at, last_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())', [$norm, $raw, $role]);
    }
    $pdo->commit();
    out(['data' => true]);
  }

  // ── admin only ──
  case 'asq_list':
    need_admin();
    out(['data' => array_map(fn($r) => ['id' => (int)$r['id'], 'q' => $r['qraw'], 'role' => $r['role'], 'hits' => (int)$r['hits'], 'last_at' => $r['last_at']],
      q('SELECT id, qraw, role, hits, ' . iso('last_at') . ' AS last_at FROM unmatched_queries ORDER BY hits DESC, last_at DESC LIMIT 200')->fetchAll())]);

  case 'asq_del':
    need_admin();
    q('DELETE FROM unmatched_queries WHERE id = ?', [(int)($in['id'] ?? 0)]);
    out(['data' => true]);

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
