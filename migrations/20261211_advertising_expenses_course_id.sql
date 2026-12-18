-- Keep existing advertising requests unassigned until their course is known.
ALTER TABLE advertisement_expenses
    ADD COLUMN course_id INT NULL DEFAULT NULL,
    ADD INDEX idx_advertising_course_created (course_id, created_at);
