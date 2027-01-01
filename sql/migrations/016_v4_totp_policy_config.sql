-- 016_v4_totp_policy_config.sql: Super-Admin-configurable TOTP enforcement policy (default: super_admin_only)
CREATE TABLE IF NOT EXISTS v4_system_settings (
    setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
    setting_value VARCHAR(255) NOT NULL,
    updated_by_officer_id BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_v4_settings_officer FOREIGN KEY (updated_by_officer_id) REFERENCES officers(officer_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO v4_system_settings (setting_key, setting_value)
VALUES ('totp_enforcement_mode', 'super_admin_only');
