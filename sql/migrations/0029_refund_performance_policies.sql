-- Refund and performance policies (storefront). Same changes as billing module db_version 24.
-- Presets are chosen in Billing > Settings. Defaults keep today's behaviour: prorated refund (full refund in the
-- first refund_full_days days), admin approval, no performance promise.
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN refund_policy VARCHAR(20) NOT NULL DEFAULT 'prorated';
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN refund_auto TINYINT NOT NULL DEFAULT 0;
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN performance_policy VARCHAR(12) NOT NULL DEFAULT 'none';
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN performance_target_pct DECIMAL(5,2) NOT NULL DEFAULT 99.00;
-- The policy the customer agreed to, as JSON: copied from the invoice (written when the order is added to the cart) to the order.
ALTER TABLE DB_PREFIXbilling_invoices ADD COLUMN policy_snapshot TEXT NULL;
ALTER TABLE DB_PREFIXbilling_orders ADD COLUMN policy_snapshot TEXT NULL;
-- One refund per paid invoice (UNIQUE invoice_id): a double click, a retry or a cron rerun can never refund twice.
CREATE TABLE IF NOT EXISTS DB_PREFIXbilling_refunds (
  refund_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT NOT NULL,
  request_id INT NOT NULL DEFAULT 0,
  order_id INT NOT NULL DEFAULT 0,
  home_id INT NOT NULL DEFAULT 0,
  gateway VARCHAR(20) NOT NULL,
  capture_id VARCHAR(80) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  currency CHAR(3) NOT NULL,
  idempotency_key VARCHAR(100) NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'queued',
  source VARCHAR(10) NOT NULL DEFAULT 'admin',
  refund_txid VARCHAR(80) NOT NULL DEFAULT '',
  error VARCHAR(255) NOT NULL DEFAULT '',
  attempts INT NOT NULL DEFAULT 0,
  created_at BIGINT NOT NULL DEFAULT 0,
  updated_at BIGINT NOT NULL DEFAULT 0,
  UNIQUE KEY billing_refunds_invoice (invoice_id)
) ENGINE=InnoDB;
-- Every call to the payment provider, with its result.
CREATE TABLE IF NOT EXISTS DB_PREFIXbilling_refund_attempts (
  attempt_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  refund_id INT NOT NULL,
  attempt_no INT NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  started_at BIGINT NOT NULL DEFAULT 0,
  finished_at BIGINT NOT NULL DEFAULT 0,
  result VARCHAR(12) NOT NULL DEFAULT 'started',
  error VARCHAR(255) NOT NULL DEFAULT '',
  response_txid VARCHAR(80) NOT NULL DEFAULT '',
  http_code INT NOT NULL DEFAULT 0,
  KEY billing_refund_attempts_refund (refund_id)
) ENGINE=InnoDB;
-- One compensation per server and measured day (UNIQUE home_id + window_start): a day is never compensated twice.
CREATE TABLE IF NOT EXISTS DB_PREFIXbilling_compensation (
  comp_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  home_id INT NOT NULL,
  order_id INT NOT NULL,
  remote_server_id INT NOT NULL,
  window_start BIGINT NOT NULL,
  window_end BIGINT NOT NULL,
  uptime_pct DECIMAL(5,2) NOT NULL,
  seconds INT NOT NULL DEFAULT 0,
  status VARCHAR(12) NOT NULL,
  note VARCHAR(255) NOT NULL DEFAULT '',
  created_at BIGINT NOT NULL DEFAULT 0,
  applied_at BIGINT NOT NULL DEFAULT 0,
  UNIQUE KEY billing_compensation_window (home_id, window_start),
  KEY billing_compensation_status (status)
) ENGINE=InnoDB;
