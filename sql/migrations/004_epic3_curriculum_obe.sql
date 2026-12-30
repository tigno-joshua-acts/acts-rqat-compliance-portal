-- Epic 3: Curriculum, OBE Syllabi & Contact-Hour Validation Engine

CREATE TABLE IF NOT EXISTS curriculum_courses (
    course_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    year_level TINYINT UNSIGNED NOT NULL,
    semester VARCHAR(16) NOT NULL,
    course_code VARCHAR(32) NOT NULL,
    course_title VARCHAR(255) NOT NULL,
    course_cluster VARCHAR(32) NOT NULL,
    lec_units DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    lab_units DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    total_units DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    scheduled_contact_hours_wk DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    nstp_component VARCHAR(16) NULL,
    emc_track VARCHAR(16) NULL,
    prereq_codes VARCHAR(255) NOT NULL DEFAULT '',
    coreq_codes VARCHAR(255) NOT NULL DEFAULT '',
    is_institutional TINYINT(1) NOT NULL DEFAULT 0,
    created_by_officer_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_app_course_code (application_id, course_code),
    CONSTRAINT fk_curr_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE,
    CONSTRAINT fk_curr_officer FOREIGN KEY (created_by_officer_id) REFERENCES officers(officer_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS campus_rooms (
    room_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    room_code VARCHAR(32) NOT NULL UNIQUE,
    room_type ENUM('CLASSROOM', 'LAB') NOT NULL,
    capacity INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS room_schedules (
    schedule_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    course_id BIGINT UNSIGNED NOT NULL,
    room_id BIGINT UNSIGNED NOT NULL,
    section_code VARCHAR(32) NOT NULL,
    cohort_type ENUM('EXISTING', 'INCOMING') NOT NULL DEFAULT 'INCOMING',
    section_size INT UNSIGNED NOT NULL DEFAULT 35,
    day_of_week ENUM('MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT') NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    signed_by VARCHAR(120) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_sched_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE,
    CONSTRAINT fk_sched_course FOREIGN KEY (course_id) REFERENCES curriculum_courses(course_id) ON DELETE CASCADE,
    CONSTRAINT fk_sched_room FOREIGN KEY (room_id) REFERENCES campus_rooms(room_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS curriculum_po_maps (
    po_map_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    course_id BIGINT UNSIGNED NOT NULL,
    po_code VARCHAR(16) NOT NULL,
    level ENUM('I', 'P', 'D') NOT NULL,
    UNIQUE KEY uq_course_po (course_id, po_code),
    CONSTRAINT fk_pomap_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE,
    CONSTRAINT fk_pomap_course FOREIGN KEY (course_id) REFERENCES curriculum_courses(course_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS obtl_syllabi (
    obtl_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    course_id BIGINT UNSIGNED NOT NULL UNIQUE,
    po_mapped TINYINT(1) NOT NULL DEFAULT 0,
    performance_indicators_aligned TINYINT(1) NOT NULL DEFAULT 0,
    rubrics_attached TINYINT(1) NOT NULL DEFAULT 0,
    prepared_by_name VARCHAR(120) NOT NULL DEFAULT '',
    prepared_by_signed TINYINT(1) NOT NULL DEFAULT 0,
    content_matches_title TINYINT(1) NOT NULL DEFAULT 0,
    drive_url VARCHAR(500) NOT NULL DEFAULT '',
    regional_rollout_override_note VARCHAR(500) NOT NULL DEFAULT '',
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_obtl_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE,
    CONSTRAINT fk_obtl_course FOREIGN KEY (course_id) REFERENCES curriculum_courses(course_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS obe_isa_deliverables (
    deliverable_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    deliverable_code VARCHAR(40) NOT NULL,
    status ENUM('PENDING', 'COMPLIED', 'NOT_COMPLIED') NOT NULL DEFAULT 'PENDING',
    drive_url VARCHAR(500) NOT NULL DEFAULT '',
    content_fingerprint VARCHAR(128) NOT NULL DEFAULT '',
    cqi_calendar_present TINYINT(1) NOT NULL DEFAULT 0,
    linked_assessment_deliverable_id BIGINT UNSIGNED NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_app_deliverable (application_id, deliverable_code),
    CONSTRAINT fk_obe_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ipr_manual_records (
    ipr_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL UNIQUE,
    bot_resolution_no VARCHAR(80) NOT NULL DEFAULT '',
    president_signed TINYINT(1) NOT NULL DEFAULT 0,
    toc_clean TINYINT(1) NOT NULL DEFAULT 0,
    disclosure_forms_attached TINYINT(1) NOT NULL DEFAULT 0,
    open_source_cc_rules_present TINYINT(1) NOT NULL DEFAULT 0,
    drive_url VARCHAR(500) NOT NULL DEFAULT '',
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_ipr_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
