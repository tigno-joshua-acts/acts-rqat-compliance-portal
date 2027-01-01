-- 018_v4_officer_names_and_designations.sql: Separate name parts, honorifics, credentials, and committee designations
ALTER TABLE officers
    ADD COLUMN first_name VARCHAR(80) NOT NULL DEFAULT '' AFTER full_name,
    ADD COLUMN middle_name VARCHAR(40) NOT NULL DEFAULT '' AFTER first_name,
    ADD COLUMN last_name VARCHAR(80) NOT NULL DEFAULT '' AFTER middle_name,
    ADD COLUMN honorific VARCHAR(32) NOT NULL DEFAULT '' AFTER last_name,
    ADD COLUMN credentials VARCHAR(80) NOT NULL DEFAULT '' AFTER honorific,
    ADD COLUMN committee_designation VARCHAR(160) NOT NULL DEFAULT '' AFTER institutional_title;
