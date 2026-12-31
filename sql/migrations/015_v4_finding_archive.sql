-- 015_v4_finding_archive.sql
-- Adds archive support to v4_deliverable_comments for Steering Committee findings.

ALTER TABLE v4_deliverable_comments
    ADD COLUMN IF NOT EXISTS archived_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS archived_by_officer_id BIGINT UNSIGNED NULL,
    ADD INDEX IF NOT EXISTS idx_v4_comm_archived (archived_at);
