-- 021_v5_retire_legacy_tables.sql
-- Expand-and-Contract retirement of 27 unused V1-V3 legacy tables (0 rows in prod, 0 runtime callers).
-- Ordered child-before-parent to satisfy InnoDB foreign key constraints cleanly.

DROP TABLE IF EXISTS workflow_gate_logs;
DROP TABLE IF EXISTS workflow_items;
DROP TABLE IF EXISTS artifact_revisions;
DROP TABLE IF EXISTS artifacts;
DROP TABLE IF EXISTS obtl_syllabi;
DROP TABLE IF EXISTS room_schedules;
DROP TABLE IF EXISTS campus_rooms;
DROP TABLE IF EXISTS curriculum_po_maps;
DROP TABLE IF EXISTS curriculum_courses;
DROP TABLE IF EXISTS faculty_assignments;
DROP TABLE IF EXISTS faculty_members;
DROP TABLE IF EXISTS annual_rollout_milestones;
DROP TABLE IF EXISTS application_payments_bonds;
DROP TABLE IF EXISTS bot_ratification_items;
DROP TABLE IF EXISTS committee_meetings;
DROP TABLE IF EXISTS compliance_expiry_items;
DROP TABLE IF EXISTS cqi_loop_records;
DROP TABLE IF EXISTS facility_pc_inventory;
DROP TABLE IF EXISTS gate_c_hardening_reports;
DROP TABLE IF EXISTS gate_clearances;
DROP TABLE IF EXISTS gr_conversion_checklists;
DROP TABLE IF EXISTS ipr_manual_records;
DROP TABLE IF EXISTS lab_assessments;
DROP TABLE IF EXISTS library_assessments;
DROP TABLE IF EXISTS obe_isa_deliverables;
DROP TABLE IF EXISTS pre_issuance_conversions;
DROP TABLE IF EXISTS program_leadership;
