-- Chor-Archiv: Datenbankschema
-- Abweichungen von der ursprünglichen Spezifikation:
--   * users.email ist NULL-fähig (Anonymisierung), UNIQUE erlaubt mehrere NULL-Werte.
--   * users.anonymized_at markiert anonymisierte (gelöschte) Benutzer.
--   * users.session_version invalidiert bestehende Sessions (z. B. nach Passwortänderung).
--   * password_resets.type unterscheidet Reset (60 Min.) und Einladung (7 Tage).
--   * login_attempts für Rate-Limiting von Login und Reset-Anfragen.
--   * remember_tokens für „Angemeldet bleiben“ (30 Tage Inaktivität, pro Gerät).

CREATE DATABASE IF NOT EXISTS chor_archiv
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE chor_archiv;

CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) DEFAULT NULL UNIQUE,
    name VARCHAR(150) DEFAULT NULL,
    password_hash VARCHAR(255) DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    can_manage_files TINYINT(1) NOT NULL DEFAULT 0,
    can_add_songs TINYINT(1) NOT NULL DEFAULT 0,
    can_manage_users TINYINT(1) NOT NULL DEFAULT 0,
    session_version INT UNSIGNED NOT NULL DEFAULT 1,
    anonymized_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE password_resets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    type ENUM('reset', 'invite') NOT NULL DEFAULT 'reset',
    token_hash CHAR(64) NOT NULL, -- SHA-256 Hash des Klartext-Tokens
    expires_at DATETIME NOT NULL,
    used_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_token_hash (token_hash),
    CONSTRAINT fk_reset_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE login_attempts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    action VARCHAR(20) NOT NULL,          -- 'login' oder 'reset'
    key_hash CHAR(64) NOT NULL,           -- SHA-256 von IP bzw. IP+E-Mail (keine Klartextdaten)
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_attempt_lookup (action, key_hash, attempted_at),
    INDEX idx_attempted_at (attempted_at)
) ENGINE=InnoDB;

CREATE TABLE remember_tokens (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    selector CHAR(24) NOT NULL UNIQUE,    -- Öffentlicher Bezeichner (12 Bytes hex)
    validator_hash CHAR(64) NOT NULL,     -- SHA-256 Hash des 32-Byte-Validators
    expires_at DATETIME NOT NULL,         -- Gleitend: 30 Tage ab letzter Aktivität
    last_used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_remember_user (user_id),
    INDEX idx_remember_expires (expires_at),
    CONSTRAINT fk_remember_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE songs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    artist VARCHAR(255) DEFAULT NULL,
    arranger VARCHAR(255) DEFAULT NULL,
    tags VARCHAR(255) DEFAULT NULL, -- Kommagetrennte Tags, z.B. "Konzert 2024, Weihnachten"
    created_by INT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_title (title),
    CONSTRAINT fk_song_creator
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE files (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    song_id INT UNSIGNED NOT NULL,
    display_name VARCHAR(255) NOT NULL,
    original_filename VARCHAR(255) NOT NULL, -- Eindeutig pro Lied (ggf. mit _2, _3 Suffix)
    stored_filename VARCHAR(64) NOT NULL,    -- UUID + Endung auf dem Dateisystem
    mime_type VARCHAR(100) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    uploaded_by INT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_song_filename (song_id, original_filename),
    CONSTRAINT fk_file_song
        FOREIGN KEY (song_id) REFERENCES songs(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_file_uploader
        FOREIGN KEY (uploaded_by) REFERENCES users(id)
        ON DELETE SET NULL
) ENGINE=InnoDB;
