-- Epic 7: Post-RQAT Deficiency Remediation (CAPA) & Resubmission Packet Builder

CREATE TABLE IF NOT EXISTS rqat_evaluations (
    evaluation_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    ched_reference_no VARCHAR(80) NOT NULL,
    evaluation_date DATE NOT NULL,
    evaluators_list VARCHAR(255) NOT NULL,
    overall_action VARCHAR(40) NOT NULL DEFAULT 'HELD_IN_ABEYANCE',
    ched_errata_notes TEXT NULL,
    created_by_officer_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_rqat_eval_ref (application_id, ched_reference_no),
    CONSTRAINT fk_rqat_eval_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE RESTRICT,
    CONSTRAINT fk_rqat_eval_officer FOREIGN KEY (created_by_officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS capa_findings (
    finding_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    evaluation_id BIGINT UNSIGNED NOT NULL,
    application_id BIGINT UNSIGNED NOT NULL,
    finding_code VARCHAR(16) NOT NULL,
    instrument_part VARCHAR(16) NOT NULL DEFAULT 'PART_I',
    page_citation VARCHAR(64) NOT NULL,
    instrument_row_ref VARCHAR(190) NOT NULL,
    rqat_remark TEXT NOT NULL,
    atomic_deliverable TEXT NOT NULL,
    lead_pic_officer_id BIGINT UNSIGNED NOT NULL,
    joint_pic_officer_id BIGINT UNSIGNED NULL,
    target_date DATE NOT NULL,
    directive_ref VARCHAR(64) NOT NULL,
    draft_status VARCHAR(16) NOT NULL DEFAULT 'PENDING',
    signed_status VARCHAR(16) NOT NULL DEFAULT 'PENDING',
    gdrive_status VARCHAR(16) NOT NULL DEFAULT 'PENDING',
    staged_file_path VARCHAR(512) NULL,
    gdrive_url VARCHAR(512) NULL,
    viewer_access_verified TINYINT(1) NOT NULL DEFAULT 0,
    mock_status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
    mock_remarks TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_capa_eval_code (evaluation_id, finding_code),
    CONSTRAINT fk_capa_eval FOREIGN KEY (evaluation_id) REFERENCES rqat_evaluations(evaluation_id) ON DELETE CASCADE,
    CONSTRAINT fk_capa_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE RESTRICT,
    CONSTRAINT fk_capa_lead_pic FOREIGN KEY (lead_pic_officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT,
    CONSTRAINT fk_capa_joint_pic FOREIGN KEY (joint_pic_officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gate_c_hardening_reports (
    report_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    evaluation_id BIGINT UNSIGNED NOT NULL,
    zero_byte_check_passed TINYINT(1) NOT NULL DEFAULT 0,
    viewer_access_passed TINYINT(1) NOT NULL DEFAULT 0,
    zero_external_metadata_passed TINYINT(1) NOT NULL DEFAULT 0,
    mock_blockers_count INT UNSIGNED NOT NULL DEFAULT 0,
    signed_by_officer_id BIGINT UNSIGNED NOT NULL,
    signed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status VARCHAR(24) NOT NULL DEFAULT 'BLOCKED',
    UNIQUE KEY uq_gate_c_eval (evaluation_id),
    CONSTRAINT fk_gate_c_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE RESTRICT,
    CONSTRAINT fk_gate_c_eval FOREIGN KEY (evaluation_id) REFERENCES rqat_evaluations(evaluation_id) ON DELETE CASCADE,
    CONSTRAINT fk_gate_c_officer FOREIGN KEY (signed_by_officer_id) REFERENCES officers(officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
