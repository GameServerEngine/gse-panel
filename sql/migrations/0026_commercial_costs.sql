-- Commercial intelligence phase 4: private hosting costs and financial settings. Administrator pages only.
-- agent_costs: what one Remote Agent costs per month. NULL = unknown (never 0). occupancy_pct = optional commercial occupancy override.
CREATE TABLE IF NOT EXISTS DB_PREFIXagent_costs (
  remote_server_id INT NOT NULL PRIMARY KEY,
  monthly_cost DECIMAL(10,2) NULL,
  hardware_cost DECIMAL(10,2) NULL,
  licensing_cost DECIMAL(10,2) NULL,
  backup_cost DECIMAL(10,2) NULL,
  other_cost DECIMAL(10,2) NULL,
  currency CHAR(3) NULL,
  occupancy_pct DECIMAL(5,2) NULL,
  updated_at BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;
-- Financial settings on billing_config: the '__global__' row = defaults, a game's own row = that game's overrides. NULL inherits.
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN fin_margin_pct DECIMAL(5,2) NULL;
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN fin_occupancy_pct DECIMAL(5,2) NULL;
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN fin_currency CHAR(3) NULL;
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN fin_fee_pct DECIMAL(5,2) NULL;
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN fin_fixed_fee DECIMAL(10,2) NULL;
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN fin_support_allowance DECIMAL(10,2) NULL;
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN fin_extra_cost DECIMAL(10,2) NULL;
