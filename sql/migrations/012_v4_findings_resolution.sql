-- 012_v4_findings_resolution.sql
-- Adds resolution tracking to v4_deliverable_comments for Steering Committee findings.

ALTER TABLE v4_deliverable_comments
    ADD COLUMN IF NOT EXISTS resolved_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS resolved_by_officer_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS resolution_note VARCHAR(500) NULL,
    ADD INDEX IF NOT EXISTS idx_v4_comm_resolved (resolved_at);
