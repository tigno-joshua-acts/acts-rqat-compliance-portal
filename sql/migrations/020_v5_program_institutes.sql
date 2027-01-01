-- 020_v5_program_institutes.sql
-- Canonical program_code -> institute_id mapping for scoped PROGRAM_CHAIR enforcement.

CREATE TABLE IF NOT EXISTS program_institutes (
    program_code VARCHAR(32) NOT NULL PRIMARY KEY,
    institute_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_prog_inst_institute FOREIGN KEY (institute_id) REFERENCES institutes(institute_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO program_institutes (program_code, institute_id)
SELECT p.program_code, i.institute_id
FROM psg_catalog p
JOIN institutes i ON i.code = p.institute_code;

INSERT IGNORE INTO program_institutes (program_code, institute_id)
SELECT v.program_code, i.institute_id
FROM (
    SELECT 'BSCS' AS program_code, 'IICT' AS institute_code
    UNION ALL SELECT 'BSEMC', 'IICT'
    UNION ALL SELECT 'BSIS', 'IICT'
    UNION ALL SELECT 'BSOA', 'IMPS'
    UNION ALL SELECT 'BSNED', 'IMPS'
    UNION ALL SELECT 'BPA', 'IMPS'
    UNION ALL SELECT 'BSTM', 'IMPS'
) v
JOIN institutes i ON i.code = v.institute_code;
