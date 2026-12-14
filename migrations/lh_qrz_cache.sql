-- TTN QRZ local cache. 2026-12-14 01:05.
-- Run once on CT713:  mysql ttn < lh_qrz_cache.sql
-- One row per callsign. Found rows are reused for 30 days, not-found rows
-- for 7 days, so QRZ is asked at most once a month per callsign.
CREATE TABLE IF NOT EXISTS lh_qrz_cache (
  callsign    VARCHAR(12)  NOT NULL PRIMARY KEY,
  found       TINYINT(1)   NOT NULL DEFAULT 0,
  name        VARCHAR(100) NULL,
  location    VARCHAR(120) NULL,
  grid        VARCHAR(8)   NULL,
  fetched_at  DATETIME     NOT NULL,
  INDEX idx_fetched (fetched_at)
);
