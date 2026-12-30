-- Epic 8: Longitudinal GP -> Pre-Issuance -> Renewal -> GR Roadmap

CREATE TABLE IF NOT EXISTS pre_issuance_conversions (
    conversion_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    full_name VARCHAR(160) NOT NULL,
    role_label VARCHAR(80) NOT NULL,
    commitment_ref VARCHAR(120) NOT NULL,
    notarized_contract_ref VARCHAR(120) NOT NULL DEFAULT '',
    resignation_clearance_ref VARCHAR(120) NOT NULL DEFAULT '',
    file_201_ref VARCHAR(120) NOT NULL DEFAULT '',
    payroll_plantilla_ref VARCHAR(120) NOT NULL DEFAULT '',
    status ENUM('PENDING', 'CONVERTED') NOT NULL DEFAULT 'PENDING',
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_preiss_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS annual_rollout_milestones (
    milestone_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    academic_year VARCHAR(16) NOT NULL,
    year_level TINYINT UNSIGNED NOT NULL,
    equipment_serial_verified TINYINT(1) NOT NULL DEFAULT 0,
    equipment_serial_numbers VARCHAR(500) NOT NULL DEFAULT '',
    library_titles_added INT UNSIGNED NOT NULL DEFAULT 0,
    faculty_masters_milestone_met TINYINT(1) NOT NULL DEFAULT 0,
    student_accident_insurance_active TINYINT(1) NOT NULL DEFAULT 0,
    renewal_window_date DATE NULL,
    status ENUM('PENDING', 'COMPLIED') NOT NULL DEFAULT 'PENDING',
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_app_ay_yr (application_id, academic_year, year_level),
    CONSTRAINT fk_roll_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gr_conversion_checklists (
    gr_checklist_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL UNIQUE,
    capstone_outputs_verified TINYINT(1) NOT NULL DEFAULT 0,
    defense_panel_records_verified TINYINT(1) NOT NULL DEFAULT 0,
    notarized_ojt_moas_verified TINYINT(1) NOT NULL DEFAULT 0,
    audited_fs_3yr_verified TINYINT(1) NOT NULL DEFAULT 0,
    stakeholder_fee_consultation_verified TINYINT(1) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_grchk_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cqi_loop_records (
    cqi_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    academic_year VARCHAR(16) NOT NULL,
    po_code VARCHAR(16) NOT NULL,
    target_pct DECIMAL(5,2) NOT NULL DEFAULT 75.00,
    attained_pct DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    action_taken VARCHAR(500) NOT NULL DEFAULT '',
    remeasurement_pct DECIMAL(5,2) NULL,
    committee_minutes_ref VARCHAR(120) NOT NULL DEFAULT '',
    research_budget_pct DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    graduate_employment_rate_pct DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    employer_satisfaction_score DECIMAL(4,2) NOT NULL DEFAULT 0.00,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cqi_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
