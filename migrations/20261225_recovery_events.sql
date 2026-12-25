CREATE TABLE IF NOT EXISTS master_recovery_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 statement_id BIGINT UNSIGNED NOT NULL,
 receipt_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 action_name VARCHAR(32) NOT NULL,
 amount DECIMAL(18,2) NOT NULL,
 actor_id INT NOT NULL,
 actor_name VARCHAR(255) NOT NULL,
 reason VARCHAR(500) NOT NULL,
 created_at DATETIME NOT NULL,
 KEY statement_history (statement_id,id),
 KEY receipt_history (receipt_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
