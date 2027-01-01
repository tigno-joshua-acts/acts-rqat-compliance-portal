-- 019_v5_compliance_cycles.sql: Multi-cycle GP / Renewal / GR support with zero-loss backfill

CREATE TABLE IF NOT EXISTS compliance_cycles (
    cycle_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cycle_code VARCHAR(64) NOT NULL,
    academic_year VARCHAR(16) NOT NULL,
    program_code VARCHAR(32) NOT NULL,
    program_scope_csv VARCHAR(190) NOT NULL,
    stage ENUM('GP', 'RENEWAL', 'GR') NOT NULL DEFAULT 'GP',
    cycle_title VARCHAR(190) NOT NULL,
    ched_ref_no VARCHAR(80) NOT NULL DEFAULT '',
    internal_gate_date DATE NULL,
    ched_hard_stop_date DATE NULL,
    part1_host_cycle_id BIGINT UNSIGNED NULL,
    source_cycle_id BIGINT UNSIGNED NULL,
    cycle_status ENUM('ACTIVE', 'LOCKED', 'ARCHIVED') NOT NULL DEFAULT 'ACTIVE',
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    created_by_officer_id BIGINT UNSIGNED NULL,
    locked_by_officer_id BIGINT UNSIGNED NULL,
    locked_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_v5_cycle_code (cycle_code),
    INDEX idx_v5_cycles_ay_status (academic_year, cycle_status),
    CONSTRAINT fk_v5_cycle_part1_host FOREIGN KEY (part1_host_cycle_id) REFERENCES compliance_cycles (cycle_id) ON DELETE RESTRICT,
    CONSTRAINT fk_v5_cycle_source FOREIGN KEY (source_cycle_id) REFERENCES compliance_cycles (cycle_id) ON DELETE SET NULL,
    CONSTRAINT fk_v5_cycle_creator FOREIGN KEY (created_by_officer_id) REFERENCES officers (officer_id) ON DELETE RESTRICT,
    CONSTRAINT fk_v5_cycle_locker FOREIGN KEY (locked_by_officer_id) REFERENCES officers (officer_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO compliance_cycles (
    cycle_code, academic_year, program_code, program_scope_csv, stage,
    cycle_title, ched_ref_no, internal_gate_date, ched_hard_stop_date,
    part1_host_cycle_id, source_cycle_id, cycle_status, is_default
) VALUES (
    'AY2027-2028-GP-BATCH1',
    'AY 2027-2028',
    'INST_BATCH',
    'BSCS,BSEMC,BSIS',
    'GP',
    'AY 2027-2028 Initial Government Permit (BSCS, BSEMC, BSIS)',
    'CHED-NCR Ref. No. 2026-11-16684',
    '2027-01-09',
    '2027-01-27',
    NULL,
    NULL,
    'ACTIVE',
    1
);

ALTER TABLE v3_deliverables
    ADD COLUMN cycle_id BIGINT UNSIGNED NULL AFTER deliverable_id,
    ADD COLUMN prior_deliverable_id BIGINT UNSIGNED NULL AFTER completion_note,
    ADD COLUMN prior_pdf_url VARCHAR(512) NOT NULL DEFAULT '' AFTER prior_deliverable_id;

UPDATE v3_deliverables
SET cycle_id = (SELECT cycle_id FROM compliance_cycles WHERE cycle_code = 'AY2027-2028-GP-BATCH1' LIMIT 1)
WHERE cycle_id IS NULL;

ALTER TABLE v3_deliverables
    MODIFY COLUMN cycle_id BIGINT UNSIGNED NOT NULL,
    DROP INDEX uq_v3_deliverable_key,
    ADD UNIQUE KEY uq_v5_cycle_deliv_key (cycle_id, deliverable_key),
    ADD INDEX idx_v5_deliv_cycle_arch (cycle_id, archived_at),
    ADD CONSTRAINT fk_v3_deliv_cycle FOREIGN KEY (cycle_id) REFERENCES compliance_cycles (cycle_id) ON DELETE RESTRICT;

ALTER TABLE v4_deliverable_criteria_map
    MODIFY COLUMN program_code VARCHAR(32) NOT NULL;

ALTER TABLE v4_binder_checks
    ADD COLUMN cycle_id BIGINT UNSIGNED NULL FIRST;

UPDATE v4_binder_checks bc
INNER JOIN v3_deliverables d ON d.deliverable_id = bc.deliverable_id
SET bc.cycle_id = d.cycle_id
WHERE bc.cycle_id IS NULL;

ALTER TABLE v4_binder_checks
    MODIFY COLUMN cycle_id BIGINT UNSIGNED NOT NULL,
    ADD INDEX idx_v4_binder_deliv (deliverable_id),
    DROP PRIMARY KEY,
    ADD PRIMARY KEY (cycle_id, deliverable_id, program_code),
    ADD CONSTRAINT fk_v4_binder_cycle FOREIGN KEY (cycle_id) REFERENCES compliance_cycles (cycle_id) ON DELETE CASCADE;

CREATE TABLE IF NOT EXISTS v5_cycle_section_states (
    cycle_id BIGINT UNSIGNED NOT NULL,
    program_code VARCHAR(32) NOT NULL,
    section_id BIGINT UNSIGNED NOT NULL,
    status ENUM('PENDING', 'IN_PROGRESS', 'COMPLIED', 'NOT_COMPLIED') NOT NULL DEFAULT 'PENDING',
    evidence_notes TEXT NULL,
    is_auto_calculated TINYINT(1) NOT NULL DEFAULT 1,
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (cycle_id, program_code, section_id),
    CONSTRAINT fk_v5_sec_cycle FOREIGN KEY (cycle_id) REFERENCES compliance_cycles (cycle_id) ON DELETE CASCADE,
    CONSTRAINT fk_v5_sec_section FOREIGN KEY (section_id) REFERENCES instrument_sections (section_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO v5_cycle_section_states (
    cycle_id, program_code, section_id, status, evidence_notes, is_auto_calculated, row_version
)
SELECT
    (SELECT cycle_id FROM compliance_cycles WHERE cycle_code = 'AY2027-2028-GP-BATCH1' LIMIT 1),
    a.program_code,
    r.section_id,
    r.status,
    r.evidence_notes,
    r.is_auto_calculated,
    r.row_version
FROM application_instrument_rows r
INNER JOIN applications a ON a.application_id = r.application_id;

ALTER TABLE auth_sessions
    ADD COLUMN active_cycle_id BIGINT UNSIGNED NULL AFTER csrf_token;
