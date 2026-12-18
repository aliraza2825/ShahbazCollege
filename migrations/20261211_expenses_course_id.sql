-- Apply deliberately to the target database before enabling course-aware expenses.
-- Existing, construction, and automatically generated expenses remain unassigned.
ALTER TABLE expenses
    ADD COLUMN course_id INT NULL DEFAULT NULL,
    ADD INDEX idx_expenses_course_date_campus (course_id, date, campus_id);
