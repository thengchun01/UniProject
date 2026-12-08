-- PSM lessons / transactions additive migration
-- Keeps the old classroom scheme (users.classroom, classroom_status,
-- classroom_settings) untouched. Import after database/psm_schema.sql.
-- MariaDB 10.4 compatible.
--
-- Tables:
--   lessons              one row per scheduled lesson (1 teacher, N students)
--   lesson_enrollments   per-student fee + payment status + proof path
--   commission_settings  global default commission (single 'default' row)
-- Existing databases may retain the legacy teacher_commission table; it is no longer used.
--   proof_logs           audit log for every proof UPLOAD / DELETE (date kept)

CREATE TABLE IF NOT EXISTS `lessons` (
  `lesson_id` int(11) NOT NULL AUTO_INCREMENT,
  `teacher_id` int(11) DEFAULT NULL,
  `title` varchar(200) DEFAULT NULL,
  `lesson_date` date NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `status` enum('SCHEDULED','COMPLETED','CANCELLED') NOT NULL DEFAULT 'SCHEDULED',
  `recurrence_group` varchar(64) DEFAULT NULL,
  `commission_type` enum('PERCENT','FIXED') DEFAULT NULL,
  `commission_value` decimal(10,2) DEFAULT NULL,
  `commission_status` enum('UNPAID','PENDING','PAID') NOT NULL DEFAULT 'UNPAID',
  `commission_proof_path` varchar(255) DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`lesson_id`),
  KEY `teacher_id` (`teacher_id`),
  KEY `lesson_date` (`lesson_date`),
  KEY `status` (`status`),
  KEY `recurrence_group` (`recurrence_group`),
  CONSTRAINT `lessons_ibfk_1` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
  CONSTRAINT `lessons_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `lesson_enrollments` (
  `enrollment_id` int(11) NOT NULL AUTO_INCREMENT,
  `lesson_id` int(11) NOT NULL,
  `student_id` int(11) NOT NULL,
  `fee_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `payment_status` enum('UNPAID','PENDING','PAID') NOT NULL DEFAULT 'UNPAID',
  `proof_path` varchar(255) DEFAULT NULL,
  `proof_uploaded_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`enrollment_id`),
  UNIQUE KEY `lesson_student` (`lesson_id`,`student_id`),
  KEY `lesson_id` (`lesson_id`),
  KEY `student_id` (`student_id`),
  KEY `payment_status` (`payment_status`),
  CONSTRAINT `lesson_enrollments_ibfk_1` FOREIGN KEY (`lesson_id`) REFERENCES `lessons` (`lesson_id`) ON DELETE CASCADE,
  CONSTRAINT `lesson_enrollments_ibfk_2` FOREIGN KEY (`student_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `commission_settings` (
  `setting_key` varchar(64) NOT NULL,
  `commission_type` enum('PERCENT','FIXED') NOT NULL DEFAULT 'PERCENT',
  `commission_value` decimal(10,2) NOT NULL DEFAULT 0.00,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `commission_settings` (`setting_key`, `commission_type`, `commission_value`)
VALUES ('default', 'PERCENT', 0.00);

CREATE TABLE IF NOT EXISTS `proof_logs` (
  `log_id` int(11) NOT NULL AUTO_INCREMENT,
  `kind` enum('FEE','COMMISSION') NOT NULL,
  `lesson_id` int(11) DEFAULT NULL,
  `enrollment_id` int(11) DEFAULT NULL,
  `file_path` varchar(255) NOT NULL,
  `action` enum('UPLOAD','DELETE','APPROVE','REJECT') NOT NULL,
  `performed_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`log_id`),
  KEY `lesson_id` (`lesson_id`),
  KEY `enrollment_id` (`enrollment_id`),
  KEY `kind` (`kind`),
  CONSTRAINT `proof_logs_ibfk_1` FOREIGN KEY (`lesson_id`) REFERENCES `lessons` (`lesson_id`) ON DELETE CASCADE,
  CONSTRAINT `proof_logs_ibfk_2` FOREIGN KEY (`performed_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `monthly_fees` (
  `fee_id` int(11) NOT NULL AUTO_INCREMENT,
  `student_id` int(11) NOT NULL,
  `month` char(7) NOT NULL COMMENT 'YYYY-MM',
  `amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `status` enum('UNPAID','PENDING','PAID') NOT NULL DEFAULT 'UNPAID',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`fee_id`),
  UNIQUE KEY `uniq_student_month` (`student_id`, `month`),
  KEY `idx_month` (`month`),
  CONSTRAINT `monthly_fees_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Monthly billing grain: one row per student x class x month (item 107).
ALTER TABLE `monthly_fees`
  ADD COLUMN IF NOT EXISTS `recurrence_group` VARCHAR(64) NULL DEFAULT '' AFTER `month`,
  ADD COLUMN IF NOT EXISTS `proof_path` VARCHAR(512) DEFAULT NULL AFTER `status`;
ALTER TABLE `monthly_fees` ADD UNIQUE KEY `uniq_student_month_group` (`student_id`, `month`, `recurrence_group`);
ALTER TABLE `monthly_fees` DROP INDEX IF EXISTS `uniq_student_month`;


-- Course catalogue and class presets (stakeholder course list).
CREATE TABLE IF NOT EXISTS `courses` (
  `course_id` int(11) NOT NULL AUTO_INCREMENT,
  `course_name` varchar(120) NOT NULL,
  `class_mode` varchar(80) NOT NULL DEFAULT 'Individual',
  `age_range` varchar(40) DEFAULT NULL,
  `duration_options` varchar(80) DEFAULT NULL,
  `minimum_fee` decimal(10,2) NOT NULL DEFAULT 0.00,
  `fee_period` varchar(20) NOT NULL DEFAULT 'month',
  `description` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`course_id`),
  UNIQUE KEY `uniq_course_name` (`course_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `course_teachers` (
  `course_id` int(11) NOT NULL,
  `teacher_id` int(11) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'APPROVED',
  `requested_at` datetime DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`course_id`,`teacher_id`),
  CONSTRAINT `course_teachers_course_fk` FOREIGN KEY (`course_id`) REFERENCES `courses` (`course_id`) ON DELETE CASCADE,
  CONSTRAINT `course_teachers_user_fk` FOREIGN KEY (`teacher_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `course_students` (
  `course_id` int(11) NOT NULL,
  `student_id` int(11) NOT NULL,
  PRIMARY KEY (`course_id`,`student_id`),
  CONSTRAINT `course_students_course_fk` FOREIGN KEY (`course_id`) REFERENCES `courses` (`course_id`) ON DELETE CASCADE,
  CONSTRAINT `course_students_user_fk` FOREIGN KEY (`student_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `lessons` ADD COLUMN IF NOT EXISTS `course_id` int(11) DEFAULT NULL AFTER `teacher_id`;
ALTER TABLE `lessons` ADD KEY IF NOT EXISTS `idx_lessons_course` (`course_id`);

INSERT IGNORE INTO `courses` (`course_name`,`class_mode`,`age_range`,`duration_options`,`minimum_fee`,`fee_period`,`description`) VALUES
('Piano','Individual','4+','30 / 45 min',120.00,'month','Exam or hobby; fundamentals, technique, theory and repertoire.'),
('Violin','Individual','7+','30 min',110.00,'month','Exam or hobby; posture, bowing, intonation and repertoire.'),
('Classical Guitar','Individual','9+','30 min',110.00,'month','Exam or hobby; notation, finger technique and classical repertoire.'),
('Popular Guitar','Individual / small group','9+','30 min',110.00,'month','Exam or hobby; chords, strumming and popular songs.'),
('Electric Guitar','Individual','9+','30 min',110.00,'month','Exam or hobby; technique, riffs and music styles.'),
('Bass Guitar','Individual','10+','30 min',110.00,'month','Exam or hobby; rhythm, groove and bass technique.'),
('Ukulele','Individual / small group','7+','30 / 45 / 60 min',100.00,'month','Hobby; chords, strumming and songs.'),
('Keyboard','Individual','7+','30 / 45 min',0.00,'month','Exam or hobby; keyboard skills, notation and repertoire.'),
('Flute','Individual','7+','30 min',0.00,'month','Exam or hobby; breath, tone and technique.'),
('Saxophone','Individual','7+','30 min',0.00,'month','Exam-focused; tone, technique and repertoire.'),
('Music Theory','Individual / small group','7+','30 / 45 / 60 min',0.00,'month','Exam or hobby; notation, rhythm, harmony and theory.'),
('Music for Little Mozart','Small group','3–5','45 min',70.00,'month','Early music learning through age-appropriate activities.'),
('Pop Vocal','Individual','10+','45 min',200.00,'month','Hobby; vocal technique, expression and popular songs.');

-- Proof review audit actions for existing installations.
ALTER TABLE `proof_logs` MODIFY `action` enum('UPLOAD','DELETE','APPROVE','REJECT') NOT NULL;
