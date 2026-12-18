-- Preserve existing mobile requests as unassigned until their course is known.
ALTER TABLE expense_request
    ADD COLUMN course_id INT NULL DEFAULT NULL,
    ADD INDEX idx_expense_request_course_campus (course_id, campus_id);
