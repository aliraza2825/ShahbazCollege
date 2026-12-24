ALTER TABLE `access` ADD COLUMN expense_verify_report TINYINT(1) NULL DEFAULT NULL;
ALTER TABLE access_rules ADD COLUMN expense_verify_report TINYINT(1) NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS expense_verifications (
  expense_id BIGINT UNSIGNED NOT NULL,
  expense_version CHAR(64) CHARACTER SET ascii NOT NULL,
  verified_by BIGINT UNSIGNED NOT NULL,
  verifier_name VARCHAR(255) NOT NULL,
  verified_at DATETIME NOT NULL,
  PRIMARY KEY (expense_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
