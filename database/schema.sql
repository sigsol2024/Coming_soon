-- ClikEssence Coming Soon baseline schema.
-- Import this file after selecting the target database in phpMyAdmin.
-- All statements are additive and safe to re-import. Existing rows are not deleted.

CREATE TABLE IF NOT EXISTS waitlist (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    role VARCHAR(20) NOT NULL,
    email VARCHAR(160) NOT NULL,
    phone VARCHAR(20) NOT NULL,
    created_at VARCHAR(40) NOT NULL,
    admin_notified_at VARCHAR(80) NULL,
    confirmation_sent_at VARCHAR(80) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY waitlist_email_role (email, role),
    KEY waitlist_role_created (role, created_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS waitlist_rate_limits (
    ip_hash CHAR(64) NOT NULL,
    window_started_at INT UNSIGNED NOT NULL,
    attempt_count TINYINT UNSIGNED NOT NULL,
    updated_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (ip_hash),
    KEY waitlist_rate_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS waitlist_admin_login_limits (
    ip_hash CHAR(64) NOT NULL,
    window_started_at INT UNSIGNED NOT NULL,
    failed_attempt_count TINYINT UNSIGNED NOT NULL,
    updated_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (ip_hash),
    KEY waitlist_admin_login_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS waitlist_admins (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(160) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    credential_version INT UNSIGNED NOT NULL DEFAULT 1,
    must_change_password TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    last_login_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY waitlist_admin_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- First-import demo account. It is locked to the profile page until its password is changed.
INSERT INTO waitlist_admins (email, password_hash, credential_version, created_at, updated_at)
SELECT
    'admin@clikessence.local',
    '$2y$10$RCe6evuO0CZQvHAu9omAp.EWdYoV.4vldrn09I9FrmdyTqforWpRq',
    1,
    UTC_TIMESTAMP(),
    UTC_TIMESTAMP()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM waitlist_admins);

CREATE TABLE IF NOT EXISTS schema_migrations (
    migration_id VARCHAR(190) NOT NULL,
    status VARCHAR(16) NOT NULL,
    started_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    error_message TEXT NULL,
    PRIMARY KEY (migration_id),
    KEY schema_migrations_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
