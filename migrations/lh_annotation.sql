-- TTN Last Heard: notes and corrections on individual rows.
-- 2026-12-13 23:50. Run once on CT713 as root:  mysql ttn < lh_annotation.sql
-- event_key = mode|detail|connected_at (UTC) -- the row's identity on Last Heard.
CREATE TABLE IF NOT EXISTS lh_annotation (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  event_key      VARCHAR(96)  NOT NULL,
  kind           ENUM('note','correction') NOT NULL,
  field          VARCHAR(32)  NULL,          -- correction: which field (callsign)
  value          VARCHAR(64)  NULL,          -- correction: new value
  body           TEXT         NULL,          -- note text / correction reason
  author_id      INT          NOT NULL,
  author_call    VARCHAR(16)  NOT NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  active         TINYINT(1)   NOT NULL DEFAULT 1,   -- correction withdrawn = 0
  INDEX idx_key (event_key),
  INDEX idx_kind_active (kind, active)
);
