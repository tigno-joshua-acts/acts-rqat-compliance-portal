-- 022_v5_retire_v1_v3_core.sql
-- Contract phase: retire remaining 8 V1-V3 tables after all runtime code is decoupled onto V4/V5 tables.

ALTER TABLE instrument_sections DROP FOREIGN KEY fk_inst_sec_pic;

DROP TABLE IF EXISTS capa_findings;
DROP TABLE IF EXISTS rqat_evaluations;
DROP TABLE IF EXISTS application_instrument_rows;
DROP TABLE IF EXISTS application_statutory_blockers;
DROP TABLE IF EXISTS application_supplemental_checks;
DROP TABLE IF EXISTS statutory_permits;
DROP TABLE IF EXISTS pic_deliverable_mappings;
DROP TABLE IF EXISTS applications;
