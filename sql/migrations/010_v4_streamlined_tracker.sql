ALTER TABLE auth_sessions
    ADD COLUMN IF NOT EXISTS totp_state ENUM('PENDING_VERIFY', 'PENDING_SETUP', 'VERIFIED', 'SKIPPED_PIC') NOT NULL DEFAULT 'VERIFIED';

ALTER TABLE v3_deliverables
    ADD COLUMN IF NOT EXISTS task_type ENUM('DOCUMENT', 'EXECUTION') NOT NULL DEFAULT 'DOCUMENT',
    ADD COLUMN IF NOT EXISTS v4_status ENUM('Not Started', 'Drafting', 'For Review', 'Finalized') NOT NULL DEFAULT 'Not Started',
    ADD COLUMN IF NOT EXISTS row_version INT UNSIGNED NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS co_owner_officer_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS reassignment_requested_to_officer_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS reassignment_reason VARCHAR(512) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS completion_note VARCHAR(512) NOT NULL DEFAULT '';

ALTER TABLE application_instrument_rows
    MODIFY COLUMN status ENUM('PENDING', 'IN_PROGRESS', 'COMPLIED', 'NOT_COMPLIED') NOT NULL DEFAULT 'PENDING',
    ADD COLUMN IF NOT EXISTS is_auto_calculated TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS row_version INT UNSIGNED NOT NULL DEFAULT 1;

CREATE TABLE IF NOT EXISTS v4_deliverable_criteria_map (
    map_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    deliverable_id BIGINT UNSIGNED NOT NULL,
    program_code ENUM('BSCS', 'BSEMC', 'BSIS') NOT NULL,
    section_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_v4_deliv_prog_sec (deliverable_id, program_code, section_id),
    KEY idx_v4_map_prog_sec (program_code, section_id),
    CONSTRAINT fk_v4_map_deliv FOREIGN KEY (deliverable_id) REFERENCES v3_deliverables (deliverable_id) ON DELETE CASCADE,
    CONSTRAINT fk_v4_map_sec FOREIGN KEY (section_id) REFERENCES instrument_sections (section_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS v4_deliverable_comments (
    comment_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    deliverable_id BIGINT UNSIGNED NOT NULL,
    officer_id BIGINT UNSIGNED NULL,
    tag ENUM('Progress Note', 'Review Insight', 'Blocker / Issue', 'Reassignment Request', 'System Audit') NOT NULL DEFAULT 'Progress Note',
    body TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_v4_comm_deliv (deliverable_id, created_at),
    CONSTRAINT fk_v4_comm_deliv FOREIGN KEY (deliverable_id) REFERENCES v3_deliverables (deliverable_id) ON DELETE CASCADE,
    CONSTRAINT fk_v4_comm_off FOREIGN KEY (officer_id) REFERENCES officers (officer_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS v4_page_presence (
    presence_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    session_id VARBINARY(64) NOT NULL,
    officer_id BIGINT UNSIGNED NOT NULL,
    current_path VARCHAR(128) NOT NULL,
    last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_v4_presence_sess_path (session_id, current_path),
    KEY idx_v4_presence_path_seen (current_path, last_seen_at),
    CONSTRAINT fk_v4_pres_off FOREIGN KEY (officer_id) REFERENCES officers (officer_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
