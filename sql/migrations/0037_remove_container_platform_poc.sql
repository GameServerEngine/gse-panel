-- The container platform proof of concept (0004) was never used; container mode is removed and every
-- game server runs natively as gameserver.
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `DB_PREFIXmanaged_containers`;
DROP TABLE IF EXISTS `DB_PREFIXcontainer_provisioning_jobs`;
DROP TABLE IF EXISTS `DB_PREFIXcontainer_reserved_ports`;
DROP TABLE IF EXISTS `DB_PREFIXcontainer_port_pools`;
DROP TABLE IF EXISTS `DB_PREFIXcontainer_plans`;
DROP TABLE IF EXISTS `DB_PREFIXcontainer_applications`;
DROP TABLE IF EXISTS `DB_PREFIXcontainer_agents`;
DROP TABLE IF EXISTS `DB_PREFIXcontainer_locations`;
SET FOREIGN_KEY_CHECKS = 1;
