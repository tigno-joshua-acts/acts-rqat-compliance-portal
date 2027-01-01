-- 017_v4_binder_checks.sql: Per-program-binder physical filing verification (BSCS, BSEMC, BSIS)
CREATE TABLE IF NOT EXISTS v4_binder_checks (
    deliverable_id BIGINT UNSIGNED NOT NULL,
    program_code VARCHAR(16) NOT NULL,
    in_binder TINYINT(1) NOT NULL DEFAULT 0,
    checked_by_officer_id BIGINT UNSIGNED NULL,
    checked_at TIMESTAMP NULL DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (deliverable_id, program_code),
    INDEX idx_v4_binder_prog (program_code, in_binder),
    CONSTRAINT fk_v4_binder_deliv FOREIGN KEY (deliverable_id) REFERENCES v3_deliverables(deliverable_id) ON DELETE CASCADE,
    CONSTRAINT fk_v4_binder_officer FOREIGN KEY (checked_by_officer_id) REFERENCES officers(officer_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
