-- 013_v4_requirement_descriptions.sql
-- Adds requirement_description to v3_deliverables so legal agreements, affidavits, MOAs, resolutions, and policies state exact exhibit/content criteria.

ALTER TABLE v3_deliverables
    ADD COLUMN IF NOT EXISTS requirement_description TEXT NULL AFTER required_artifact;
