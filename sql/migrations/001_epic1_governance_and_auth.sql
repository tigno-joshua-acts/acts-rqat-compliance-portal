-- Epic 1: Institutional Governance, Dual-Hat Roster, Zero-Email Auth, TOTP, Sessions & Intake
-- Single-owner schema: actscolleges_rqat_*

CREATE TABLE IF NOT EXISTS institutes (
    institute_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(16) NOT NULL UNIQUE,
    name VARCHAR(190) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS officers (
    officer_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(160) NOT NULL UNIQUE,
    institutional_title VARCHAR(160) NOT NULL,
    institute_id BIGINT UNSIGNED NULL,
    dual_hat_conflict_keys JSON NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_officers_institute FOREIGN KEY (institute_id) REFERENCES institutes(institute_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS officer_roles (
    officer_role_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    officer_id BIGINT UNSIGNED NOT NULL,
    role_code VARCHAR(40) NOT NULL,
    institute_scope VARCHAR(16) NULL,
    valid_until DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_officer_role_scope (officer_id, role_code, institute_scope),
    CONSTRAINT fk_officer_roles_officer FOREIGN KEY (officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pic_deliverable_mappings (
    mapping_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pic_code VARCHAR(16) NOT NULL UNIQUE,
    officer_id BIGINT UNSIGNED NOT NULL,
    letter_ref VARCHAR(64) NOT NULL,
    assigned_areas_json JSON NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_pic_mapping_officer FOREIGN KEY (officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_credentials (
    credential_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    officer_id BIGINT UNSIGNED NOT NULL UNIQUE,
    login_id VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
    activated_at DATETIME NOT NULL,
    password_updated_at DATETIME NOT NULL,
    CONSTRAINT fk_auth_cred_officer FOREIGN KEY (officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_activation_tokens (
    token_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    officer_id BIGINT UNSIGNED NOT NULL,
    login_id VARCHAR(190) NOT NULL,
    purpose ENUM('ACTIVATE', 'RESET') NOT NULL,
    token_hash_sha256 CHAR(64) NOT NULL UNIQUE,
    issued_by_officer_id BIGINT UNSIGNED NULL,
    expires_at DATETIME NOT NULL,
    consumed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_activation_lookup (officer_id, purpose, expires_at),
    CONSTRAINT fk_activation_officer FOREIGN KEY (officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT,
    CONSTRAINT fk_activation_issuer FOREIGN KEY (issued_by_officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_totp_secrets (
    totp_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    officer_id BIGINT UNSIGNED NOT NULL UNIQUE,
    encrypted_secret TEXT NOT NULL,
    iv_b64 VARCHAR(32) NOT NULL,
    tag_b64 VARCHAR(32) NOT NULL,
    last_used_time_slice BIGINT NOT NULL DEFAULT 0,
    is_verified TINYINT(1) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_totp_officer FOREIGN KEY (officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_recovery_codes (
    recovery_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    officer_id BIGINT UNSIGNED NOT NULL,
    code_hash VARCHAR(255) NOT NULL,
    used_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_recovery_officer (officer_id, used_at),
    CONSTRAINT fk_recovery_officer FOREIGN KEY (officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_rate_limits (
    rate_key VARCHAR(190) NOT NULL PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    locked_until DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_sessions (
    session_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    officer_id BIGINT UNSIGNED NOT NULL,
    token_hash_sha256 CHAR(64) NOT NULL UNIQUE,
    csrf_token CHAR(64) NOT NULL,
    ip_address VARCHAR(64) NOT NULL,
    user_agent VARCHAR(255) NOT NULL,
    idle_expires_at DATETIME NOT NULL,
    abs_expires_at DATETIME NOT NULL,
    step_up_verified_at DATETIME NULL,
    revoked_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_sessions_officer (officer_id, revoked_at),
    CONSTRAINT fk_sessions_officer FOREIGN KEY (officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS security_audit_logs (
    audit_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_officer_id BIGINT UNSIGNED NULL,
    target_officer_id BIGINT UNSIGNED NULL,
    event_type VARCHAR(64) NOT NULL,
    detail_json JSON NULL,
    ip_address VARCHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_audit_event (event_type, created_at),
    CONSTRAINT fk_audit_actor FOREIGN KEY (actor_officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT,
    CONSTRAINT fk_audit_target FOREIGN KEY (target_officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS institution_profile (
    institution_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institution_code VARCHAR(32) NOT NULL UNIQUE,
    institution_name VARCHAR(255) NOT NULL,
    short_name VARCHAR(64) NOT NULL,
    sec_reg_no VARCHAR(80) NOT NULL DEFAULT '',
    sec_purpose_verified TINYINT(1) NOT NULL DEFAULT 0,
    campus_tenure_type ENUM('TCT', 'LEASE_5YR') NOT NULL DEFAULT 'TCT',
    lease_expiry DATE NULL,
    educational_occupancy_cert_no VARCHAR(80) NOT NULL DEFAULT '',
    authorized_president_signatory VARCHAR(160) NOT NULL DEFAULT '',
    board_sec_cert_ref VARCHAR(120) NOT NULL DEFAULT '',
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS statutory_permits (
    permit_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institution_id BIGINT UNSIGNED NOT NULL,
    permit_type ENUM('SEC', 'TCT_OR_LEASE', 'LGU_EDUC_OCCUPANCY', 'FSIC', 'SANITARY') NOT NULL,
    reference_no VARCHAR(120) NOT NULL DEFAULT '',
    is_provisional TINYINT(1) NOT NULL DEFAULT 0,
    issued_date DATE NULL,
    expiry_date DATE NULL,
    status ENUM('VERIFIED', 'STATUTORY_BLOCKER') NOT NULL DEFAULT 'STATUTORY_BLOCKER',
    notes VARCHAR(255) NOT NULL DEFAULT '',
    UNIQUE KEY uq_inst_permit (institution_id, permit_type),
    CONSTRAINT fk_permit_inst FOREIGN KEY (institution_id) REFERENCES institution_profile(institution_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS applications (
    application_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    institution_id BIGINT UNSIGNED NOT NULL,
    institute_id BIGINT UNSIGNED NOT NULL,
    program_code VARCHAR(32) NOT NULL,
    program_title VARCHAR(190) NOT NULL,
    cmo_basis VARCHAR(80) NOT NULL,
    stage ENUM('GP', 'PRE_ISSUANCE', 'RENEWAL', 'GR') NOT NULL DEFAULT 'GP',
    modality ENUM('ONSITE', 'BLENDED', 'ODEL') NOT NULL DEFAULT 'ONSITE',
    online_ratio TINYINT UNSIGNED NOT NULL DEFAULT 0,
    lab_shop_ojt_onsite TINYINT(1) NOT NULL DEFAULT 1,
    has_existing_residential_gr_or_copc TINYINT(1) NOT NULL DEFAULT 0,
    chedro_notice_date DATE NULL,
    target_opening_date DATE NULL,
    lead_application_id BIGINT UNSIGNED NULL,
    status ENUM('DRAFT', 'GATE_HOLD', 'READY_FOR_FILING', 'HELD_IN_ABEYANCE', 'GRANTED') NOT NULL DEFAULT 'DRAFT',
    created_by_officer_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_app_inst FOREIGN KEY (institution_id) REFERENCES institution_profile(institution_id) ON DELETE RESTRICT,
    CONSTRAINT fk_app_institute FOREIGN KEY (institute_id) REFERENCES institutes(institute_id) ON DELETE RESTRICT,
    CONSTRAINT fk_app_lead FOREIGN KEY (lead_application_id) REFERENCES applications(application_id) ON DELETE SET NULL,
    CONSTRAINT fk_app_creator FOREIGN KEY (created_by_officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS application_payments_bonds (
    payment_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    fee_type ENUM('APPLICATION_FEE', 'INSPECTION_FEE', 'SCHOOL_BOND') NOT NULL,
    amount_php DECIMAL(12, 2) NOT NULL,
    or_number VARCHAR(80) NOT NULL DEFAULT '',
    chedro_confirmation_ref VARCHAR(120) NOT NULL DEFAULT '',
    hard_deadline DATE NULL,
    paid_date DATE NULL,
    verified TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_app_fee_type (application_id, fee_type),
    CONSTRAINT fk_payment_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
