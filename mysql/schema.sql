-- Eagle – MySQL schema (MySQL 8 / MariaDB 10.5+)
-- Same data shape as before: one row per localStorage key (fx_*), the value is the exact JSON
-- string the page writes. All permission checks live in api.php (the browser never talks to MySQL).
--
-- Apply once:  mysql -u root -p eagle < schema.sql
-- Any later change = a new file mysql/00N_name.sql (never edit this one after it is applied).

SET NAMES utf8mb4;

-- ───────────── users ─────────────
CREATE TABLE IF NOT EXISTS users (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL,
  username   VARCHAR(40)  NOT NULL,
  pw_hash    VARCHAR(255) NOT NULL,            -- password_hash() (bcrypt)
  role       ENUM('admin','user') NOT NULL DEFAULT 'user',
  pages      VARCHAR(500) NOT NULL DEFAULT '[]', -- JSON array of page names
  active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- login sessions: only the SHA-256 of the token is stored
CREATE TABLE IF NOT EXISTS sessions (
  token_hash CHAR(64)     NOT NULL PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  expires_at DATETIME     NOT NULL,
  KEY sessions_user (user_id),
  CONSTRAINT sessions_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=ascii;

-- failed logins per IP, for a simple lock-out
CREATE TABLE IF NOT EXISTS login_fails (
  ip      VARCHAR(45) NOT NULL PRIMARY KEY,
  n       INT UNSIGNED NOT NULL DEFAULT 0,
  last_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=ascii;

-- ───────────── data ─────────────
CREATE TABLE IF NOT EXISTS kv (
  `key`      VARCHAR(40)  NOT NULL PRIMARY KEY,
  value      LONGTEXT     NOT NULL,
  version    INT UNSIGNED NOT NULL DEFAULT 1,
  by_name    VARCHAR(100) NULL,               -- who saved last (shown in "X edited Y")
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- technical log of every save
CREATE TABLE IF NOT EXISTS kv_audit (
  id        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id   INT UNSIGNED NULL,
  user_name VARCHAR(100) NULL,
  `key`     VARCHAR(40)  NOT NULL,
  version   INT UNSIGNED NOT NULL,
  bytes     INT UNSIGNED NOT NULL,
  KEY kv_audit_at (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- readable operations log (name and time are set by the server)
CREATE TABLE IF NOT EXISTS oplog (
  id        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id   INT UNSIGNED NULL,
  user_name VARCHAR(100) NULL,
  w VARCHAR(100) NOT NULL DEFAULT '',
  a VARCHAR(100) NOT NULL DEFAULT '',
  n INT NOT NULL DEFAULT 0,
  d VARCHAR(1000) NOT NULL DEFAULT '',
  KEY oplog_at (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- daily full snapshot, kept 30 days (taken by api.php, no cron needed)
CREATE TABLE IF NOT EXISTS kv_backups (
  id       INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  taken_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  day      DATE     NOT NULL,
  data     LONGTEXT NOT NULL,                   -- JSON object {key: value}
  UNIQUE KEY kv_backups_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
