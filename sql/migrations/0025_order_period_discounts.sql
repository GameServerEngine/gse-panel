-- Percent discount for ordering 3, 6 or 12 months at once (Order Options admin page).
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN discount_3m_pct TINYINT NOT NULL DEFAULT 0;
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN discount_6m_pct TINYINT NOT NULL DEFAULT 0;
ALTER TABLE DB_PREFIXbilling_config ADD COLUMN discount_12m_pct TINYINT NOT NULL DEFAULT 0;
