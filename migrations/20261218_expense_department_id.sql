-- Existing expenses remain unassigned until a department is selected.
ALTER TABLE expenses ADD COLUMN department_id INT NULL DEFAULT NULL,
    ADD INDEX idx_expenses_department_date (department_id, date);
ALTER TABLE expense_request ADD COLUMN department_id INT NULL DEFAULT NULL,
    ADD INDEX idx_expense_request_department (department_id);
ALTER TABLE advertisement_expenses ADD COLUMN department_id INT NULL DEFAULT NULL,
    ADD INDEX idx_advertising_department_created (department_id, created_at);
