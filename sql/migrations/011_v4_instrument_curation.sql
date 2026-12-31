-- 011_v4_instrument_curation.sql
-- Adds reversible soft-archive metadata to v3_deliverables for V4 inline instrument curation.

ALTER TABLE v3_deliverables
    ADD COLUMN IF NOT EXISTS archived_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS archived_by_officer_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS archive_reason VARCHAR(255) NOT NULL DEFAULT '',
    ADD INDEX IF NOT EXISTS idx_v3_deliv_archived (archived_at);
