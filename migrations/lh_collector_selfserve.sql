-- TTN collectors: self-service enrollment. 2026-12-14 00:45.
-- Run once on CT713 after lh_collector.sql:  mysql ttn < lh_collector_selfserve.sql
ALTER TABLE lh_collector
  ADD COLUMN operator_id INT UNSIGNED NULL AFTER label,
  ADD COLUMN revoked_at  DATETIME NULL AFTER active;

-- One-time setup codes, carried inside the install command. Single use,
-- 30 minutes. The node trades the code for its own token; no person ever
-- sees or copies a token.
CREATE TABLE IF NOT EXISTS lh_collector_enroll (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  code_sha256  CHAR(64)     NOT NULL UNIQUE,
  host_node    VARCHAR(10)  NOT NULL,
  operator_id  INT UNSIGNED NOT NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at   DATETIME     NOT NULL,
  used_at      DATETIME     NULL,
  used_ip      VARCHAR(45)  NULL
);
