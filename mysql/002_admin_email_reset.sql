-- Admin password recovery by email.
-- An admin links an email (confirmed with a code), and "forgot password" sends a 6-digit code to it.
-- Applied once by docker/migrate.php. Safe for existing data (adds a nullable column and two new tables).

ALTER TABLE users ADD COLUMN email VARCHAR(190) NULL AFTER username;
CREATE UNIQUE INDEX users_email ON users (email);

-- "forgot password" codes: one active code per user, only the SHA-256 is stored
CREATE TABLE IF NOT EXISTS pw_resets (
  user_id    INT UNSIGNED NOT NULL PRIMARY KEY,
  code_hash  CHAR(64)     NOT NULL,
  expires_at DATETIME     NOT NULL,
  sent_at    DATETIME     NOT NULL,
  tries      INT UNSIGNED NOT NULL DEFAULT 0,
  CONSTRAINT pw_resets_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=ascii;

-- codes that confirm a new recovery email before it is saved
CREATE TABLE IF NOT EXISTS email_codes (
  user_id    INT UNSIGNED NOT NULL PRIMARY KEY,
  email      VARCHAR(190) NOT NULL,
  code_hash  CHAR(64)     NOT NULL,
  expires_at DATETIME     NOT NULL,
  sent_at    DATETIME     NOT NULL,
  tries      INT UNSIGNED NOT NULL DEFAULT 0,
  CONSTRAINT email_codes_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
