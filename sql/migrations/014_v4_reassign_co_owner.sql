ALTER TABLE v3_deliverables
    ADD COLUMN IF NOT EXISTS reassignment_requested_co_owner_officer_id BIGINT UNSIGNED NULL AFTER reassignment_requested_to_officer_id;
