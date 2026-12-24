ALTER TABLE purchase_requests
    ADD COLUMN gate_waived_qty INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN gate_waived_by VARCHAR(255) NULL,
    ADD COLUMN gate_waived_at DATETIME NULL,
    ADD COLUMN gate_waiver_reason VARCHAR(255) NULL;
