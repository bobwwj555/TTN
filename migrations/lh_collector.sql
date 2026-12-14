-- TTN remote collectors (first host: 40245). 2026-12-14 00:25.
-- Run once on CT713 as root:  mysql ttn < lh_collector.sql
-- Tokens are stored as SHA-256 only; the plain token is shown once by
-- `php /var/www/html/cron/collector-token.php <node> "<label>"`.
CREATE TABLE IF NOT EXISTS lh_collector (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  host_node     VARCHAR(10)  NOT NULL,
  label         VARCHAR(64)  NULL,
  token_sha256  CHAR(64)     NOT NULL UNIQUE,
  active        TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen     DATETIME     NULL,
  version       VARCHAR(128) NULL,
  INDEX idx_node (host_node)
);
