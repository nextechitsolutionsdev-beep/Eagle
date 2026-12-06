-- Assistant: questions it could not answer, so the admin can grow the guide (AS_GUIDE in index.html).
-- Only queries that match nothing are stored (never ones about pages the user may not open).
-- Applied once by docker/migrate.php. Safe for existing data (two new tables, nothing else changes).

CREATE TABLE IF NOT EXISTS unmatched_queries (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  qnorm     VARCHAR(120) NOT NULL,
  qraw      VARCHAR(160) NOT NULL,
  role      VARCHAR(10)  NOT NULL,
  hits      INT UNSIGNED NOT NULL DEFAULT 1,
  first_at  DATETIME     NOT NULL,
  last_at   DATETIME     NOT NULL,
  UNIQUE KEY unmatched_q (qnorm, role),
  KEY unmatched_hits (hits, last_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- per-user rate limit for logging (a small window counter)
CREATE TABLE IF NOT EXISTS unmatched_rate (
  user_id  INT UNSIGNED NOT NULL PRIMARY KEY,
  n        INT UNSIGNED NOT NULL DEFAULT 0,
  win_at   DATETIME     NOT NULL,
  CONSTRAINT unmatched_rate_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=ascii;
