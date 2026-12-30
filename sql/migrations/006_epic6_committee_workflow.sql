-- Epic 6: 5-Gate Committee Review Workflow & Anti-Self-Review Routing

CREATE TABLE IF NOT EXISTS workflow_items (
    workflow_item_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    artifact_id BIGINT UNSIGNED NULL,
    title VARCHAR(255) NOT NULL,
    origin_unit VARCHAR(32) NOT NULL,
    lead_pic_officer_id BIGINT UNSIGNED NOT NULL,
    joint_pic_officer_ids_json JSON NULL,
    current_gate TINYINT UNSIGNED NOT NULL DEFAULT 1,
    gate_status ENUM('IN_PROGRESS', 'CHANGES_REQUESTED', 'GATE_HOLD', 'CLEARED') NOT NULL DEFAULT 'IN_PROGRESS',
    working_drive_url VARCHAR(500) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_wf_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE,
    CONSTRAINT fk_wf_art FOREIGN KEY (artifact_id) REFERENCES artifacts(artifact_id) ON DELETE SET NULL,
    CONSTRAINT fk_wf_lead FOREIGN KEY (lead_pic_officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS workflow_gate_logs (
    log_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workflow_item_id BIGINT UNSIGNED NOT NULL,
    gate_no TINYINT UNSIGNED NOT NULL,
    action ENUM('ADVANCE', 'CHANGES_REQUESTED', 'GATE_HOLD', 'CLEARED') NOT NULL,
    actor_officer_id BIGINT UNSIGNED NOT NULL,
    remarks VARCHAR(500) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_wflog_item FOREIGN KEY (workflow_item_id) REFERENCES workflow_items(workflow_item_id) ON DELETE CASCADE,
    CONSTRAINT fk_wflog_actor FOREIGN KEY (actor_officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS committee_meetings (
    meeting_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    meeting_date DATE NOT NULL,
    agenda VARCHAR(500) NOT NULL,
    attendance_json JSON NULL,
    gate_hold_active TINYINT(1) NOT NULL DEFAULT 0,
    hold_reason VARCHAR(500) NOT NULL DEFAULT '',
    chair_officer_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_mtg_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE,
    CONSTRAINT fk_mtg_chair FOREIGN KEY (chair_officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gate_clearances (
    clearance_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL UNIQUE,
    cleared_by_officer_id BIGINT UNSIGNED NOT NULL,
    counter_signed_by_officer_id BIGINT UNSIGNED NULL,
    summary_json JSON NOT NULL,
    cleared_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_clr_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE,
    CONSTRAINT fk_clr_by FOREIGN KEY (cleared_by_officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT,
    CONSTRAINT fk_clr_csign FOREIGN KEY (counter_signed_by_officer_id) REFERENCES officers(officer_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bot_ratification_items (
    ratification_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    category ENUM('CURRICULUM', 'TOSF', 'IPR', 'FDP', 'CAPEX', 'LAC') NOT NULL,
    item_title VARCHAR(255) NOT NULL,
    omnibus_resolution_no VARCHAR(80) NOT NULL DEFAULT '',
    status ENUM('PENDING', 'RATIFIED') NOT NULL DEFAULT 'PENDING',
    ratified_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_bot_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS compliance_expiry_items (
    expiry_item_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NULL,
    item_type ENUM('FSIC', 'SANITARY', 'SECURITY_MOA', 'DENTAL_MOA', 'HOSPITAL_MOA', 'PRC_ID', 'NOTARIZED_CONTRACT') NOT NULL,
    reference_no VARCHAR(120) NOT NULL,
    notarized TINYINT(1) NOT NULL DEFAULT 0,
    expiry_date DATE NOT NULL,
    notes VARCHAR(255) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_exp_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
