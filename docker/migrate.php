<?php
// Runs on every container start.
// 1) waits for the database (it may start after the app),
// 2) applies mysql/schema.sql (all CREATE TABLE IF NOT EXISTS, safe to repeat),
// 3) applies each later file mysql/0NN_name.sql once, recorded in schema_migrations.
// Usage: php migrate.php [path/to/mysql]
declare(strict_types=1);

$dir = $argv[1] ?? __DIR__ . '/mysql';
$h = getenv('EAGLE_DB_HOST') ?: '127.0.0.1'; $port = (int)(getenv('EAGLE_DB_PORT') ?: 3306);
$name = getenv('EAGLE_DB_NAME'); $user = getenv('EAGLE_DB_USER') ?: ''; $pass = getenv('EAGLE_DB_PASS') ?: '';
if (!$name) { fwrite(STDERR, "migrate: EAGLE_DB_NAME is not set\n"); exit(1); }

$pdo = null;
for ($i = 1; $i <= 30; $i++) {
  try {
    $pdo = new PDO("mysql:host=$h;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    break;
  } catch (PDOException $e) {
    fwrite(STDERR, "migrate: waiting for database ($i/30): " . $e->getMessage() . "\n");
    sleep(2);
  }
}
if (!$pdo) { fwrite(STDERR, "migrate: database not reachable\n"); exit(1); }

function run_sql(PDO $pdo, string $file): void {
  $sql = preg_replace('/^\s*--.*$/m', '', (string)file_get_contents($file));
  foreach (preg_split('/;\s*(\n|$)/', $sql) as $stmt) {
    if (trim($stmt) !== '') $pdo->exec($stmt);
  }
}

run_sql($pdo, "$dir/schema.sql");
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name VARCHAR(100) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)');
$done = $pdo->query('SELECT name FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$files = glob("$dir/[0-9][0-9][0-9]_*.sql") ?: [];
sort($files);
foreach ($files as $f) {
  $n = basename($f);
  if (in_array($n, $done, true)) continue;
  run_sql($pdo, $f);
  $pdo->prepare('INSERT INTO schema_migrations (name) VALUES (?)')->execute([$n]);
  echo "migrate: applied $n\n";
}
echo "migrate: database ready\n";
