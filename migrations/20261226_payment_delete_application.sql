-- Optional evidence for installment deletion requests and their approved history.
ALTER TABLE update_payment_requests ADD COLUMN delete_application VARCHAR(128) NULL DEFAULT NULL;
