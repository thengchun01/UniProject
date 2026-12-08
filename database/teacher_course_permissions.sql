-- Run once in psm_2 after psm_lessons.sql. MariaDB 10.4+.
-- Existing explicit course_teachers links remain approved; teaching history
-- alone is not imported as authorization. No existing classes are changed.
ALTER TABLE course_teachers
    ADD COLUMN IF NOT EXISTS status VARCHAR(20) NOT NULL DEFAULT 'APPROVED',
    ADD COLUMN IF NOT EXISTS requested_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS reviewed_by INT(11) NULL,
    ADD COLUMN IF NOT EXISTS reviewed_at DATETIME NULL;
