-- The old stats database tables (machines, machine_samples, process_samples) were never filled by any
-- agent; the panel's charts use status_sample and the other status tables. New installs do not
-- create them. IF EXISTS keeps this safe on panels where they were already dropped by hand.
DROP TABLE IF EXISTS `DB_PREFIXprocess_samples`;
DROP TABLE IF EXISTS `DB_PREFIXmachine_samples`;
DROP TABLE IF EXISTS `DB_PREFIXmachines`;
