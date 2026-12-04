-- Server content (mods and extras) a customer ticked on the order page. Kept with the invoice, linked to the
-- server (home_id) once it is provisioned. Same as billing install version 29; safe to run twice.
CREATE TABLE IF NOT EXISTS DB_PREFIXbilling_invoice_content (
  invoice_id INT NOT NULL,
  addon_id INT NOT NULL,
  name VARCHAR(80) NOT NULL,
  home_id INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (invoice_id, addon_id),
  KEY idx_bic_home (home_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
