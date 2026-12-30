-- Epic 4: Faculty, Workload, Library & Laboratory Quantitative Calculators

CREATE TABLE IF NOT EXISTS program_leadership (
    leadership_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    role ENUM('DEAN', 'PROGRAM_CHAIR') NOT NULL,
    full_name VARCHAR(160) NOT NULL,
    highest_degree VARCHAR(80) NOT NULL DEFAULT '',
    so_cav_verified TINYINT(1) NOT NULL DEFAULT 0,
    prc_required TINYINT(1) NOT NULL DEFAULT 0,
    prc_license_no VARCHAR(64) NOT NULL DEFAULT '',
    non_ft_elsewhere_cleared TINYINT(1) NOT NULL DEFAULT 0,
    name_spelling_consistent TINYINT(1) NOT NULL DEFAULT 1,
    recency_route ENUM('MASTERS_3_IN_5', 'ALLIED_DOCTORATE_10_IN_12') NOT NULL DEFAULT 'MASTERS_3_IN_5',
    relevant_years_in_window TINYINT UNSIGNED NOT NULL DEFAULT 0,
    letter_of_commitment_filed TINYINT(1) NOT NULL DEFAULT 0,
    notarized_contract_filed TINYINT(1) NOT NULL DEFAULT 0,
    prior_resignation_filed TINYINT(1) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_app_role (application_id, role),
    CONSTRAINT fk_lead_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS faculty_members (
    faculty_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    faculty_code VARCHAR(32) NOT NULL UNIQUE,
    full_name VARCHAR(160) NOT NULL,
    employment_type ENUM('FT', 'PT') NOT NULL DEFAULT 'FT',
    degree_tier ENUM('BS', 'MASTERS', 'MSCS', 'DOCTORATE') NOT NULL DEFAULT 'MASTERS',
    degree_field VARCHAR(120) NOT NULL DEFAULT '',
    is_cs_degree TINYINT(1) NOT NULL DEFAULT 0,
    is_ge_faculty TINYINT(1) NOT NULL DEFAULT 0,
    is_pe_faculty TINYINT(1) NOT NULL DEFAULT 0,
    fixed_ft_pay TINYINT(1) NOT NULL DEFAULT 0,
    outside_teaching_permit_filed TINYINT(1) NOT NULL DEFAULT 0,
    quorum_home_application_id BIGINT UNSIGNED NULL,
    consultation_hrs_wk DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    consultation_days VARCHAR(64) NOT NULL DEFAULT '',
    admin_role ENUM('NONE', 'DEAN', 'CHAIR') NOT NULL DEFAULT 'NONE',
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_fac_home_app FOREIGN KEY (quorum_home_application_id) REFERENCES applications(application_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS faculty_assignments (
    assignment_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL,
    faculty_id BIGINT UNSIGNED NOT NULL,
    course_code VARCHAR(32) NOT NULL,
    term_label VARCHAR(24) NOT NULL,
    units DECIMAL(5,2) NOT NULL DEFAULT 3.00,
    contact_hrs_wk DECIMAL(5,2) NOT NULL DEFAULT 3.00,
    prep_code VARCHAR(32) NOT NULL,
    course_category ENUM('CORE_PROF', 'GE', 'PE') NOT NULL DEFAULT 'CORE_PROF',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_assign_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE,
    CONSTRAINT fk_assign_fac FOREIGN KEY (faculty_id) REFERENCES faculty_members(faculty_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS facility_pc_inventory (
    inventory_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL UNIQUE,
    faculty_room_pcs INT UNSIGNED NOT NULL DEFAULT 0,
    fte_faculty_count INT UNSIGNED NOT NULL DEFAULT 0,
    admin_headcount INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_pc_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS library_assessments (
    library_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL UNIQUE,
    student_population INT UNSIGNED NOT NULL DEFAULT 0,
    titles_count INT UNSIGNED NOT NULL DEFAULT 0,
    filipiniana_titles INT UNSIGNED NOT NULL DEFAULT 0,
    last_5yr_titles INT UNSIGNED NOT NULL DEFAULT 0,
    prof_courses_count INT UNSIGNED NOT NULL DEFAULT 0,
    books_per_prof_course_min INT UNSIGNED NOT NULL DEFAULT 0,
    journals_count INT UNSIGNED NOT NULL DEFAULT 0,
    periodicals_count INT UNSIGNED NOT NULL DEFAULT 0,
    seating_capacity INT UNSIGNED NOT NULL DEFAULT 0,
    ft_librarians INT UNSIGNED NOT NULL DEFAULT 0,
    ft_library_staff INT UNSIGNED NOT NULL DEFAULT 0,
    e_db_active TINYINT(1) NOT NULL DEFAULT 0,
    collection_policy_5pt TINYINT(1) NOT NULL DEFAULT 0,
    consortia_moa_notarized TINYINT(1) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_lib_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lab_assessments (
    lab_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    application_id BIGINT UNSIGNED NOT NULL UNIQUE,
    student_population INT UNSIGNED NOT NULL DEFAULT 0,
    total_workstations INT UNSIGNED NOT NULL DEFAULT 0,
    largest_lab_class_size INT UNSIGNED NOT NULL DEFAULT 0,
    lab_room_workstations INT UNSIGNED NOT NULL DEFAULT 0,
    bandwidth_mbps DECIMAL(8,2) NOT NULL DEFAULT 0.00,
    bsemc_gpu_compliant TINYINT(1) NOT NULL DEFAULT 0,
    gpu_po_signed TINYINT(1) NOT NULL DEFAULT 0,
    gpu_delivery_scheduled TINYINT(1) NOT NULL DEFAULT 0,
    gpu_undertaking_notarized TINYINT(1) NOT NULL DEFAULT 0,
    gpu_physically_commissioned TINYINT(1) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_lab_app FOREIGN KEY (application_id) REFERENCES applications(application_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
