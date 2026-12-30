CREATE TABLE IF NOT EXISTS psg_catalog (
    program_code VARCHAR(32) NOT NULL PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    cmo_basis VARCHAR(128) NOT NULL,
    institute_code VARCHAR(32) NOT NULL,
    total_units INT NOT NULL DEFAULT 0,
    is_custom TINYINT(1) NOT NULL DEFAULT 0,
    metadata_json JSON NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS instrument_sections (
    section_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    part_type ENUM('PART_I', 'PART_II') NOT NULL,
    section_code VARCHAR(64) NOT NULL UNIQUE,
    section_order TINYINT UNSIGNED NOT NULL,
    title VARCHAR(255) NOT NULL,
    governing_basis VARCHAR(255) NOT NULL,
    pic_code VARCHAR(16) NULL,
    shared_across_programs TINYINT(1) NOT NULL DEFAULT 0,
    required_evidence_json JSON NOT NULL,
    thresholds_json JSON NOT NULL,
    CONSTRAINT fk_inst_sec_pic FOREIGN KEY (pic_code) REFERENCES pic_deliverable_mappings (pic_code) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS application_instrument_rows (
    row_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    section_id BIGINT UNSIGNED NOT NULL,
    status ENUM('PENDING', 'COMPLIED', 'NOT_COMPLIED') NOT NULL DEFAULT 'PENDING',
    severity ENUM('NONE', 'CMO_DEFICIENCY', 'QA_ADVISORY') NOT NULL DEFAULT 'NONE',
    drive_url VARCHAR(512) NULL,
    evidence_notes TEXT NULL,
    inherit_override TINYINT(1) NOT NULL DEFAULT 0,
    updated_by_officer_id BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_app_section (application_id, section_id),
    CONSTRAINT fk_app_row_app FOREIGN KEY (application_id) REFERENCES applications (application_id) ON DELETE CASCADE,
    CONSTRAINT fk_app_row_sec FOREIGN KEY (section_id) REFERENCES instrument_sections (section_id) ON DELETE RESTRICT,
    CONSTRAINT fk_app_row_off FOREIGN KEY (updated_by_officer_id) REFERENCES officers (officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS application_statutory_blockers (
    blocker_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    blocker_code VARCHAR(16) NOT NULL,
    blocker_name VARCHAR(255) NOT NULL,
    rule_summary TEXT NOT NULL,
    status ENUM('UNVERIFIED', 'CLEARED', 'BLOCKED') NOT NULL DEFAULT 'UNVERIFIED',
    evidence_ref VARCHAR(512) NULL,
    updated_by_officer_id BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_app_blocker (application_id, blocker_code),
    CONSTRAINT fk_app_blk_app FOREIGN KEY (application_id) REFERENCES applications (application_id) ON DELETE CASCADE,
    CONSTRAINT fk_app_blk_off FOREIGN KEY (updated_by_officer_id) REFERENCES officers (officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS application_supplemental_checks (
    check_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    parent_section_code VARCHAR(64) NOT NULL,
    check_code VARCHAR(64) NOT NULL,
    label VARCHAR(255) NOT NULL,
    required_stage ENUM('ALL', 'GP', 'GR_OR_RENEWAL') NOT NULL DEFAULT 'ALL',
    status ENUM('PENDING', 'COMPLIED', 'NOT_COMPLIED') NOT NULL DEFAULT 'PENDING',
    evidence_ref VARCHAR(512) NULL,
    updated_by_officer_id BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_app_supp_check (application_id, check_code),
    CONSTRAINT fk_app_supp_app FOREIGN KEY (application_id) REFERENCES applications (application_id) ON DELETE CASCADE,
    CONSTRAINT fk_app_supp_off FOREIGN KEY (updated_by_officer_id) REFERENCES officers (officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
